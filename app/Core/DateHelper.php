<?php

class DateHelper
{
    public static function resolveWeekYear(DateTime $date): array
    {
        return [
            (int) $date->format('o'),
            (int) $date->format('W')
        ];
    }

    /**
     * ISO-8601 [year, week] for the week containing $today and the week after.
     * Adding 7 days (not week + 1) handles week 53 and the year rollover.
     */
    public static function thisAndNextWeek(DateTime $today): array
    {
        $nextWeekDay = (clone $today)->modify('+7 days');

        return [
            self::resolveWeekYear($today),
            self::resolveWeekYear($nextWeekDay),
        ];
    }

    public static function getWeekDates(DateTime $date): array
    {
        $monday = clone $date;
        $monday->modify('monday this week');

        $dates = [];

        for ($i = 0; $i < 7; $i++) {
            $day = clone $monday;
            $day->modify("+{$i} days");

            $dates[$i + 1] = $day->format('d/m');
        }

        return $dates;
    }
}