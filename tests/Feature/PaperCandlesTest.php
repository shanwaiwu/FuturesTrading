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

class PaperCandlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_intraday_candles_align_with_open_and_keep_same_second_order(): void
    {
        $this->loadTrades([
            ['2026-12-14 08:45:00', 110],
            ['2026-12-14 08:45:00', 80],
            ['2026-12-14 08:45:59', 105],
            ['2026-12-14 08:45:59', 100],
            ['2026-12-14 08:46:00', 90],
            ['2026-12-14 08:50:00', 130],
            ['2026-12-14 08:55:00', 140],
            ['2026-12-14 09:15:00', 150],
            ['2026-12-14 09:45:00', 160],
            ['2026-12-14 12:45:00', 120],
            ['2026-12-14 13:44:59', 170],
            ['2026-12-14 13:45:00', 999],
            ['2026-12-14 08:44:59', 999],
        ]);
        $this->travelTo($this->taipei('2026-12-14 13:45:00'));

        $checks = [
            '1m' => ['08:46:00', 110, 110, 80, 100],
            '5m' => ['08:50:00', 110, 110, 80, 90],
            '10m' => ['08:55:00', 110, 130, 80, 130],
            '30m' => ['09:15:00', 110, 140, 80, 140],
            '1h' => ['09:45:00', 110, 150, 80, 150],
            '4h' => ['12:45:00', 110, 160, 80, 160],
        ];

        foreach ($checks as $interval => [$next, $open, $high, $low, $close]) {
            $response = $this->getJson($this->url($interval))->assertOk();
            $response->assertJsonPath('candles.0', [
                'time' => $this->taipei('2026-12-14 08:45:00')->timestamp,
                'end_time' => $this->taipei("2026-12-14 {$next}")->timestamp,
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
            ]);
            $response->assertJsonPath('candles.1.time', $this->taipei("2026-12-14 {$next}")->timestamp);
        }

        $this->getJson($this->url('4h'))
            ->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.1.end_time', $this->taipei('2026-12-14 13:45:00')->timestamp)
            ->assertJsonPath('candles.1.close', 170);
    }

    public function test_night_daily_and_weekly_candles_follow_trading_dates_and_expiry(): void
    {
        $this->loadTrades([
            ['2026-12-11 08:45:00', 89],
            ['2026-12-11 15:00:00', 93],
            ['2026-12-14 09:00:00', 97],
            ['2026-12-15 23:59:00', 200],
            ['2026-12-16 00:01:00', 240],
            ['2026-12-16 12:45:00', 180],
            ['2026-12-16 13:29:59', 260],
            ['2026-12-16 13:30:00', 999],
            ['2026-12-17 10:00:00', 999],
        ]);
        $this->travelTo($this->taipei('2026-12-17 11:00:00'));

        $intraday = collect($this->getJson($this->url('4h'))->assertOk()->json('candles'))->keyBy('time');
        $this->assertSame(200, $intraday[$this->taipei('2026-12-15 23:00:00')->timestamp]['open']);
        $this->assertSame(240, $intraday[$this->taipei('2026-12-15 23:00:00')->timestamp]['close']);
        $tail = $intraday[$this->taipei('2026-12-16 12:45:00')->timestamp];
        $this->assertSame($this->taipei('2026-12-16 13:30:00')->timestamp, $tail['end_time']);
        $this->assertSame(260, $tail['close']);

        $daily = $this->getJson($this->url('1d'))->assertOk()->assertJsonCount(3, 'candles');
        $daily->assertJsonPath('candles.1.trading_date', '2026-12-14')
            ->assertJsonPath('candles.1.open', 93)
            ->assertJsonPath('candles.1.close', 97)
            ->assertJsonPath('candles.2', [
                'time' => $this->taipei('2026-12-16')->timestamp,
                'trading_date' => '2026-12-16',
                'open' => 200,
                'high' => 260,
                'low' => 180,
                'close' => 260,
            ]);

        $this->getJson($this->url('1w'))->assertOk()->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.0.week_start', '2026-12-07')
            ->assertJsonPath('candles.0.close', 89)
            ->assertJsonPath('candles.1', [
                'time' => $this->taipei('2026-12-14')->timestamp,
                'week_start' => '2026-12-14',
                'open' => 93,
                'high' => 260,
                'low' => 93,
                'close' => 260,
            ]);

        $this->travelTo($this->taipei('2026-12-12 06:00:00'));
        $this->getJson($this->url('1d'))->assertJsonPath('candles.1.trading_date', '2026-12-14')
            ->assertJsonPath('candles.1.close', 93);
    }

    public function test_cursor_is_authenticated_scoped_and_can_advance_across_empty_windows(): void
    {
        $this->getJson($this->url('1m'))->assertUnauthorized();
        $this->loadTrades([
            ['2026-12-16 09:00:10', 160],
            ['2026-12-16 08:46:00', 140],
            ['2026-12-14 09:00:00', 110],
        ], 'TX-2027-01');
        $this->travelTo($this->taipei('2026-12-17 11:00:00'));

        $this->getJson($this->url('1m', contract: 'TX-unknown'))->assertNotFound();
        $this->getJson($this->url('60m'))->assertUnprocessable()->assertJsonValidationErrors('interval');
        $this->getJson($this->url('1m', 'invalid'))->assertUnprocessable()->assertJsonValidationErrors('cursor');

        $contract = 'TX-2027-01';
        $empty = $this->getJson($this->url('1m', contract: $contract))->assertOk()->assertJsonCount(0, 'candles');
        $cursor = $empty->json('next_cursor');
        $this->assertIsString($cursor);
        $this->getJson($this->url('1m', $cursor))->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $this->getJson($this->url('5m', $cursor, $contract))->assertUnprocessable()->assertJsonValidationErrors('cursor');

        $firstPage = $this->getJson($this->url('1m', $cursor, $contract))->assertOk()->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.0.close', 140)
            ->assertJsonPath('candles.1.close', 160);
        $next = $this->getJson($this->url('1m', $firstPage->json('next_cursor'), $contract))
            ->assertOk()->assertJsonCount(0, 'candles');
        $this->assertIsString($next->json('next_cursor'));

        $lastPage = $this->getJson($this->url('1m', $next->json('next_cursor'), $contract))
            ->assertOk()->assertJsonCount(1, 'candles')
            ->assertJsonPath('candles.0.close', 110)
            ->assertJsonPath('next_cursor', null);
        $this->assertLessThan($firstPage->json('candles.0.time'), $lastPage->json('candles.0.time'));
        $this->assertLessThan($firstPage->json('candles.1.time'), $firstPage->json('candles.0.time'));
    }

    public function test_visibility_stops_at_simulated_clock_even_with_future_events_in_same_bucket(): void
    {
        $this->loadTrades([
            ['2026-12-15 09:00:00', 110],
            ['2026-12-15 09:00:06', 120],
            ['2026-12-15 09:00:07', 999],
            ['2026-12-15 10:30:00', 999],
        ]);
        DB::table('paper_market_replay')->insert([
            'id' => 1,
            'step' => 'day-trade-only',
            'current_time' => $this->taipei('2026-12-15 09:00:06')->timestamp,
        ]);
        $this->travelTo($this->taipei('2026-12-17 11:00:00'));

        $this->getJson($this->url('1m'))
            ->assertOk()
            ->assertJsonCount(1, 'candles')
            ->assertJsonPath('candles.0.high', 120)
            ->assertJsonPath('candles.0.close', 120)
            ->assertJsonPath('server_time', '2026-12-15T09:00:06+08:00');
    }

    public function test_account_fills_use_candle_buckets_even_without_market_trades_and_stay_private(): void
    {
        $this->artisan('paper:replay', ['step' => 'day-next-month'])->assertSuccessful();
        $account = User::factory()->create();
        $other = User::factory()->create();
        $trading = app(Trading::class);
        $order = [
            'contract_id' => 'TX-2027-01',
            'quantity' => 1,
            'side' => 'buy',
            'effect' => 'open',
            'type' => 'market',
        ];
        [, $result] = $trading->submit($account->id, [...$order, 'command_id' => (string) Str::uuid()]);
        [, $otherResult] = $trading->submit($other->id, [...$order, 'command_id' => (string) Str::uuid()]);
        $trading->submit($account->id, [...$order, 'contract_id' => 'TX-2026-12', 'command_id' => (string) Str::uuid()]);
        $this->assertNotSame($result['order']['id'], $otherResult['order']['id']);

        $this->actingAs($account);
        $response = $this->getJson($this->url('1m', contract: 'TX-2027-01'))
            ->assertOk()
            ->assertJsonCount(1, 'fills')
            ->assertJsonPath('fills.0.order_id', $result['order']['id'])
            ->assertJsonPath('fills.0.time', $this->taipei('2026-12-15 09:00:00')->timestamp)
            ->assertJsonPath('fills.0.filled_at', '2026-12-15T09:00:03+08:00')
            ->assertJsonPath('fills.0.price', 22101);
        $this->assertNotContains($response->json('fills.0.time'), array_column($response->json('candles'), 'time'));
        $this->getJson($this->url('1h', contract: 'TX-2027-01'))
            ->assertJsonCount(1, 'fills')
            ->assertJsonPath('fills.0.time', $this->taipei('2026-12-15 08:45:00')->timestamp);
        $this->getJson($this->url('1m', contract: 'TX-2027-01', source: 'taifex'))
            ->assertOk()
            ->assertJsonCount(0, 'fills');
    }

    public function test_taifex_pages_read_imported_prices_before_simulated_listing_and_scope_cursors(): void
    {
        $url = $this->url('1m', contract: 'TX-2027-01', source: 'taifex');
        $this->getJson($url)->assertUnauthorized();
        $this->loadTrades([['2026-12-14 09:00:00', 110]], 'TX-2027-01');
        $this->travelTo($this->taipei('2026-12-15 09:15:00'));

        $start = $this->taipei('2026-11-12 15:00:00')->timestamp;
        $rows = [];
        for ($minute = 0; $minute <= 500; $minute++) {
            $rows[] = $this->taifexRow('TX-2027-01', '1m', $start + $minute * 60, '2026-11-13');
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('paper_taifex_candles')->insert($chunk);
        }

        $page = $this->getJson($url)->assertOk()
            ->assertJsonPath('source', 'taifex')
            ->assertJsonPath('range_start', $start + 60)
            ->assertJsonPath('candles.0.time', $start + 60)
            ->assertJsonPath('candles.0.end_time', $start + 120)
            ->assertJsonPath('candles.0.close', 38120)
            ->assertJsonPath('candles.0.volume', 19)
            ->assertJsonPath('candles.499.time', $start + 500 * 60)
            ->assertJsonCount(500, 'candles');
        $older = $page->json('next_cursor');
        $this->assertIsString($older);

        $this->getJson($this->url('1m', $older, 'TX-2027-01', 'taifex'))->assertOk()
            ->assertJsonPath('candles.0.time', $start)
            ->assertJsonPath('next_cursor', null)
            ->assertJsonCount(1, 'candles');
        $this->getJson($this->url('1m', $older, source: 'taifex'))->assertUnprocessable();
        $this->getJson($this->url('5m', $older, 'TX-2027-01', 'taifex'))->assertUnprocessable();
        $this->getJson($this->url('1m', $older, 'TX-2027-01', 'replay'))->assertUnprocessable();

        $replay = $this->getJson($this->url('1m', contract: 'TX-2027-01'))->assertOk()
            ->assertJsonPath('source', 'replay');
        $replayOlder = $replay->json('next_cursor');
        $this->assertIsString($replayOlder);
        $this->getJson($this->url('1m', $replayOlder, 'TX-2027-01', 'taifex'))->assertUnprocessable();
        $this->getJson($this->url('1m', contract: 'TX-2027-01', source: 'other'))
            ->assertUnprocessable()->assertJsonValidationErrors('source');

        $this->travelTo($this->taipei('2026-11-11 09:00:00'));
        $this->getJson($url)->assertOk()->assertJsonCount(500, 'candles');
    }

    public function test_imported_contracts_remain_visible_for_history_after_simulated_expiry(): void
    {
        $this->loadTrades([]);
        $contract = 'TX-2026-12';
        $day = $this->taipei('2026-12-09');
        $week = $this->taipei('2026-12-07');
        DB::table('paper_taifex_candles')->insert([
            $this->taifexRow($contract, '1d', $day->timestamp, '2026-12-09'),
            $this->taifexRow($contract, '1w', $week->timestamp, '2026-12-07'),
        ]);

        $this->travelTo($this->taipei('2026-12-15 09:00:00'));
        $this->getJson('/api/contracts')->assertOk()
            ->assertJsonPath('contracts.0.id', $contract)
            ->assertJsonPath('contracts.0.has_taifex_history', true)
            ->assertJsonPath('contracts.1.has_taifex_history', false)
            ->assertJsonCount(0, 'historical_contracts');

        $this->travelTo($this->taipei('2026-12-17 09:00:00'));
        $this->getJson('/api/contracts')->assertOk()
            ->assertJsonPath('contracts.0.id', 'TX-2027-01')
            ->assertJsonPath('historical_contracts.0.id', $contract)
            ->assertJsonPath('historical_contracts.0.has_taifex_history', true);
        $this->getJson('/api/market/'.$contract)->assertOk()
            ->assertJsonPath('contract.has_taifex_history', true);
        $this->getJson($this->url('1d', source: 'taifex'))->assertOk()
            ->assertJsonPath('candles.0.time', $day->timestamp)
            ->assertJsonPath('candles.0.trading_date', '2026-12-09');
        $this->getJson($this->url('1w', source: 'taifex'))->assertOk()
            ->assertJsonPath('candles.0.time', $week->timestamp)
            ->assertJsonPath('candles.0.week_start', '2026-12-07');
    }

    private function loadTrades(array $events, string $contract = 'TX-2026-12'): void
    {
        app(MarketFixtures::class)->load();
        $this->actingAs(User::factory()->create());
        foreach ($events as $index => [$at, $price]) {
            DB::table('paper_market_trades')->insert([
                'contract_id' => $contract,
                'traded_at' => $this->taipei($at)->timestamp,
                'price' => $price,
                'source_id' => 'test:'.$index,
            ]);
        }
    }

    private function taifexRow(string $contract, string $interval, int $time, string $date): array
    {
        $duration = match ($interval) {
            '1d' => 86400,
            '1w' => 604800,
            default => 60,
        };

        return [
            'contract_id' => $contract,
            'interval' => $interval,
            'time' => $time,
            'end_time' => $time + $duration,
            'trading_date' => $date,
            'session' => $interval === '1m' ? '夜盤' : '日夜合併',
            'open' => 38000,
            'high' => 38250,
            'low' => 37999,
            'close' => 38120,
            'volume' => 19,
        ];
    }

    private function url(string $period, ?string $cursor = null, string $contract = 'TX-2026-12', ?string $source = null): string
    {
        return "/api/market/{$contract}/candles?".http_build_query(['interval' => $period, 'cursor' => $cursor, 'source' => $source]);
    }

    private function taipei(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, Market::TIMEZONE);
    }
}
