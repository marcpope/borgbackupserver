<?php

namespace BBS\Core;

/**
 * Fits tool output into a TEXT column (65,535 bytes). An oversized value
 * does not get cut by MySQL: the insert fails, and in the scheduler that
 * killed the worker before the job's result was recorded. The start and
 * the end are kept, since that is where tools put their errors, and the cut
 * never splits a UTF-8 character.
 */
class LogText
{
    public const MAX = 60000;

    public static function fit(?string $text, int $max = self::MAX): ?string
    {
        if ($text === null || strlen($text) <= $max) {
            return $text;
        }
        $head = mb_strcut($text, 0, 4000, 'UTF-8');
        $tail = mb_strcut($text, strlen($text) - ($max - 4100), null, 'UTF-8');
        $cut = strlen($text) - strlen($head) - strlen($tail);
        return $head . "\n[... " . number_format($cut) . " bytes cut ...]\n" . $tail;
    }
}
