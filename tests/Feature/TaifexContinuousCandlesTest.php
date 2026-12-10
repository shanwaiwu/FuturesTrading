<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\Market;
use App\PaperMarket\MarketFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TaifexContinuousCandlesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(MarketFixtures::class)->load();
        $this->actingAs(User::factory()->create());
    }

    public function test_near_month_follows_the_latest_imported_start_time(): void
    {
        $this->registerContract('2026-11', '2026-11-18 13:30');
        DB::table('paper_taifex_candles')->insert([
            $this->candle('2026-11', '1m', '2026-11-18 13:29', 24000),
            $this->candle('2026-12', '1m', '2026-12-09 13:44', 25000),
            $this->candle('2027-01', '1m', '2026-12-09 13:44', 25100),
        ]);

        $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonPath('continuous', true)
            ->assertJsonPath('continuous_contract_ids', ['TX-2026-11', 'TX-2026-12']);

        DB::table('paper_market_replay')->insert([
            'id' => 1,
            'step' => 'expiry-close',
            'current_time' => $this->timestamp('2026-12-16 13:31'),
        ]);
        $this->getJson($this->url('1m'))->assertOk()->assertJsonPath('continuous', true);
        $this->getJson($this->url('1m', '2027-01'))->assertOk()
            ->assertJsonPath('continuous', false)
            ->assertJsonPath('continuous_contract_ids', ['TX-2027-01']);

        DB::table('paper_taifex_candles')->insert($this->candle('2026-12', '1w', '2026-12-14', 25010));
        $this->getJson($this->url('1m'))->assertOk()->assertJsonPath('continuous', true);

        DB::table('paper_taifex_candles')->insert($this->candle('2027-01', '1m', '2026-12-16 13:31', 25200));
        $this->getJson($this->url('1m', '2027-01'))->assertOk()
            ->assertJsonPath('continuous', true)
            ->assertJsonPath('continuous_contract_ids', ['TX-2026-11', 'TX-2026-12', 'TX-2027-01']);
        $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonPath('continuous', false)
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-12']);
    }

    public function test_chain_stops_at_a_missing_month_and_checks_all_intervals_for_history(): void
    {
        $this->registerContract('2026-10', '2026-10-21 13:30');
        DB::table('paper_taifex_candles')->insert([
            $this->candle('2026-10', '1m', '2026-10-21 13:29', 23000),
            $this->candle('2026-12', '1m', '2026-12-09 13:44', 25000),
        ]);

        $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonPath('continuous_contract_ids', ['TX-2026-12'])
            ->assertJsonCount(1, 'candles');

        $this->registerContract('2026-11', '2026-11-18 13:30');
        $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonPath('continuous_contract_ids', ['TX-2026-12'])
            ->assertJsonCount(1, 'candles');

        DB::table('paper_taifex_candles')->insert($this->candle('2026-11', '1d', '2026-11-18', 24000));
        $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonPath('continuous', true)
            ->assertJsonPath('continuous_contract_ids', ['TX-2026-10', 'TX-2026-11', 'TX-2026-12'])
            ->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-10'])
            ->assertJsonPath('candles.1.source_contract_ids', ['TX-2026-12']);
    }

    public function test_candles_change_contract_by_trading_date_without_filling_gaps(): void
    {
        $this->registerContract('2026-11', '2026-11-18 13:30');
        DB::table('paper_taifex_candles')->insert([
            $this->candle('2026-11', '1m', '2026-11-17 15:00', 24000, date: '2026-11-18'),
            $this->candle('2026-11', '1m', '2026-11-18 13:29', 24003),
            $this->candle('2026-11', '1m', '2026-11-18 13:30', 99999),
            $this->candle('2026-12', '1m', '2026-11-13 09:00', 24500),
            $this->candle('2026-12', '1m', '2026-11-18 13:29', 24501),
            $this->candle('2026-12', '1m', '2026-11-18 13:30', 24502),
            $this->candle('2026-12', '1m', '2026-11-18 15:00', 25000, date: '2026-11-19'),
            $this->candle('2027-01', '1m', '2026-11-18 15:00', 25500, date: '2026-11-19'),
            $this->candle('2026-11', '1d', '2026-11-18', 24003),
            $this->candle('2026-12', '1d', '2026-11-13', 24500),
            $this->candle('2026-12', '1d', '2026-11-18', 24501),
            $this->candle('2026-12', '1d', '2026-11-19', 25000),
        ]);

        $minutes = $this->getJson($this->url('1m'))->assertOk()
            ->assertJsonCount(3, 'candles')
            ->assertJsonPath('candles.0.time', $this->timestamp('2026-11-17 15:00'))
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-11'])
            ->assertJsonPath('candles.1', [
                'time' => $this->timestamp('2026-11-18 13:29'),
                'end_time' => $this->timestamp('2026-11-18 13:30'),
                'open' => 24003,
                'high' => 24008,
                'low' => 24000,
                'close' => 24004,
                'volume' => 21,
                'source_contract_ids' => ['TX-2026-11'],
            ])->assertJsonPath('candles.2', [
                'time' => $this->timestamp('2026-11-18 15:00'),
                'end_time' => $this->timestamp('2026-11-18 15:01'),
                'open' => 25000,
                'high' => 25005,
                'low' => 24997,
                'close' => 25001,
                'volume' => 21,
                'source_contract_ids' => ['TX-2026-12'],
            ]);
        $this->assertSame($minutes->json('candles.0.time'), $minutes->json('range_start'));

        $this->getJson($this->url('1d'))->assertOk()
            ->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.0.trading_date', '2026-11-18')
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-11'])
            ->assertJsonPath('candles.1.trading_date', '2026-11-19')
            ->assertJsonPath('candles.1.source_contract_ids', ['TX-2026-12']);
        $this->getJson($this->url('1m', '2027-01'))->assertOk()
            ->assertJsonPath('continuous', false)
            ->assertJsonCount(1, 'candles')
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2027-01'])
            ->assertJsonPath('candles.0.open', 25500);

        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00', Market::TIMEZONE));
        DB::table('paper_market_trades')->insert([
            'contract_id' => 'TX-2026-12',
            'traded_at' => $this->timestamp('2026-11-19 09:00'),
            'price' => 25023,
            'source_id' => 'test:replay',
        ]);
        $this->getJson($this->url('1m', source: 'replay'))->assertOk()
            ->assertJsonPath('continuous', false)
            ->assertJsonPath('continuous_contract_ids', [])
            ->assertJsonCount(1, 'candles')
            ->assertJsonPath('candles.0.close', 25023)
            ->assertJsonMissingPath('candles.0.source_contract_ids');
    }

    public function test_roll_week_is_aggregated_from_stitched_daily_candles(): void
    {
        $this->registerContract('2026-11', '2026-11-18 13:30');
        DB::table('paper_taifex_candles')->insert([
            $this->candle('2026-11', '1w', '2026-11-09', 23900),
            $this->candle('2026-11', '1w', '2026-11-16', 24099),
            $this->candle('2026-12', '1w', '2026-11-16', 24999),
            $this->candle('2026-12', '1w', '2026-11-23', 25200),
            $this->candle('2026-11', '1d', '2026-11-16', 24000, volume: 10),
            $this->candle('2026-11', '1d', '2026-11-17', 23990, volume: 20),
            $this->candle('2026-11', '1d', '2026-11-18', 24010, volume: 30),
            $this->candle('2026-12', '1d', '2026-11-18', 90000),
            $this->candle('2026-12', '1d', '2026-11-19', 25150, volume: 40),
            $this->candle('2026-12', '1d', '2026-11-20', 25000, volume: 50),
        ]);

        $this->getJson($this->url('1w'))->assertOk()
            ->assertJsonCount(3, 'candles')
            ->assertJsonPath('candles.0.open', 23900)
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-11'])
            ->assertJsonPath('candles.1', [
                'time' => $this->timestamp('2026-11-16'),
                'week_start' => '2026-11-16',
                'open' => 24000,
                'high' => 25155,
                'low' => 23987,
                'close' => 25001,
                'volume' => 150,
                'source_contract_ids' => ['TX-2026-11', 'TX-2026-12'],
            ])
            ->assertJsonPath('candles.2.open', 25200)
            ->assertJsonPath('candles.2.source_contract_ids', ['TX-2026-12']);
    }

    public function test_cursor_pages_across_the_rollover_and_rejects_a_changed_chain(): void
    {
        $this->registerContract('2026-11', '2026-11-18 13:30');
        $start = CarbonImmutable::parse('2026-11-18 15:00', Market::TIMEZONE);
        $olderRow = $this->candle('2026-11', '1m', '2026-11-18 13:29', 24000);
        DB::table('paper_taifex_candles')->insert($olderRow);

        $rows = [];
        for ($minute = 0; $minute <= 500; $minute++) {
            $rows[] = $this->candle('2026-12', '1m', $start->addMinutes($minute)->toIso8601String(), 25000, date: '2026-11-19');
        }
        foreach (array_chunk($rows, 80) as $chunk) {
            DB::table('paper_taifex_candles')->insert($chunk);
        }

        $latest = $this->getJson($this->url('1m'))->assertOk()->assertJsonCount(500, 'candles');
        $cursor = $latest->json('next_cursor');
        $this->assertSame(
            ['taifex', 'TX-2026-12', '1m', $start->addMinute()->timestamp, ['TX-2026-11', 'TX-2026-12']],
            json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR),
        );

        $older = $this->getJson($this->url('1m', cursor: $cursor))->assertOk()
            ->assertJsonCount(2, 'candles')
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-11'])
            ->assertJsonPath('candles.1.source_contract_ids', ['TX-2026-12'])
            ->assertJsonPath('next_cursor', null);
        $this->assertSame(
            [$olderRow['time'], ...array_column($rows, 'time')],
            [...array_column($older->json('candles'), 'time'), ...array_column($latest->json('candles'), 'time')],
        );

        $this->getJson($this->url('1m', '2027-01', $cursor))->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $this->getJson($this->url('5m', cursor: $cursor))->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $oldFormat = Crypt::encryptString(json_encode(['taifex', 'TX-2026-12', '1m', $start->timestamp], JSON_THROW_ON_ERROR));
        $this->getJson($this->url('1m', cursor: $oldFormat))->assertUnprocessable()->assertJsonValidationErrors('cursor');

        $this->registerContract('2026-10', '2026-10-21 13:30');
        DB::table('paper_taifex_candles')->insert($this->candle('2026-10', '1m', '2026-10-21 13:29', 23000));
        $this->getJson($this->url('1m', cursor: $cursor))->assertUnprocessable()
            ->assertJsonPath('errors.cursor.0', '歷史游標的串接範圍已變更，請重新載入圖表。');
    }

    private function registerContract(string $month, string $expires): void
    {
        DB::table('paper_contracts')->insert([
            'id' => "TX-{$month}",
            'code' => 'TX',
            'name' => '臺股期貨',
            'expiry_month' => $month,
            'tick_size' => 1,
            'listed_at' => $this->timestamp('2026-07-15 15:00'),
            'expires_at' => $this->timestamp($expires),
        ]);
    }

    private function candle(string $month, string $interval, string $start, int $open, ?string $date = null, int $volume = 21): array
    {
        $time = CarbonImmutable::parse($start, Market::TIMEZONE);
        $end = match ($interval) {
            '1d' => $time->addDay(),
            '1w' => $time->addWeek(),
            default => $time->addMinute(),
        };

        return [
            'contract_id' => "TX-{$month}",
            'interval' => $interval,
            'time' => $time->timestamp,
            'end_time' => $end->timestamp,
            'trading_date' => $date ?? $time->toDateString(),
            'session' => match (true) {
                $interval !== '1m' => '日夜合併',
                $date !== null => '夜盤',
                default => '日盤',
            },
            'open' => $open,
            'high' => $open + 5,
            'low' => $open - 3,
            'close' => $open + 1,
            'volume' => $volume,
        ];
    }

    private function timestamp(string $time): int
    {
        return CarbonImmutable::parse($time, Market::TIMEZONE)->timestamp;
    }

    private function url(string $interval, string $month = '2026-12', ?string $cursor = null, string $source = 'taifex'): string
    {
        return "/api/market/TX-{$month}/candles?".http_build_query(compact('interval', 'cursor', 'source'));
    }
}
