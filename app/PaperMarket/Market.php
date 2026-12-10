<?php

namespace App\PaperMarket;

use App\PaperTrading\MatchingEngine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class Market
{
    public const TIMEZONE = 'Asia/Taipei';

    public function now(): CarbonImmutable
    {
        $replayTime = DB::table('paper_market_replay')->where('id', 1)->value('current_time');

        return $replayTime === null ? now()->toImmutable() : CarbonImmutable::createFromTimestamp($replayTime);
    }

    /** @return Collection<int, Contract> */
    public function contracts(CarbonImmutable $now): Collection
    {
        return Contract::query()
            ->whereKeyNot(Contract::historyOnlyIds())
            ->where('listed_at', '<=', $now->getTimestamp())
            ->where('expires_at', '>', $now->getTimestamp())
            ->orderBy('expiry_month')
            ->get();
    }

    public function contract(string $id): ?Contract
    {
        return Contract::query()->find($id);
    }

    public function sessionAt(CarbonImmutable $now): ?TradingSession
    {
        return TradingSession::query()
            ->where('starts_at', '<=', $now->getTimestamp())
            ->where('ends_at', '>', $now->getTimestamp())
            ->first();
    }

    public function quote(string $contractId, CarbonImmutable $now): ?Quote
    {
        $quote = Quote::query()
            ->where('contract_id', $contractId)
            ->where('quoted_at', '<=', $now->getTimestamp())
            ->orderByDesc('quoted_at')
            ->orderByDesc('id')
            ->first();

        if ($quote === null) {
            return null;
        }

        $age = $now->getTimestamp() - $quote->quoted_at->getTimestamp();
        $quote->status = match (true) {
            ! $this->contract($contractId)->source_connected => 'disconnected',
            $age > config('paper_market.freshness_seconds') => 'stale',
            default => 'live',
        };

        return $quote;
    }

    public function publish(
        string $contractId,
        CarbonImmutable $now,
        int $lastPrice,
        array $bids,
        array $asks,
    ): Quote {
        return DB::transaction(function () use ($contractId, $now, $lastPrice, $bids, $asks) {
            $quote = Quote::query()->create([
                'contract_id' => $contractId,
                'quoted_at' => $now,
                'last_price' => $lastPrice,
                'bids' => $bids,
                'asks' => $asks,
            ]);
            Contract::query()->whereKey($contractId)->update(['source_connected' => true]);

            app(MatchingEngine::class)->onMarketChanged($contractId, $now);

            return $quote;
        });
    }

    public function disconnect(string $contractId, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($contractId, $now) {
            Contract::query()->whereKey($contractId)->update(['source_connected' => false]);
            app(MatchingEngine::class)->expire($now);
        });
    }
}
