<?php

use App\PaperMarket\CandleInterval;

require __DIR__.'/../../vendor/autoload.php';

$path = $argv[1] ?? null;
$only = $argv[2] ?? null;
$contracts = [
    'TX-2026-11' => [
        'sessions' => [['2026-11-18 08:45', '2026-11-18 13:30', '2026-11-18', '日盤', 38000]],
        'days' => ['2026-11-16' => 38000, '2026-11-17' => 38010, '2026-11-18' => 38020],
        'weeks' => ['2026-11-09' => 37900, '2026-11-16' => 38000],
    ],
    'TX-2026-12' => [
        'sessions' => [
            ['2026-11-18 15:00', '2026-11-18 23:20', '2026-11-19', '夜盤', 39000],
            ['2026-12-09 13:44', '2026-12-09 13:45', '2026-12-09', '日盤', 39100],
        ],
        'days' => ['2026-11-19' => 39000, '2026-11-20' => 39010, '2026-12-09' => 39100],
        'weeks' => ['2026-11-16' => 39000],
    ],
    'TX-2027-01' => [
        'sessions' => [['2026-12-09 13:43', '2026-12-09 13:44', '2026-12-09', '日盤', 39200]],
        'days' => ['2026-12-09' => 39200],
        'weeks' => ['2026-12-07' => 39200],
    ],
];

if ($path === null || ($only !== null && !isset($contracts[$only]))) {
    fwrite(STDERR, "請指定測試 ZIP 的輸出路徑，可另指定單一契約代號。\n");
    exit(1);
}

$archive = new ZipArchive;
if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('無法建立測試 K 線 ZIP。');
}

$timezone = new DateTimeZone('Asia/Taipei');
foreach (CandleInterval::cases() as $interval) {
    $csv = fopen('php://memory', 'r+');
    fputcsv($csv, [
        '契約', '區間起點', '區間終點', '交易日期或週起始日', '盤別',
        '開盤價', '最高價', '最低價', '收盤價', '成交口數',
    ], escape: '');

    foreach ($only === null ? $contracts : [$only => $contracts[$only]] as $contract => $data) {
        if ($interval === CandleInterval::Day || $interval === CandleInterval::Week) {
            $daily = $interval === CandleInterval::Day;
            foreach ($data[$daily ? 'days' : 'weeks'] as $date => $price) {
                $end = (new DateTimeImmutable($date, $timezone))->modify($daily ? '+1 day' : '+1 week');
                fputcsv($csv, [$contract, $date, $end->format('Y-m-d'), $date, '日夜合併',
                    $price, $price + 10, $price - 5, $price + 2, 100], escape: '');
            }

            continue;
        }

        $duration = match ($interval) {
            CandleInterval::Minute => 1,
            CandleInterval::FiveMinutes => 5,
            CandleInterval::TenMinutes => 10,
            CandleInterval::ThirtyMinutes => 30,
            CandleInterval::Hour => 60,
            CandleInterval::FourHours => 240,
        };
        foreach ($data['sessions'] as [$start, $end, $date, $session, $basePrice]) {
            $start = new DateTimeImmutable($start, $timezone);
            $end = new DateTimeImmutable($end, $timezone);
            $index = 0;
            for ($time = $start; $time < $end; $time = $stop) {
                $stop = min($time->modify("+{$duration} minutes"), $end);
                $price = $basePrice + $index++ % 17;
                fputcsv($csv, [$contract, $time->format(DATE_ATOM), $stop->format(DATE_ATOM), $date, $session,
                    $price, $price + 10, $price - 5, $price + 2, 100], escape: '');
            }
        }
    }

    rewind($csv);
    $archive->addFromString($interval->value.'.csv', stream_get_contents($csv));
    fclose($csv);
}

if (!$archive->close()) {
    throw new RuntimeException('無法寫入測試 K 線 ZIP。');
}
