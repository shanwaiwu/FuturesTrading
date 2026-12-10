<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class TaifexCandleImport
{
    private const HEADER = [
        '契約', '區間起點', '區間終點', '交易日期或週起始日', '盤別',
        '開盤價', '最高價', '最低價', '收盤價', '成交口數',
    ];

    public function __construct(private readonly MarketFixtures $fixtures) {}

    public function archive(string $path): int
    {
        if (!class_exists(ZipArchive::class)) {
            throw new DomainException('匯入 ZIP 需安裝 PHP zip 擴充功能。');
        }

        $archive = new ZipArchive;
        if (!is_file($path) || $archive->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new DomainException('無法開啟指定的本機 K 線 ZIP 檔案。');
        }

        try {
            return DB::transaction(function () use ($archive) {
                if (!DB::table('paper_contracts')->exists()) {
                    $this->fixtures->load();
                }

                $historyContracts = array_map(function (array $contract) {
                    $contract['listed_at'] = CarbonImmutable::parse($contract['listed_at'], Market::TIMEZONE)->timestamp;
                    $contract['expires_at'] = CarbonImmutable::parse($contract['expires_at'], Market::TIMEZONE)->timestamp;

                    return $contract;
                }, MarketFixtures::taifexHistoryContracts());
                DB::table('paper_contracts')->upsert($historyContracts, ['id']);

                $contracts = DB::table('paper_contracts')->pluck('id')->flip()->all();
                $count = 0;

                foreach (CandleInterval::cases() as $interval) {
                    $count += $this->importInterval($archive, $interval, $contracts);
                }

                return $count;
            });
        } finally {
            $archive->close();
        }
    }

    /** @param array<string, int> $contracts */
    private function importInterval(ZipArchive $archive, CandleInterval $interval, array $contracts): int
    {
        $name = $interval->value.'.csv';
        $stream = $archive->getStream($name);
        if ($stream === false) {
            throw new DomainException("ZIP 內缺少 {$name}。");
        }

        try {
            $header = fgetcsv($stream, escape: '');
            if (isset($header[0])) {
                $header[0] = substr($header[0], str_starts_with($header[0], "\xEF\xBB\xBF") ? 3 : 0);
            }
            if ($header !== self::HEADER) {
                throw new DomainException("{$name} 的 CSV 欄位不符合期交所 K 線匯出格式。");
            }

            $batch = [];
            $seen = [];
            $line = 1;
            while (($fields = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                $row = $this->parseRow($fields, $interval, $contracts);
                if ($row === null) {
                    throw new DomainException("{$name} 第 {$line} 筆 CSV 記錄的 K 線資料無效。");
                }

                $key = $row['contract_id'].'@'.$row['time'];
                if (isset($seen[$key])) {
                    throw new DomainException("{$name} 第 {$line} 筆 CSV 記錄的契約及時間重複。");
                }
                $seen[$key] = true;
                $batch[] = $row;

                if (count($batch) === 80) {
                    $this->upsert($batch);
                    $batch = [];
                }
            }

            if ($seen === [] || !feof($stream)) {
                throw new DomainException("{$name} 缺少可讀取的 K 線資料。");
            }

            $this->upsert($batch);

            return count($seen);
        } finally {
            fclose($stream);
        }
    }

    /** @param array<string, int> $contracts */
    private function parseRow(array $fields, CandleInterval $interval, array $contracts): ?array
    {
        if (count($fields) !== count(self::HEADER)) {
            return null;
        }

        [$contract, $start, $stop, $tradingDate, $session, $open, $high, $low, $close, $volume] = $fields;
        if (!isset($contracts[$contract])) {
            return null;
        }

        $calendar = $interval === CandleInterval::Day || $interval === CandleInterval::Week;
        $format = $calendar ? 'Y-m-d' : 'Y-m-d\TH:i:sP';
        $start = $this->date($format, $start);
        $stop = $this->date($format, $stop);
        $date = $this->date('Y-m-d', $tradingDate);
        if ($start === null || $stop === null || $date === null || $stop <= $start
            || !$this->validSession($interval, $session, $start, $stop, $date)) {
            return null;
        }

        $open = $this->integer($open, 1);
        $high = $this->integer($high, 1);
        $low = $this->integer($low, 1);
        $close = $this->integer($close, 1);
        $volume = $this->integer($volume, 0);
        if (in_array(false, [$open, $high, $low, $close, $volume], true)
            || $low > min($open, $close) || max($open, $close) > $high) {
            return null;
        }

        return [
            'contract_id' => $contract,
            'interval' => $interval->value,
            'time' => $start->getTimestamp(),
            'end_time' => $stop->getTimestamp(),
            'trading_date' => $tradingDate,
            'session' => $session,
            'open' => $open,
            'high' => $high,
            'low' => $low,
            'close' => $close,
            'volume' => $volume,
        ];
    }

    private function validSession(
        CandleInterval $interval,
        string $session,
        DateTimeImmutable $start,
        DateTimeImmutable $stop,
        DateTimeImmutable $date,
    ): bool {
        if ($interval === CandleInterval::Day || $interval === CandleInterval::Week) {
            $days = $interval === CandleInterval::Day ? 1 : 7;

            return $session === '日夜合併' && $start == $date && $stop == $start->modify("+{$days} days")
                && ($days === 1 || $start->format('N') === '1');
        }

        if ($start->format('P') !== '+08:00' || $stop->format('P') !== '+08:00') {
            return false;
        }

        $day = $start->format('Y-m-d');
        $tradingDay = $date->format('Y-m-d');

        return match ($session) {
            '日盤' => $day === $tradingDay,
            '夜盤' => $day <= $tradingDay,
            default => false,
        };
    }

    private function date(string $format, ?string $value): ?DateTimeImmutable
    {
        if ($value === null || str_contains($value, "\0")) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone(Market::TIMEZONE));

        return $date !== false && $date->format($format) === $value ? $date : null;
    }

    private function integer(?string $value, int $min): int|false
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
    }

    private function upsert(array $batch): void
    {
        DB::table('paper_taifex_candles')->upsert($batch, ['contract_id', 'interval', 'time'], [
            'end_time', 'trading_date', 'session', 'open', 'high', 'low', 'close', 'volume',
        ]);
    }
}
