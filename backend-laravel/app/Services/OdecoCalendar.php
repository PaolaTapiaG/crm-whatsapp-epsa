<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class OdecoCalendar
{
    public static function afterWorkingDays(CarbonImmutable $from, int $days): CarbonImmutable
    {
        $date = $from->setTimezone('America/La_Paz');
        $holidays = config('crm.odeco_holidays', []);
        while ($days > 0) {
            $date = $date->addDay();
            if ($date->isWeekday() && !in_array($date->toDateString(), $holidays, true)) {
                $days--;
            }
        }

        return $date->utc();
    }

    public static function responseTarget(CarbonImmutable $received, ?string $rule): ?CarbonImmutable
    {
        return match ($rule) {
            'interruption' => self::afterWorkingDays($received, 3),
            'ordinary' => self::afterWorkingDays($received, 15),
            default => null,
        };
    }
}
