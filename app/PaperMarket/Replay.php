<?php

namespace App\PaperMarket;

use App\PaperTrading\MatchingEngine;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class Replay
{
    public function __construct(private readonly Market $market, private readonly MarketFixtures $fixtures) {}

    public function current(): ?string
    {
        return DB::table('paper_market_replay')->where('id', 1)->value('step');
    }

    public function backfillHistory(): void
    {
        $steps = require database_path('fixtures/paper-market-replay.php');

        DB::transaction(function () use ($steps) {
            $current = $this->current();
            $index = $current === null ? -1 : array_search($current, array_keys($steps), true);

            if ($index === false) {
                throw new DomainException('目前步驟已從重播資料移除。請使用新的模擬資料庫。');
            }

            $this->initializeTrades($steps, $index + 1);
        });
    }

    public function advance(?string $target): string
    {
        $steps = require database_path('fixtures/paper-market-replay.php');
        $names = array_keys($steps);

        if ($target !== null && ! array_key_exists($target, $steps)) {
            throw new DomainException('查無指定步驟。可用步驟為 ' . implode('、', $names));
        }

        return DB::transaction(function () use ($steps, $names, $target) {
            $current = $this->current();
            $previousIndex = $current === null ? -1 : array_search($current, $names, true);

            if ($previousIndex === false) {
                throw new DomainException('目前步驟已從重播資料移除。請使用新的模擬資料庫。');
            }

            $targetIndex = $target === null ? $previousIndex + 1 : array_search($target, $names, true);

            if ($targetIndex < $previousIndex) {
                throw new DomainException('重播僅能向前推進。請使用新的模擬資料庫重跑較早的步驟。');
            }

            if ($targetIndex >= count($names)) {
                throw new DomainException('已抵達重播的最後一步。');
            }

            if ($current === null || ! DB::table('paper_market_trades')->exists()) {
                $this->initializeTrades($steps, $previousIndex + 1);
            }

            for ($index = $previousIndex + 1; $index <= $targetIndex; $index++) {
                $name = $names[$index];
                $this->apply($name, $steps[$name]);
            }

            return $names[$targetIndex];
        });
    }

    private function apply(string $name, array $step): void
    {
        $now = CarbonImmutable::parse($step['time'], Market::TIMEZONE);
        DB::table('paper_market_replay')->updateOrInsert(['id' => 1], [
            'step' => $name,
            'current_time' => $now->getTimestamp(),
        ]);

        $this->recordTrades($name, $now, $step['trades'] ?? []);
        app(MatchingEngine::class)->expire($now);

        foreach ($step['disconnect'] ?? [] as $contractId) {
            $this->market->disconnect($contractId, $now);
        }

        foreach ($step['quotes'] ?? [] as $contractId => $lastPrice) {
            $this->market->publish(
                $contractId,
                $now,
                $lastPrice,
                $this->levels($lastPrice, -1, [3, 2, 4, 6, 8]),
                $this->levels($lastPrice, 1, [1, 2, 4, 6, 8]),
            );
        }
    }

    private function initializeTrades(array $steps, int $appliedSteps): void
    {
        $this->fixtures->load();
        $cutoff = CarbonImmutable::parse(reset($steps)['time'], Market::TIMEZONE);
        $this->fixtures->loadHistory($cutoff);

        foreach (array_slice($steps, 0, $appliedSteps, true) as $name => $step) {
            $time = CarbonImmutable::parse($step['time'], Market::TIMEZONE);
            $this->recordTrades($name, $time, $step['trades'] ?? []);
        }
    }

    private function recordTrades(string $step, CarbonImmutable $time, array $trades): void
    {
        foreach ($trades as $contractId => $prices) {
            $contract = $this->market->contract($contractId);

            if ($contract === null || $time->lt($contract->listed_at) || $time->gte($contract->expires_at)
                || $this->market->sessionAt($time) === null) {
                throw new DomainException("步驟 {$step} 的市場成交超出 {$contractId} 的交易時段。");
            }

            foreach ($prices as $index => $price) {
                DB::table('paper_market_trades')->insertOrIgnore([
                    'contract_id' => $contractId,
                    'traded_at' => $time->timestamp,
                    'price' => $price,
                    'source_id' => "replay:{$step}:{$index}",
                ]);
            }
        }
    }

    private function levels(int $lastPrice, int $direction, array $quantities): array
    {
        $levels = [];
        foreach ($quantities as $index => $quantity) {
            $levels[] = [
                'price' => $lastPrice + $direction * ($index + 1),
                'quantity' => $quantity,
            ];
        }

        return $levels;
    }
}
