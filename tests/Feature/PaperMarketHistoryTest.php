<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\Market;
use App\PaperMarket\MarketFixtures;
use App\PaperTrading\Trading;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaperMarketHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_keeps_four_trading_weeks_per_contract_and_can_be_imported_twice(): void
    {
        $fixtures = app(MarketFixtures::class);
        $fixtures->load();
        $cutoff = CarbonImmutable::parse('2026-12-15 08:45:00', Market::TIMEZONE);
        $fixtures->loadHistory($cutoff);
        $trades = DB::table('paper_market_trades');
        $count = $trades->count();
        $fixtures->loadHistory($cutoff);
        $this->assertDatabaseCount('paper_market_trades', $count);
        $this->assertDatabaseCount('paper_quotes', 0);
        $this->assertDatabaseCount('paper_market_replay', 0);

        $weeks = $trades
            ->join('paper_market_sessions', function ($join) {
                $join->on('paper_market_trades.traded_at', '>=', 'paper_market_sessions.starts_at')
                    ->on('paper_market_trades.traded_at', '<', 'paper_market_sessions.ends_at');
            })
            ->select('contract_id', 'trading_date')
            ->distinct()
            ->get()
            ->groupBy('contract_id')
            ->map(fn ($dates) => $dates->map(
                fn ($row) => CarbonImmutable::parse($row->trading_date, Market::TIMEZONE)->isoFormat('GGGG-WW'),
            )->unique()->count());

        $this->assertGreaterThanOrEqual(4, $weeks->get('TX-2026-12', 0));
        $this->assertGreaterThanOrEqual(4, $weeks->get('TX-2027-01', 0));
        $this->assertSame(0, DB::table('paper_market_trades')->where('traded_at', '>=', $cutoff->timestamp)->count());
    }

    public function test_history_import_respects_listing_and_the_early_expiry_boundaries(): void
    {
        $fixtures = app(MarketFixtures::class);
        $fixtures->load();
        $fixtures->loadHistory(CarbonImmutable::parse('2027-01-21', Market::TIMEZONE));

        foreach (DB::table('paper_contracts')->get() as $contract) {
            $trades = DB::table('paper_market_trades')->where('contract_id', $contract->id);
            $this->assertGreaterThanOrEqual($contract->listed_at, $trades->min('traded_at'));
            $this->assertLessThan($contract->expires_at, $trades->max('traded_at'));
            $this->assertGreaterThan(0, $trades->where('traded_at', '>=', $contract->expires_at - 600)->count());
        }
    }

    public function test_trade_only_replay_updates_the_candle_without_refreshing_depth_or_matching_orders(): void
    {
        $this->artisan('paper:replay', ['step' => 'day-open'])->assertSuccessful();
        $account = User::factory()->create();
        $this->actingAs($account);
        $trading = app(Trading::class);

        $order = ['contract_id' => 'TX-2026-12', 'side' => 'buy', 'effect' => 'open'];
        [, $result] = $trading->submit($account->id, [
            ...$order, 'command_id' => (string) Str::uuid(),
            'quantity' => 2, 'type' => 'limit', 'limit_price' => 22001,
        ]);
        $this->assertSame('partially_filled', $result['order']['status']);
        $this->assertSame(1, $result['order']['remaining_quantity']);
        $accountBefore = $trading->account($account->id);
        $quoteUrl = '/api/market/TX-2026-12';
        $candlesUrl = $quoteUrl.'/candles?interval=1m';
        $quoteBefore = $this->getJson($quoteUrl)->assertJsonPath('status', 'live')->json('quote');
        $candlesBefore = $this->getJson($candlesUrl)->assertOk()->json('candles');
        $this->assertSame(22000, $candlesBefore[array_key_last($candlesBefore)]['close']);

        $this->artisan('paper:replay', ['step' => 'day-trade-only'])->assertSuccessful();
        $this->getJson($quoteUrl)->assertJsonPath('status', 'live')->assertJsonPath('quote', $quoteBefore);
        $this->assertSame($accountBefore, $trading->account($account->id));
        $response = $this->getJson($candlesUrl)->assertOk()->assertJsonPath('server_time', '2026-12-15T09:00:06+08:00');
        $index = array_key_last($candlesBefore);
        $response->assertJsonPath("candles.{$index}.open", 22000)
            ->assertJsonPath("candles.{$index}.low", 21995)
            ->assertJsonPath("candles.{$index}.close", 21995);

        $trading->submit($account->id, [...$order, 'command_id' => (string) Str::uuid(), 'quantity' => 1, 'type' => 'market']);
        $this->assertSame(22002, $trading->account($account->id)['fills'][0]['price']);
    }

    public function test_backfill_copies_only_applied_trade_events_and_preserves_replay_state(): void
    {
        $this->artisan('paper:replay', ['step' => 'day-disconnected'])->assertSuccessful();
        $tables = ['paper_contracts', 'paper_quotes', 'paper_market_replay', 'paper_orders', 'paper_fills'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->toJson(), $tables);
        $before = $snapshot();
        DB::table('paper_market_trades')->delete();

        $this->artisan('paper:replay', ['--backfill' => true])->assertSuccessful();
        $count = DB::table('paper_market_trades')->count();
        $this->assertDatabaseHas('paper_market_trades', ['source_id' => 'replay:day-trade-only:0', 'price' => 21995]);
        $this->assertDatabaseMissing('paper_market_trades', ['source_id' => 'replay:day-recovered:0']);
        $this->artisan('paper:replay', ['--backfill' => true])->assertSuccessful();
        $this->assertDatabaseCount('paper_market_trades', $count);
        $this->assertSame($before, $snapshot());
    }
}
