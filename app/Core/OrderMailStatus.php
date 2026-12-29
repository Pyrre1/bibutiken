<?php

/** Mail status of an order, in words, for the CSV export (61). */
class OrderMailStatus
{
    private const DATE_FORMAT = 'Y-m-d';

    public static function label(?string $infoSentAt, int $remindersCount, ?string $lastReminderAt): string
    {
        if ($remindersCount > 0) {
            $label = 'Påminnelse ×' . $remindersCount;
            return $lastReminderAt === null ? $label : $label . ' (senast ' . self::date($lastReminderAt) . ')';
        }
        if ($infoSentAt !== null) {
            return 'Info ' . self::date($infoSentAt);
        }
        return '';
    }

    private static function date(string $timestamp): string
    {
        return date(self::DATE_FORMAT, strtotime($timestamp));
    }
}
