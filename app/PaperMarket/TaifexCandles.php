<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use Carbon\WeekDay;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

class TaifexCandles
{
    private const PAGE_SIZE = 500;

    public function contractIds(?array $contractIds = null): array
    {
        $query = DB::table('paper_taifex_candles');
        if ($contractIds !== null) {
            $query->whereIn('contract_id', $contractIds);
        }

        return $query->distinct()->pluck('contract_id')->all();
    }

    public function page(Contract $contract, CandleInterval $interval, ?string $cursor): array
    {
        $chain = $this->contractChain($contract);
        $contractIds = array_map(fn (Contract $segment) => $segment->id, $chain);
        $continuous = count($chain) > 1;
        $before = $cursor === null ? null : $this->readCursor($contract, $interval, $cursor, $contractIds);
        $query = $this->segmentQuery($chain, $interval)
            ->when($before !== null, fn (Builder $query) => $query->where('time', '<', $before))
            ->orderByDesc('time')
            ->limit(self::PAGE_SIZE + 1);

        if ($continuous && $interval === CandleInterval::Week) {
            $rows = $this->weeklyRows($query, $chain, $before);
        } else {
            $rows = $query->get();
        }

        $page = $rows->take(self::PAGE_SIZE)->reverse()->values();
        $start = $page->first()?->time;
        $next = $rows->count() > self::PAGE_SIZE
            ? Crypt::encryptString(json_encode(['taifex', $contract->id, $interval->value, $start, $contractIds], JSON_THROW_ON_ERROR))
            : null;

        return [
            'source' => 'taifex',
            'contract_id' => $contract->id,
            'interval' => $interval->value,
            'continuous' => $continuous,
            'continuous_contract_ids' => $contractIds,
            'server_time' => now(Market::TIMEZONE)->toIso8601String(),
            'range_start' => $start,
            'candles' => $page->map(fn (object $row) => [
                'time' => $row->time,
                ...match ($interval) {
                    CandleInterval::Day => ['trading_date' => $row->trading_date],
                    CandleInterval::Week => ['week_start' => $row->trading_date],
                    default => ['end_time' => $row->end_time],
                },
                'open' => $row->open,
                'high' => $row->high,
                'low' => $row->low,
                'close' => $row->close,
                'volume' => $row->volume,
                'source_contract_ids' => $row->source_contract_ids ?? [$row->contract_id],
            ])->all(),
            'fills' => [],
            'next_cursor' => $next,
        ];
    }

    /** @return list<Contract> */
    private function contractChain(Contract $contract): array
    {
        $latest = DB::table('paper_taifex_candles')->max('time');
        if ($contract->code !== 'TX' || $latest === null || $contract->expires_at->timestamp <= $latest) {
            return [$contract];
        }

        $available = Contract::query()
            ->where('code', 'TX')
            ->whereExists(fn (Builder $query) => $query->from('paper_taifex_candles')
                ->whereColumn('paper_taifex_candles.contract_id', 'paper_contracts.id'))
            ->orderBy('expires_at')
            ->get();
        $near = $available->first(fn (Contract $candidate) => $candidate->expires_at->timestamp > $latest);
        if ($near?->id !== $contract->id) {
            return [$contract];
        }

        $byMonth = $available->keyBy('expiry_month');
        $chain = [$contract];
        $month = CarbonImmutable::parse($contract->expiry_month.'-01', Market::TIMEZONE)->subMonth();
        while ($previous = $byMonth->get($month->format('Y-m'))) {
            $chain[] = $previous;
            $month = $month->subMonth();
        }

        return array_reverse($chain);
    }

    /** @param list<Contract> $chain */
    private function segmentQuery(array $chain, CandleInterval $interval): Builder
    {
        $query = DB::table('paper_taifex_candles')->where('interval', $interval->value);
        if (count($chain) === 1) {
            return $query->where('contract_id', $chain[0]->id);
        }

        return $query->where(function (Builder $segments) use ($chain, $interval) {
            $after = null;
            foreach ($chain as $index => $contract) {
                $through = isset($chain[$index + 1]) ? $this->expiryDate($contract)->toDateString() : null;
                $segments->orWhere(function (Builder $segment) use ($contract, $interval, $after, $through) {
                    $segment->where('contract_id', $contract->id);
                    if ($after !== null) {
                        $segment->where('trading_date', '>', $after);
                    }
                    if ($through !== null) {
                        $segment->where('trading_date', '<=', $through);
                        if ($interval !== CandleInterval::Day && $interval !== CandleInterval::Week) {
                            $segment->where('time', '<', $contract->expires_at->timestamp);
                        }
                    }
                });
                $after = $through;
            }
        });
    }

    /** @param list<Contract> $chain */
    private function weeklyRows(Builder $query, array $chain, ?int $before): Collection
    {
        $rollWeeks = [];
        foreach (array_slice($chain, 0, -1) as $contract) {
            $monday = $this->expiryDate($contract)->startOfWeek(WeekDay::Monday);
            if ($before === null || $monday->timestamp < $before) {
                $rollWeeks[$monday->toDateString()] = $monday;
            }
        }

        $rows = $query->whereNotIn('trading_date', array_keys($rollWeeks))->get();

        foreach ($rollWeeks as $date => $monday) {
            $next = $monday->addWeek();
            $days = $this->segmentQuery($chain, CandleInterval::Day)
                ->where('trading_date', '>=', $date)
                ->where('trading_date', '<', $next->toDateString())
                ->orderBy('time')
                ->get();
            if ($days->isEmpty()) {
                continue;
            }

            $rows->push((object) [
                'time' => $monday->timestamp,
                'end_time' => $next->timestamp,
                'trading_date' => $date,
                'open' => $days->first()->open,
                'high' => $days->max('high'),
                'low' => $days->min('low'),
                'close' => $days->last()->close,
                'volume' => $days->sum('volume'),
                'source_contract_ids' => $days->pluck('contract_id')->unique()->values()->all(),
            ]);
        }

        return $rows->sortByDesc('time')->values();
    }

    private function expiryDate(Contract $contract): CarbonImmutable
    {
        return $contract->expires_at->setTimezone(Market::TIMEZONE)->startOfDay();
    }

    private function readCursor(Contract $contract, CandleInterval $interval, string $cursor, array $contractIds): int
    {
        try {
            $payload = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        if (!is_array($payload) || !array_is_list($payload) || count($payload) !== 5) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        [$source, $contractId, $period, $before, $chain] = $payload;
        if ($source !== 'taifex' || $contractId !== $contract->id || $period !== $interval->value || !is_int($before)) {
            throw ValidationException::withMessages(['cursor' => '歷史游標與目前來源、契約或週期不符。']);
        }
        if ($chain !== $contractIds) {
            throw ValidationException::withMessages(['cursor' => '歷史游標的串接範圍已變更，請重新載入圖表。']);
        }

        return $before;
    }
}
