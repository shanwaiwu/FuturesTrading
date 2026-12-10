<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\CandleInterval;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class TaifexCandleImportTest extends TestCase
{
    use RefreshDatabase;

    public static function databaseStates(): array
    {
        return ['空資料庫' => [false], '已載入模擬日曆' => [true]];
    }

    #[DataProvider('databaseStates')]
    public function test_import_reads_each_contract_and_interval_and_reimports_without_changing_replay(bool $replaying): void
    {
        if ($replaying) {
            $this->artisan('paper:replay', ['step' => 'day-open'])->assertSuccessful();
        }
        $replay = DB::table('paper_market_replay')->first();
        $path = $this->archive(39000, includeNovember: true);

        try {
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();

            $this->assertDatabaseCount('paper_taifex_candles', 16);
            $this->assertDatabaseHas('paper_contracts', [
                'id' => 'TX-2026-11',
                'expiry_month' => '2026-11',
                'listed_at' => CarbonImmutable::parse('2026-08-19T15:00:00+08:00')->timestamp,
                'expires_at' => CarbonImmutable::parse('2026-11-18T13:30:00+08:00')->timestamp,
            ]);
            foreach (CandleInterval::cases() as $interval) {
                foreach (['TX-2026-11', 'TX-2026-12'] as $contract) {
                    $this->assertDatabaseHas('paper_taifex_candles', [
                        'contract_id' => $contract,
                        'interval' => $interval->value,
                    ]);
                }
            }
            $this->assertDatabaseHas('paper_taifex_candles', [
                'contract_id' => 'TX-2026-12',
                'interval' => '1m',
                'time' => CarbonImmutable::parse('2026-12-09T08:45:00+08:00')->timestamp,
                'end_time' => CarbonImmutable::parse('2026-12-09T08:46:00+08:00')->timestamp,
                'trading_date' => '2026-12-09',
                'session' => '日盤',
                'open' => 39000,
                'high' => 39005,
                'low' => 38995,
                'close' => 39003,
                'volume' => 42,
            ]);
            $this->assertEquals($replay, DB::table('paper_market_replay')->first());

            $this->artisan('paper:replay', ['step' => 'day-next-month'])->assertSuccessful();
            $this->artisan('paper:replay', ['--backfill' => true])->assertSuccessful();
            $this->assertDatabaseMissing('paper_market_trades', ['contract_id' => 'TX-2026-11']);
            $this->assertDatabaseMissing('paper_quotes', ['contract_id' => 'TX-2026-11']);
        } finally {
            unlink($path);
        }
    }

    public function test_duplicate_in_last_interval_rolls_back_the_whole_archive(): void
    {
        $path = $this->archive(39000);
        $duplicate = $this->archive(39001, duplicateWeek: true);

        try {
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();
            $this->artisan('paper:import-taifex', ['archive' => $duplicate])
                ->expectsOutputToContain('契約及時間重複')
                ->assertFailed();

            $this->assertDatabaseCount('paper_taifex_candles', 8);
            $this->assertDatabaseHas('paper_taifex_candles', ['interval' => '1m', 'open' => 39000]);
            $this->assertDatabaseMissing('paper_taifex_candles', ['open' => 39001]);
            $this->assertDatabaseCount('paper_market_replay', 0);
        } finally {
            unlink($path);
            unlink($duplicate);
        }
    }

    public function test_unknown_contract_in_last_interval_rolls_back_the_whole_archive(): void
    {
        $path = $this->archive(39000, includeNovember: true, includeUnknown: true);

        try {
            $this->artisan('paper:import-taifex', ['archive' => $path])
                ->expectsOutputToContain('1w.csv')
                ->assertFailed();

            $this->assertDatabaseCount('paper_taifex_candles', 0);
            $this->assertDatabaseCount('paper_contracts', 0);
        } finally {
            unlink($path);
        }
    }

    public static function historyClocks(): array
    {
        return [
            '重播時鐘' => [true, '2026-12-15T09:00:00+08:00', '契約已到期'],
            '伺服器時鐘' => [false, '2026-12-15T09:00:00+08:00', '契約已到期'],
            '到期前的伺服器時鐘' => [false, '2026-11-18T09:00:00+08:00', '契約僅供查閱歷史 K 線'],
        ];
    }

    #[DataProvider('historyClocks')]
    public function test_imported_history_contract_can_be_viewed_without_becoming_tradable(bool $replaying, string $time, string $reason): void
    {
        $this->travelTo(CarbonImmutable::parse($time));
        $path = $this->archive(39000, includeNovember: true);

        try {
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();
        } finally {
            unlink($path);
        }
        if ($replaying) {
            $this->artisan('paper:replay', ['step' => 'day-open'])->assertSuccessful();
        }

        $this->actingAs(User::factory()->create());
        $roster = $this->getJson('/api/contracts')->assertOk()
            ->assertJsonCount(1, 'historical_contracts')
            ->assertJsonPath('historical_contracts.0.id', 'TX-2026-11')
            ->assertJsonPath('historical_contracts.0.has_taifex_history', true);
        $this->assertNotContains('TX-2026-11', array_column($roster->json('contracts'), 'id'));

        $this->getJson('/api/market/TX-2026-11')->assertOk()->assertJsonPath('quote', null);
        $this->getJson('/api/market/TX-2026-11/candles?interval=1d&source=taifex')->assertOk()
            ->assertJsonPath('continuous', false)
            ->assertJsonCount(1, 'candles')
            ->assertJsonPath('candles.0.trading_date', '2026-11-18')
            ->assertJsonPath('candles.0.source_contract_ids', ['TX-2026-11']);

        $response = $this->postJson('/api/orders', [
            'command_id' => (string) Str::uuid(),
            'contract_id' => 'TX-2026-11',
            'side' => 'buy',
            'effect' => 'open',
            'type' => 'market',
            'quantity' => 1,
        ])->assertOk()->assertJsonPath('result', 'rejected');
        $this->assertStringContainsString($reason, $response->json('message'));
    }

    private function archive(int $price, bool $duplicateWeek = false, bool $includeNovember = false, bool $includeUnknown = false): string
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('匯入 ZIP 需安裝 PHP zip 擴充功能。');
        }

        $file = tempnam(sys_get_temp_dir(), 'paper-taifex-import-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $header = "\xEF\xBB\xBF契約,區間起點,區間終點,交易日期或週起始日,盤別,開盤價,最高價,最低價,收盤價,成交口數\n";
        $prices = implode(',', [$price, $price + 5, $price - 5, $price + 3, 42]);
        $dates = ['TX-2026-12' => '2026-12-09'];
        if ($includeNovember) {
            $dates['TX-2026-11'] = '2026-11-18';
        }

        foreach (CandleInterval::cases() as $interval) {
            $span = match ($interval) {
                CandleInterval::Minute => 1,
                CandleInterval::FiveMinutes => 5,
                CandleInterval::TenMinutes => 10,
                CandleInterval::ThirtyMinutes => 30,
                CandleInterval::Hour => 60,
                CandleInterval::FourHours => 240,
                default => null,
            };
            $body = '';
            foreach ($dates as $contract => $date) {
                $start = CarbonImmutable::parse($date.'T08:45:00+08:00');
                $week = $start->startOfWeek();
                $fields = match ($interval) {
                    CandleInterval::Week => $week->toDateString().','.$week->addWeek()->toDateString().','.$week->toDateString().',日夜合併',
                    CandleInterval::Day => $date.','.$start->addDay()->toDateString().','.$date.',日夜合併',
                    default => $start->toIso8601String().','.$start->addMinutes($span)->toIso8601String().','.$date.',日盤',
                };
                $row = "{$contract},{$fields},{$prices}\n";
                $body .= $row;
            }
            if ($interval === CandleInterval::Week) {
                if ($duplicateWeek) {
                    $body .= $row;
                }
                if ($includeUnknown) {
                    $body .= "TX-2026-10,{$fields},{$prices}\n";
                }
            }
            $this->assertTrue($zip->addFromString($interval->value.'.csv', $header.$body));
        }

        $this->assertTrue($zip->close());

        return $file;
    }
}
