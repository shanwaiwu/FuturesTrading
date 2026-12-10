<?php

namespace Tests\Feature;

use App\PaperMarket\CandleInterval;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class TaifexCandleImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_reads_each_interval_and_reimports_without_changing_replay(): void
    {
        $this->artisan('paper:replay', ['step' => 'day-open'])->assertSuccessful();
        $replay = DB::table('paper_market_replay')->first();
        $path = $this->archive(39000);

        try {
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();
            $this->artisan('paper:import-taifex', ['archive' => $path])->assertSuccessful();

            $this->assertDatabaseCount('paper_taifex_candles', 8);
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

    private function archive(int $price, bool $duplicateWeek = false): string
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('匯入 ZIP 需安裝 PHP zip 擴充功能。');
        }

        $file = tempnam(sys_get_temp_dir(), 'paper-taifex-import-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $header = "\xEF\xBB\xBF契約,區間起點,區間終點,交易日期或週起始日,盤別,開盤價,最高價,最低價,收盤價,成交口數\n";
        $prices = implode(',', [$price, $price + 5, $price - 5, $price + 3, 42]);
        $start = CarbonImmutable::parse('2026-12-09T08:45:00+08:00');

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
            $fields = match ($interval) {
                CandleInterval::Week => '2026-12-07,2026-12-14,2026-12-07,日夜合併',
                CandleInterval::Day => '2026-12-09,2026-12-10,2026-12-09,日夜合併',
                default => $start->toIso8601String().','.$start->addMinutes($span)->toIso8601String().',2026-12-09,日盤',
            };
            $row = "TX-2026-12,{$fields},{$prices}\n";
            $body = $duplicateWeek && $interval === CandleInterval::Week ? $row.$row : $row;
            $this->assertTrue($zip->addFromString($interval->value.'.csv', $header.$body));
        }

        $this->assertTrue($zip->close());

        return $file;
    }
}
