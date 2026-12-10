<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use Carbon\WeekDay;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

class Candles
{
    public function page(Contract $contract, CandleInterval $interval, ?string $cursor, int $userId, CarbonImmutable $now): array
    {
        $listed = $contract->listed_at->timestamp;
        $cutoff = min($now->timestamp, $contract->expires_at->timestamp - 1);
        $before = $cursor === null
            ? $this->firstPageEnd($interval, $cutoff)
            : $this->readCursor($contract, $interval, $cursor);
        $from = $interval->pageStart($before);

        $sessions = TradingSession::query()
            ->where('trading_date', '>=', $from->toDateString())
            ->where('trading_date', '<', $before->toDateString())
            ->where('starts_at', '<=', $cutoff)
            ->where('ends_at', '>', $listed)
            ->orderBy('starts_at')
            ->get()
            ->all();

        $trades = DB::table('paper_market_trades')->where('contract_id', $contract->id);
        $accountFills = DB::table('paper_fills')
            ->join('paper_orders', 'paper_fills.order_id', '=', 'paper_orders.id')
            ->where('paper_orders.contract_id', $contract->id)
            ->where('paper_orders.user_id', $userId);

        $candles = [];
        $fills = [];
        if ($sessions !== []) {
            $window = [
                max($listed, $sessions[0]->starts_at->timestamp),
                min($cutoff, $sessions[array_key_last($sessions)]->ends_at->timestamp - 1),
            ];
            $marketRows = (clone $trades)
                ->select('price', 'traded_at as event_time')
                ->whereBetween('traded_at', $window)
                ->orderBy('traded_at')
                ->orderBy('id')
                ->cursor();

            $candles = $this->aggregate($this->bucketed($marketRows, $interval, $contract, $sessions));
            $fillRows = (clone $accountFills)
                ->select('paper_fills.id', 'paper_fills.order_id', 'paper_fills.side', 'paper_fills.price', 'paper_fills.quantity')
                ->addSelect('paper_fills.created_at as event_time')
                ->whereBetween('paper_fills.created_at', $window)
                ->orderBy('paper_fills.created_at')
                ->orderBy('paper_fills.id')
                ->cursor();

            foreach ($this->bucketed($fillRows, $interval, $contract, $sessions) as [$row, $bucket]) {
                $data = (array) $row;
                unset($data['event_time']);
                $fills[] = [
                    ...$data,
                    'time' => $bucket['time'],
                    'filled_at' => CarbonImmutable::createFromTimestamp($row->event_time, Market::TIMEZONE)->toIso8601String(),
                ];
            }
        }

        $next = null;
        if ($this->hasOlderData($trades, $accountFills, $from->toDateString(), $listed, $cutoff)) {
            $next = Crypt::encryptString(json_encode([$contract->id, $interval->value, $from->toDateString()], JSON_THROW_ON_ERROR));
        }

        return [
            'source' => 'replay',
            'contract_id' => $contract->id,
            'interval' => $interval->value,
            'continuous' => false,
            'continuous_contract_ids' => [],
            'server_time' => $now->setTimezone(Market::TIMEZONE)->toIso8601String(),
            'range_start' => match ($interval) {
                CandleInterval::Day, CandleInterval::Week => $from->timestamp,
                default => $sessions[0]->starts_at->timestamp ?? $from->timestamp,
            },
            'candles' => $candles,
            'fills' => $fills,
            'next_cursor' => $next,
        ];
    }

    private function firstPageEnd(CandleInterval $interval, int $cutoff): CarbonImmutable
    {
        $day = CarbonImmutable::createFromTimestamp($cutoff, Market::TIMEZONE)->toDateString();
        $tradingDay = DB::table('paper_market_sessions')
            ->where('starts_at', '<=', $cutoff)
            ->orderByDesc('starts_at')
            ->value('trading_date');

        // 週五夜盤結束後，週末仍可查到歸屬次週一的成交。
        $anchor = CarbonImmutable::parse(max($day, $tradingDay ?? $day), Market::TIMEZONE);

        return $interval === CandleInterval::Week
            ? $anchor->startOfWeek(WeekDay::Monday)->addWeek()
            : $anchor->addDay();
    }

    private function readCursor(Contract $contract, CandleInterval $interval, string $cursor): CarbonImmutable
    {
        try {
            $payload = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        if (!is_array($payload) || !array_is_list($payload) || count($payload) !== 3) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        [$contractId, $period, $before] = $payload;
        if ($contractId !== $contract->id || $period !== $interval->value) {
            throw ValidationException::withMessages(['cursor' => '歷史游標與目前契約或週期不符。']);
        }

        return CarbonImmutable::parse($before, Market::TIMEZONE);
    }

    private function hasOlderData(Builder $trades, Builder $fills, string $before, int $listed, int $cutoff): bool
    {
        $end = DB::table('paper_market_sessions')->where('trading_date', '<', $before)->max('ends_at');
        if ($end === null || $end <= $listed || $cutoff < $listed) {
            return false;
        }

        $olderRange = [$listed, min($cutoff, $end - 1)];
        $withinSession = fn (Builder $query, string $time) => $query
            ->from('paper_market_sessions')
            ->where('trading_date', '<', $before)
            ->whereColumn('starts_at', '<=', $time)
            ->whereColumn('ends_at', '>', $time);

        return $trades->whereBetween('traded_at', $olderRange)
            ->whereExists(fn (Builder $query) => $withinSession($query, 'paper_market_trades.traded_at'))
            ->exists()
            || $fills->whereBetween('paper_fills.created_at', $olderRange)
                ->whereExists(fn (Builder $query) => $withinSession($query, 'paper_fills.created_at'))
                ->exists();
    }

    private function bucketed(iterable $rows, CandleInterval $interval, Contract $contract, array $sessions): iterable
    {
        $index = 0;
        foreach ($rows as $row) {
            while (isset($sessions[$index]) && $row->event_time >= $sessions[$index]->ends_at->timestamp) {
                $index++;
            }

            if (!isset($sessions[$index])) {
                break;
            }

            $bucket = $interval->bucket($contract, $sessions[$index], $row->event_time);
            if ($bucket !== null) {
                yield [$row, $bucket];
            }
        }
    }

    private function aggregate(iterable $rows): array
    {
        $candles = [];
        foreach ($rows as [$row, $bucket]) {
            $time = $bucket['time'];
            if (!isset($candles[$time])) {
                $candles[$time] = [
                    ...$bucket,
                    'open' => $row->price,
                    'high' => $row->price,
                    'low' => $row->price,
                    'close' => $row->price,
                ];
                continue;
            }

            $candles[$time]['high'] = max($candles[$time]['high'], $row->price);
            $candles[$time]['low'] = min($candles[$time]['low'], $row->price);
            $candles[$time]['close'] = $row->price;
        }

        ksort($candles, SORT_NUMERIC);

        return array_values($candles);
    }
}
