<?php

$timezone = new DateTimeZone('Asia/Taipei');
$historyStart = new DateTimeImmutable('2026-10-22', $timezone);
$calendarEnd = new DateTimeImmutable('2026-12-17', $timezone);
$sessions = [];
$previousDate = null;

foreach (new DatePeriod($historyStart, new DateInterval('P1D'), $calendarEnd) as $day) {
    if ((int) $day->format('N') > 5) {
        continue;
    }

    $date = $day->format('Y-m-d');
    if ($previousDate !== null) {
        $nightEnd = (new DateTimeImmutable($previousDate, $timezone))->modify('+1 day')->format('Y-m-d');
        $sessions[] = [
            'id' => $date.'-night',
            'trading_date' => $date,
            'kind' => 'night',
            'starts_at' => $previousDate.' 15:00:00',
            'ends_at' => $nightEnd.' 05:00:00',
        ];
    }

    $sessions[] = [
        'id' => $date.'-day',
        'trading_date' => $date,
        'kind' => 'day',
        'starts_at' => $date.' 08:45:00',
        'ends_at' => $date.' 13:45:00',
    ];
    $previousDate = $date;
}

$sessions[] = [
    'id' => '2027-01-20-day',
    'trading_date' => '2027-01-20',
    'kind' => 'day',
    'starts_at' => '2027-01-20 08:45:00',
    'ends_at' => '2027-01-20 13:45:00',
];

return [
    'contracts' => [
        [
            'id' => 'TX-2026-12',
            'code' => 'TX',
            'name' => '臺股期貨',
            'expiry_month' => '2026-12',
            'tick_size' => 1,
            'listed_at' => '2026-10-22 08:45:00',
            'expires_at' => '2026-12-16 13:30:00',
        ],
        [
            'id' => 'TX-2027-01',
            'code' => 'TX',
            'name' => '臺股期貨',
            'expiry_month' => '2027-01',
            'tick_size' => 1,
            'listed_at' => '2026-11-19 08:45:00',
            'expires_at' => '2027-01-20 13:30:00',
        ],
    ],
    'sessions' => $sessions,
];
