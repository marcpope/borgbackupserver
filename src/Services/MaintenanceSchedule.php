<?php

namespace BBS\Services;

use BBS\Core\Database;

/**
 * When the server's own repository maintenance runs: the weekly compact,
 * which an admin can switch off (#272), and the repository check that an admin
 * can switch on (#591). The scheduler acts
 * on this and the Schedules page draws it (#595), so both read it here.
 */
class MaintenanceSchedule
{
    private const DEFAULTS = [
        'compact' => ['frequency' => 'weekly', 'day' => 6, 'hour' => 2],
        'check'   => ['frequency' => 'off',    'day' => 0, 'hour' => 3],
    ];

    /** Monthly is the first chosen weekday of the month. */
    public const FREQUENCIES = [
        'compact' => ['off', 'weekly'],
        'check'   => ['off', 'weekly', 'monthly'],
    ];

    /**
     * The day (0=Sunday) and hour are read in the zone the setting was saved
     * in (the saving admin's profile zone). Before that was stored, the
     * compact ran in UTC while every other schedule ran in a profile zone, so
     * "Thursday 05:00" fired at 07:00 for an admin two hours east (#556).
     *
     * @return array{frequency: string, day: int, hour: int, timezone: \DateTimeZone}
     */
    public static function get(Database $db, string $task): array
    {
        $default = self::DEFAULTS[$task];
        $rows = $db->fetchAll(
            "SELECT `key`, `value` FROM settings WHERE `key` IN (?, ?, ?, ?)",
            ["auto_{$task}_frequency", "auto_{$task}_day", "auto_{$task}_hour", "auto_{$task}_timezone"]
        );
        $set = array_filter(array_column($rows, 'value', 'key'), fn($v) => $v !== null && $v !== '');

        $frequency = $set["auto_{$task}_frequency"] ?? '';
        if (!in_array($frequency, self::FREQUENCIES[$task], true)) {
            $frequency = $default['frequency'];
        }

        try {
            $tz = new \DateTimeZone($set["auto_{$task}_timezone"] ?? 'UTC');
        } catch (\Exception $e) {
            $tz = new \DateTimeZone('UTC');
        }

        return [
            'frequency' => $frequency,
            'day' => max(0, min(6, (int) ($set["auto_{$task}_day"] ?? $default['day']))),
            'hour' => max(0, min(23, (int) ($set["auto_{$task}_hour"] ?? $default['hour']))),
            'timezone' => $tz,
        ];
    }

    /**
     * Whether it is the day, at or after the hour. Not an exact hour match,
     * so a machine that only comes online later that day still gets its run
     * (#272); the caller keeps it to one run per day.
     */
    public static function isDue(array $schedule, ?\DateTimeInterface $now = null): bool
    {
        $now = \DateTime::createFromInterface($now ?? new \DateTime())->setTimezone($schedule['timezone']);
        return self::fallsOn($schedule, $now) && (int) $now->format('G') >= $schedule['hour'];
    }

    /** The next start, in UTC; null when it is off. */
    public static function nextRun(array $schedule, ?\DateTimeInterface $now = null): ?string
    {
        $now = \DateTime::createFromInterface($now ?? new \DateTime())->setTimezone($schedule['timezone']);
        // The first given weekday of a month is never more than 35 days away.
        for ($offset = 0; $offset <= 35; $offset++) {
            $candidate = (clone $now)->modify("+{$offset} days")->setTime($schedule['hour'], 0);
            if ($candidate > $now && self::fallsOn($schedule, $candidate)) {
                return $candidate->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    private static function fallsOn(array $schedule, \DateTime $date): bool
    {
        return $schedule['frequency'] !== 'off'
            && (int) $date->format('w') === $schedule['day']
            && ($schedule['frequency'] !== 'monthly' || (int) $date->format('j') <= 7);
    }
}
