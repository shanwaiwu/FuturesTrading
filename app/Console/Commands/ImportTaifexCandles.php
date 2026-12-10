<?php

namespace App\Console\Commands;

use App\PaperMarket\TaifexCandleImport;
use DomainException;
use Illuminate\Console\Command;

class ImportTaifexCandles extends Command
{
    protected $signature = 'paper:import-taifex {archive : 本機期交所 K 線 ZIP 檔案路徑}';

    protected $description = '匯入期交所歷史 K 線';

    public function handle(TaifexCandleImport $importer): int
    {
        try {
            $count = $importer->archive($this->argument('archive'));
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("已匯入 {$count} 筆期交所 K 線。");

        return self::SUCCESS;
    }
}
