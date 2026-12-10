<?php

namespace App\Console\Commands;

use App\PaperMarket\Market;
use App\PaperMarket\Replay;
use DomainException;
use Illuminate\Console\Command;

class ReplayPaperMarket extends Command
{
    protected $signature = 'paper:replay {step? : 指定步驟}
        {--status : 顯示目前進度}
        {--backfill : 補入日曆、模擬成交歷史與已重播步驟的市場成交}';

    protected $description = '依模擬日曆重播行情並推進伺服器時鐘';

    public function handle(Replay $replay, Market $market): int
    {
        try {
            if ($this->option('backfill')) {
                if ($this->option('status') || $this->argument('step') !== null) {
                    $this->error('請單獨執行 --backfill。');

                    return self::FAILURE;
                }

                $replay->backfillHistory();
                $this->info('已補入模擬成交歷史。');
            }

            $step = $this->option('status') || $this->option('backfill')
                ? $replay->current()
                : $replay->advance($this->argument('step'));
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($step === null) {
            $this->info('尚未開始重播。');

            return self::SUCCESS;
        }

        $time = $market->now()->setTimezone(Market::TIMEZONE)->toIso8601String();
        $this->info("重播步驟 {$step}，臺灣時間 {$time}");

        return self::SUCCESS;
    }
}
