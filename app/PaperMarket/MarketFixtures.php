<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MarketFixtures
{
    public static function taifexHistoryContracts(): array
    {
        return require database_path('fixtures/taifex-history-contracts.php');
    }

    public function load(): void
    {
        [$contracts, $sessions] = $this->data();
        DB::table('paper_contracts')->upsert($contracts, ['id']);
        DB::table('paper_market_sessions')->upsert($sessions, ['id']);
    }

    public function loadHistory(CarbonImmutable $cutoff): void
    {
        [$contracts, $sessions] = $this->data();
        $generate = require database_path('fixtures/paper-market-history.php');
        $batch = [];
        foreach ($generate($contracts, $sessions, $cutoff->timestamp) as $event) {
            $batch[] = $event;
            if (count($batch) === 200) {
                DB::table('paper_market_trades')->insertOrIgnore($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('paper_market_trades')->insertOrIgnore($batch);
        }
    }

    private function data(): array
    {
        $fixture = require database_path('fixtures/paper-market.php');
        $contracts = array_map(function (array $contract) {
            $contract['listed_at'] = CarbonImmutable::parse($contract['listed_at'], Market::TIMEZONE)->timestamp;
            $contract['expires_at'] = CarbonImmutable::parse($contract['expires_at'], Market::TIMEZONE)->timestamp;

            return $contract;
        }, $fixture['contracts']);
        $sessions = array_map(function (array $session) {
            $session['starts_at'] = CarbonImmutable::parse($session['starts_at'], Market::TIMEZONE)->timestamp;
            $session['ends_at'] = CarbonImmutable::parse($session['ends_at'], Market::TIMEZONE)->timestamp;

            return $session;
        }, $fixture['sessions']);

        return [$contracts, $sessions];
    }
}
