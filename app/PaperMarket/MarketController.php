<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarketController
{
    public function candles(string $contract, Request $request, Market $market, Candles $candles, TaifexCandles $taifex): JsonResponse
    {
        $period = $request->query('interval');
        $interval = is_string($period) ? CandleInterval::tryFrom($period) : null;
        if ($interval === null) {
            throw ValidationException::withMessages(['interval' => '請選擇支援的 K 線週期。']);
        }

        $source = $request->query('source', 'replay');
        if (!in_array($source, ['replay', 'taifex'], true)) {
            throw ValidationException::withMessages(['source' => '請選擇支援的 K 線來源。']);
        }

        $cursor = $request->query('cursor');
        if ($cursor !== null && (!is_string($cursor) || ($source === 'replay' && strlen($cursor) > 1024))) {
            throw ValidationException::withMessages(['cursor' => '歷史游標無效，請重新載入圖表。']);
        }

        return DB::transaction(function () use ($contract, $request, $market, $candles, $taifex, $interval, $source, $cursor) {
            $record = $market->contract($contract);
            abort_if($record === null, 404, '查無此契約');

            return response()->json($source === 'taifex'
                ? $taifex->page($record, $interval, $cursor)
                : $candles->page($record, $interval, $cursor, $request->user()->id, $market->now()));
        });
    }

    public function contracts(Market $market, TaifexCandles $taifex): JsonResponse
    {
        return DB::transaction(function () use ($market, $taifex) {
            $now = $market->now();
            $contracts = $market->contracts($now);
            $history = $taifex->contractIds();
            $historical = Contract::query()
                ->whereKey(array_diff($history, $contracts->modelKeys()))
                ->orderBy('expiry_month')
                ->get();

            return response()->json([
                'contracts' => $contracts->map(fn (Contract $contract) => $this->contractData($contract, $history)),
                'historical_contracts' => $historical->map(fn (Contract $contract) => $this->contractData($contract, $history)),
                'session' => $this->sessionData($market->sessionAt($now)),
                'server_time' => $this->taipeiTime($now),
            ]);
        });
    }

    public function show(string $contract, Market $market, TaifexCandles $taifex): JsonResponse
    {
        return DB::transaction(function () use ($contract, $market, $taifex) {
            $record = $market->contract($contract);

            abort_if($record === null, 404, '查無此契約');

            $now = $market->now();
            $quote = $market->quote($contract, $now);

            return response()->json([
                'contract' => $this->contractData($record, $taifex->contractIds([$record->id])),
                'session' => $this->sessionData($market->sessionAt($now)),
                'server_time' => $this->taipeiTime($now),
                'status' => $quote?->status ?? ($record->source_connected ? 'waiting' : 'disconnected'),
                'quote' => $quote === null ? null : [
                    'id' => $quote->id,
                    'last_price' => $quote->last_price,
                    'quoted_at' => $this->taipeiTime($quote->quoted_at),
                    'bids' => $quote->bids,
                    'asks' => $quote->asks,
                ],
            ]);
        });
    }

    private function contractData(Contract $contract, array $history): array
    {
        return [
            ...$contract->toArray(),
            'listed_at' => $this->taipeiTime($contract->listed_at),
            'expires_at' => $this->taipeiTime($contract->expires_at),
            'has_taifex_history' => in_array($contract->id, $history, true),
        ];
    }

    private function sessionData(?TradingSession $session): ?array
    {
        if ($session === null) {
            return null;
        }

        return [
            ...$session->toArray(),
            'starts_at' => $this->taipeiTime($session->starts_at),
            'ends_at' => $this->taipeiTime($session->ends_at),
        ];
    }

    private function taipeiTime(CarbonImmutable $time): string
    {
        return $time->setTimezone(Market::TIMEZONE)->toIso8601String();
    }
}
