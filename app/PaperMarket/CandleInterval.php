<?php

namespace App\PaperMarket;

use Carbon\CarbonImmutable;
use Carbon\WeekDay;

enum CandleInterval: string
{
    case Minute = '1m';
    case FiveMinutes = '5m';
    case TenMinutes = '10m';
    case ThirtyMinutes = '30m';
    case Hour = '1h';
    case FourHours = '4h';
    case Day = '1d';
    case Week = '1w';

    public function pageStart(CarbonImmutable $before): CarbonImmutable
    {
        return match ($this) {
            self::Minute => $before->subDay(),
            self::FiveMinutes, self::TenMinutes => $before->subDays(3),
            self::ThirtyMinutes, self::Hour, self::FourHours => $before->subDays(7),
            self::Day => $before->subDays(21),
            self::Week => $before->subWeeks(4),
        };
    }

    public function bucket(Contract $contract, TradingSession $session, int $time): ?array
    {
        $open = $session->starts_at->timestamp;
        $close = min($session->ends_at->timestamp, $contract->expires_at->timestamp);

        if ($time < max($open, $contract->listed_at->timestamp) || $time >= $close) {
            return null;
        }

        if ($this === self::Day || $this === self::Week) {
            $date = CarbonImmutable::parse($session->trading_date, Market::TIMEZONE);
            if ($this === self::Day) {
                return ['time' => $date->timestamp, 'trading_date' => $session->trading_date];
            }

            $monday = $date->startOfWeek(WeekDay::Monday);

            return ['time' => $monday->timestamp, 'week_start' => $monday->toDateString()];
        }

        $seconds = match ($this) {
            self::Minute => 60,
            self::FiveMinutes => 300,
            self::TenMinutes => 600,
            self::ThirtyMinutes => 1800,
            self::Hour => 3600,
            self::FourHours => 14400,
        };
        $start = $open + intdiv($time - $open, $seconds) * $seconds;

        return ['time' => $start, 'end_time' => min($start + $seconds, $close)];
    }
}
