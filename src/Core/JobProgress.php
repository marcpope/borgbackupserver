<?php

namespace BBS\Core;

/**
 * How far a job has got, for every progress bar. The JavaScript copies in
 * queue/index.php and queue/detail.php follow the same rules.
 *
 * A running backup is measured in bytes against what the plan's last backup
 * stored (bytes_expected). File counts misread a backup whose data sits in a
 * few large files: a SQL Server .bak is one file, so the bar showed 0 of 1
 * until the dump was stored, and a mixed plan sat at 100% while its last
 * large file went up (#596). The estimate is held under 100 until the job
 * finishes. Without it (a plan's first run) file counts are used, then byte
 * totals, which restores report (#546).
 */
class JobProgress
{
    /** Jobs whose files_* columns hold borg's phase counts, not files. */
    private const COUNT_ONLY = ['repo_check', 'repo_repair', 'archive_delete'];

    /**
     * @return array{percent: ?int, by_bytes: bool, bytes_total: int}
     *   bytes_total is the byte figure the percentage is measured against
     *   (the estimate while it is in use), 0 when there is none.
     */
    public static function of(array $job): array
    {
        $filesTotal = (int) ($job['files_total'] ?? 0);
        $filesDone = (int) ($job['files_processed'] ?? 0);
        $bytesTotal = (int) ($job['bytes_total'] ?? 0);
        $bytesDone = (int) ($job['bytes_processed'] ?? 0);
        $expected = (int) ($job['bytes_expected'] ?? 0);

        if (in_array($job['task_type'] ?? '', self::COUNT_ONLY, true)) {
            $pct = $filesTotal > 0 ? min(100, (int) round($filesDone / $filesTotal * 100)) : null;
            return ['percent' => $pct, 'by_bytes' => false, 'bytes_total' => 0];
        }
        if (($job['status'] ?? '') === 'running' && $bytesTotal <= 0 && $expected > 0 && $bytesDone > 0) {
            return ['percent' => min(99, (int) round($bytesDone / $expected * 100)), 'by_bytes' => true, 'bytes_total' => $expected];
        }
        if ($filesTotal > 0) {
            return ['percent' => min(100, (int) round($filesDone / $filesTotal * 100)), 'by_bytes' => false, 'bytes_total' => $bytesTotal];
        }
        if ($bytesTotal > 0 && $bytesDone > 0) {
            return ['percent' => min(100, (int) round($bytesDone / $bytesTotal * 100)), 'by_bytes' => true, 'bytes_total' => $bytesTotal];
        }
        return ['percent' => null, 'by_bytes' => false, 'bytes_total' => $bytesTotal];
    }
}
