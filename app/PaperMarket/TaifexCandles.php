<?php

namespace App\PaperMarket;

use Illuminate\Contracts\Encryption\DecryptException;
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
        $query = DB::table('paper_taifex_candles')->where([
            'contract_id' => $contract->id,
            'interval' => $interval->value,
        ]);

        if ($cursor !== null) {
            $query->where('time', '<', $this->readCursor($contract, $interval, $cursor));
        }

        $rows = $query->orderByDesc('time')->limit(self::PAGE_SIZE + 1)->get();
        $page = $rows->take(self::PAGE_SIZE)->reverse()->values();
        $start = $page->first()?->time;
        $next = $rows->count() > self::PAGE_SIZE
            ? Crypt::encryptString(json_encode(['taifex', $contract->id, $interval->value, $start], JSON_THROW_ON_ERROR))
            : null;

        return [
            'source' => 'taifex',
            'contract_id' => $contract->id,
            'interval' => $interval->value,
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
            ])->all(),
            'fills' => [],
            'next_cursor' => $next,
        ];
    }

    private function readCursor(Contract $contract, CandleInterval $interval, string $cursor): int
    {
        try {
            $payload = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        if (!is_array($payload) || !array_is_list($payload) || count($payload) !== 4) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        [$source, $contractId, $period, $before] = $payload;
        if ($source !== 'taifex' || $contractId !== $contract->id || $period !== $interval->value || !is_int($before)) {
            throw ValidationException::withMessages(['cursor' => '歷史游標與目前來源、契約或週期不符。']);
        }

        return $before;
    }
}
