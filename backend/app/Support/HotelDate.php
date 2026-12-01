<?php

namespace App\Support;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class HotelDate
{
    public static function now(Hotel $hotel, ?CarbonInterface $at = null): CarbonImmutable
    {
        $timezone = $hotel->timezone ?: config('app.timezone');

        return $at === null
            ? CarbonImmutable::now($timezone)
            : CarbonImmutable::parse($at)->timezone($timezone);
    }

    public static function businessDay(Hotel $hotel, ?CarbonInterface $at = null): CarbonImmutable
    {
        $now = self::now($hotel, $at);
        [$hour, $minute] = self::cutoffParts($hotel);
        $cutoff = $now->setTime($hour, $minute, 0);

        return $now->lt($cutoff) ? $now->subDay()->startOfDay() : $now->startOfDay();
    }

    public static function businessDate(Hotel $hotel, ?CarbonInterface $at = null): string
    {
        return self::businessDay($hotel, $at)->toDateString();
    }

    public static function period(Hotel $hotel, ?CarbonInterface $at = null): string
    {
        return self::businessDay($hotel, $at)->format('Ym');
    }

    /**
     * Return the half-open database timestamp range for one or more business dates.
     *
     * Eloquent stores date-times in the application timezone, while a hotel's
     * business-day cutoff is expressed in the hotel's timezone. Keeping that
     * conversion explicit prevents after-midnight payments from disappearing
     * when the selected report range ends on their previous business date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function databaseRangeForBusinessDates(Hotel $hotel, string $from, string $to): array
    {
        $hotelTimezone = $hotel->timezone ?: config('app.timezone');
        $databaseTimezone = config('app.timezone');
        $cutoff = substr((string) ($hotel->business_day_starts_at ?: '05:00:00'), 0, 8);

        return [
            CarbonImmutable::parse($from.' '.$cutoff, $hotelTimezone)->timezone($databaseTimezone),
            CarbonImmutable::parse($to.' '.$cutoff, $hotelTimezone)->addDay()->timezone($databaseTimezone),
        ];
    }

    /** @return array{0: string, 1: string} */
    public static function rangeForPeriod(Hotel $hotel, string $period, ?CarbonInterface $at = null): array
    {
        $day = self::businessDay($hotel, $at);

        return match ($period) {
            'yesterday' => [$day->subDay()->toDateString(), $day->subDay()->toDateString()],
            'last_7' => [$day->subDays(6)->toDateString(), $day->toDateString()],
            'week' => [$day->startOfWeek()->toDateString(), $day->endOfWeek()->toDateString()],
            'month' => [$day->startOfMonth()->toDateString(), $day->endOfMonth()->toDateString()],
            'last_month' => [$day->subMonthNoOverflow()->startOfMonth()->toDateString(), $day->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'year' => [$day->startOfYear()->toDateString(), $day->endOfYear()->toDateString()],
            default => [$day->toDateString(), $day->toDateString()],
        };
    }

    /** @return array{0: string, 1: string} */
    public static function previousRange(string $from, string $to, ?string $period = null): array
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->startOfDay();
        if (in_array($period, ['month', 'last_month'], true)) {
            $previous = $start->subMonthNoOverflow();

            return [$previous->startOfMonth()->toDateString(), $previous->endOfMonth()->toDateString()];
        }
        $days = $start->diffInDays($end) + 1;
        $previousTo = $start->subDay();

        return [$previousTo->subDays($days - 1)->toDateString(), $previousTo->toDateString()];
    }

    /** @return array{0: int, 1: int} */
    private static function cutoffParts(Hotel $hotel): array
    {
        $raw = substr((string) ($hotel->business_day_starts_at ?: '05:00:00'), 0, 8);
        $parts = array_pad(explode(':', $raw), 2, '0');

        return [(int) $parts[0], (int) $parts[1]];
    }
}
