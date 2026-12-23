<?php

namespace BBS\Services;

use BBS\Core\Database;

/**
 * Locks a repository so that nothing touches it, and checks what clients
 * wrote to it (GHSA-j3qv-q6xh-wf9w).
 *
 * A client's SSH key only opens `borg serve --append-only`. That keeps old
 * data on disk, but it still takes a client's deletes, and the next compact
 * on this server makes them final. So before this server writes to a
 * repository, and about once an hour otherwise, the helper reads what was
 * added since the last check. A backup never deletes data that was already
 * there and never replaces the key; when either has happened the repository
 * is locked while everything is still on disk.
 *
 * A lock cancels the repository's jobs, pauses its schedules and closes its
 * folder to everyone but root, which also cuts off a client's open session.
 * Repositories on a remote SSH host can be locked by hand, but that only
 * stops BBS: the folder is not ours to read or close.
 */
class RepositoryLockService
{
    private const HELPER = '/usr/local/bin/bbs-ssh-helper';

    /** How long a server-side write outside the job queue may take to settle. */
    private const SETTLE_SECONDS = 600;

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /** Why a repository may not be touched right now, or null. */
    public static function refusal(array $repo): ?string
    {
        if (empty($repo['locked_at'])) {
            return null;
        }
        return 'This repository is locked. An admin has to unlock it first.';
    }

    /** The same for a repository id, e.g. from a plan, a job or an archive. */
    public static function refusalFor(?int $repoId): ?string
    {
        if (!$repoId) {
            return null;
        }
        $repo = Database::getInstance()->fetchOne("SELECT locked_at FROM repositories WHERE id = ?", [$repoId]);
        return $repo ? self::refusal($repo) : null;
    }

    /** Does a client have a locked repository? Deleting the client would delete it. */
    public static function clientHasLocked(int $agentId): bool
    {
        return Database::getInstance()->count('repositories', 'agent_id = ? AND locked_at IS NOT NULL', [$agentId]) > 0;
    }

    /**
     * Lock a repository. Returns false when it was locked already.
     *
     * @param int|null $userId      who locked it, null when BBS did
     * @param int|null $exceptJobId the job that found the problem; its worker ends it
     * @param int|null $undoSegment the last good transaction, when there is one to go back to
     */
    public function lock(int $repoId, string $reason, ?int $userId = null, ?int $exceptJobId = null, ?int $undoSegment = null): bool
    {
        $repo = $this->repository($repoId);
        if (!$repo) {
            return false;
        }

        // First come, first served: one lock, one alert.
        $claimed = $this->db->update('repositories', [
            'locked_at' => $this->db->now(),
            'locked_by' => $userId,
            'lock_reason' => $reason,
            'undo_segment' => $undoSegment,
            'undone_at' => null,
        ], 'id = ? AND locked_at IS NULL', [$repoId]);
        if ($claimed === 0) {
            return false;
        }

        $this->cancelJobs($repoId, $exceptJobId);

        $path = BorgCommandBuilder::getLocalRepoPath($repo);
        if ($path) {
            $result = $this->helper('repo-lock', [$path]);
            if (empty($result['enforced'])) {
                $this->log($repo, 'warning', "Repository \"{$repo['name']}\" is locked in BBS, but its folder could not be closed to the client"
                    . (!empty($result['error']) ? ": {$result['error']}" : ''));
            }
        }

        $this->log($repo, $userId ? 'warning' : 'error', "Repository \"{$repo['name']}\" locked: {$reason}");

        if (!$userId) {
            (new NotificationService())->notify(
                'repo_locked',
                (int) $repo['agent_id'],
                $repoId,
                "Repository \"{$repo['name']}\" on client \"{$repo['agent_name']}\" was locked. {$reason} "
                    . 'Backups and all other jobs on it are stopped until an admin unlocks it.',
                'critical',
                null,
                true
            );
        }

        return true;
    }

    /**
     * Check what clients wrote since the last check, and lock the repository
     * if they deleted anything or replaced its key.
     *
     * @param int|null $jobId the server-side job asking, if any
     * @return string|null why the repository is locked, or null when it isn't
     */
    public function check(int $repoId, ?int $jobId = null): ?string
    {
        return $this->serialized($repoId, fn() => $this->runCheck($repoId, $jobId));
    }

    /**
     * Repositories due for a check: never checked, not checked for an hour,
     * or written to by a client since. One with a server-side job on it
     * waits; that job checks for itself.
     *
     * @return int[]
     */
    public function due(): array
    {
        $maintenance = $this->db->fetchOne("SELECT `value` FROM settings WHERE `key` = 'maintenance_mode'");
        if (($maintenance['value'] ?? '0') === '1') {
            return [];
        }
        $serverSide = QueueManager::SERVER_SIDE_TYPES;
        $marks = implode(',', array_fill(0, count($serverSide), '?'));
        return array_map('intval', array_column($this->db->fetchAll("
            SELECT r.id FROM repositories r
            WHERE r.storage_type != 'remote_ssh' AND r.locked_at IS NULL
              AND (r.checked_at IS NULL
                   OR r.checked_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)
                   OR EXISTS (SELECT 1 FROM backup_jobs bj
                              WHERE bj.repository_id = r.id AND bj.completed_at > r.checked_at
                                AND bj.task_type = 'backup'))
              AND NOT EXISTS (SELECT 1 FROM backup_jobs bj
                              WHERE bj.repository_id = r.id AND bj.status IN ('sent', 'running')
                                AND bj.task_type IN ({$marks}))
            ORDER BY r.checked_at IS NOT NULL, r.checked_at", $serverSide), 'id'));
    }

    /** Call before this server writes to a repository. */
    public function beforeServerWrite(int $repoId): void
    {
        $this->db->update('repositories', ['server_write_at' => $this->db->now()], 'id = ?', [$repoId]);
    }

    /**
     * Call when this server has written to a repository, so the next check
     * starts after that write.
     *
     * @param bool $newKey the write replaced the key (a passphrase change)
     */
    public function afterServerWrite(int $repoId, ?int $jobId = null, bool $newKey = false): void
    {
        $this->serialized($repoId, fn() => $this->runCheck($repoId, $jobId, true, $newKey));
    }

    /** Forget what was checked: the repository on disk is a different one now. */
    public function forget(int $repoId): void
    {
        $this->db->update('repositories', [
            'checked_segment' => null,
            'checked_at' => null,
            'key_hash' => null,
            'key_backup' => null,
            'server_write_at' => null,
        ], 'id = ?', [$repoId]);
    }

    /** Can undo() do anything for this locked repository? */
    public function canUndo(array $repo): bool
    {
        if (empty($repo['locked_at']) || ($repo['storage_type'] ?? 'local') === 'remote_ssh') {
            return false;
        }
        return $repo['undo_segment'] !== null || $this->keyWasReplaced($repo);
    }

    /**
     * Take a locked repository back to the last transaction before the
     * client's deletes, and put its key back. It stays locked.
     *
     * @return array{ok: bool, message: string}
     */
    public function undo(int $repoId): array
    {
        return $this->serialized($repoId, function () use ($repoId) {
            $repo = $this->repository($repoId);
            if (!$repo || !$this->canUndo($repo)) {
                return ['ok' => false, 'message' => 'There is nothing to undo on this repository.'];
            }

            $segment = $repo['undo_segment'];
            $args = [BorgCommandBuilder::getLocalRepoPath($repo), $segment === null ? '-' : (string) $segment];
            $key = '';
            if ($this->keyWasReplaced($repo)) {
                $args[] = 'restore-key';
                $key = Encryption::decrypt($repo['key_backup']);
            }

            $result = $this->helper('repo-undo', $args, $key);
            if (empty($result['ok'])) {
                $error = $result['error'] ?? 'the helper gave no answer';
                $this->log($repo, 'error', "Undo failed on repository \"{$repo['name']}\": {$error}");
                return ['ok' => false, 'message' => "Undo failed: {$error}"];
            }

            $this->db->update('repositories', ['undo_segment' => null, 'undone_at' => $this->db->now()], 'id = ?', [$repoId]);
            $done = $segment === null ? 'the original key is back' : "back at transaction {$segment}" . ($key !== '' ? ', with its original key' : '');
            $this->log($repo, 'warning', "Repository \"{$repo['name']}\": the client's changes were undone, {$done}");

            return ['ok' => true, 'message' => "Undone: {$done}. The repository is still locked. Clean the client, then unlock it."];
        });
    }

    /**
     * Unlock a repository. What is on disk now becomes the starting point
     * for the next check.
     *
     * @return array{ok: bool, message: string}
     */
    public function unlock(int $repoId): array
    {
        return $this->serialized($repoId, function () use ($repoId) {
            $repo = $this->repository($repoId);
            if (!$repo || empty($repo['locked_at'])) {
                return ['ok' => false, 'message' => 'This repository is not locked.'];
            }

            $accepted = ['checked_segment' => null, 'checked_at' => null, 'key_hash' => null, 'key_backup' => null, 'server_write_at' => null];
            $scan = [];
            $path = BorgCommandBuilder::getLocalRepoPath($repo);
            // No folder: the storage is gone or not mounted. There is
            // nothing to open then, only the row to clear.
            if ($path && is_dir($path)) {
                $scan = $this->helper('repo-scan', [$path]);
                $opened = $this->helper('repo-unlock', [$path]);
                if (empty($opened['ok'])) {
                    return ['ok' => false, 'message' => 'Could not unlock the repository folder: ' . ($opened['error'] ?? 'the helper gave no answer')];
                }
                if (!empty($scan['ok'])) {
                    $accepted['checked_segment'] = $scan['last_commit'];
                    $accepted['checked_at'] = $this->db->now();
                    $accepted['key_hash'] = $scan['key_hash'];
                    $accepted['key_backup'] = $scan['key'] !== '' ? Encryption::encrypt($scan['key']) : null;
                }
            }

            $this->db->update('repositories', $accepted + [
                'locked_at' => null,
                'locked_by' => null,
                'lock_reason' => null,
                'undo_segment' => null,
            ], 'id = ?', [$repoId]);

            // Whatever held borg's own lock was cut off when the folder closed.
            if (!empty($scan['busy'])) {
                $this->queueJob($repo, 'break_lock');
            }
            // The worker calls settleAfterUndo() before it starts the check.
            if (!empty($repo['undone_at'])) {
                $this->queueJob($repo, 'repo_check');
            }

            (new NotificationService())->resolve('repo_locked', (int) $repo['agent_id'], $repoId);
            $this->log($repo, 'info', "Repository \"{$repo['name']}\" unlocked");

            return ['ok' => true, 'message' => "Repository \"{$repo['name']}\" unlocked."
                . (!empty($repo['undone_at']) ? ' A check is queued.' : '')];
        });
    }

    /**
     * borg on the client remembers the newest state it saw and refuses the
     * older one it finds after an undo. One small write from this server
     * makes the repository the newest again: the newest archive is renamed
     * and renamed back. Runs in the worker, because borg may have to
     * rebuild its cache first.
     */
    public function settleAfterUndo(int $repoId): void
    {
        $repo = $this->repository($repoId);
        if (!$repo || empty($repo['undone_at']) || !empty($repo['locked_at'])) {
            return;
        }
        $path = BorgCommandBuilder::getLocalRepoPath($repo);
        [$ok, $out] = $this->borg($repo, ['info', '--json', '--last', '1', $path]);
        $error = $ok ? 'the repository has no archives' : $out;
        // The helper mixes borg's warnings into the output.
        $start = strpos($out, "{\n");
        $newest = $ok && $start !== false
            ? (json_decode(substr($out, $start, strrpos($out, '}') - $start + 1), true)['archives'][0] ?? null)
            : null;
        $settled = false;
        if ($newest) {
            $this->beforeServerWrite($repoId);
            $temporary = $newest['name'] . '-undo';
            [$settled, $error] = $this->borg($repo, ['rename', "{$path}::{$newest['name']}", $temporary]);
            if ($settled) {
                [$back, $error] = $this->borg($repo, ['rename', "{$path}::{$temporary}", $newest['name']]);
                if (!$back) {
                    $this->log($repo, 'error', "Repository \"{$repo['name']}\": archive \"{$newest['name']}\" is now called "
                        . "\"{$temporary}\" and could not be renamed back (" . mb_substr(trim($error), 0, 300) . ')');
                }
            }
            $this->afterServerWrite($repoId);
        }
        if (!$settled) {
            $id = $this->helper('repo-scan', [$path])['repo_id'] ?? '<repository id>';
            $this->log($repo, 'warning', "Repository \"{$repo['name']}\": before the next backup, delete ~/.config/borg/security/{$id} and "
                . "~/.cache/borg/{$id} on the client, or borg will refuse the older state (" . mb_substr(trim($error), 0, 300) . ')');
        }
        $this->db->update('repositories', ['undone_at' => null], 'id = ?', [$repoId]);
    }

    /** See check(). $settled: this server's own write has just finished. */
    private function runCheck(int $repoId, ?int $jobId, bool $settled = false, bool $newKey = false): ?string
    {
        $repo = $this->repository($repoId);
        if (!$repo) {
            return null;
        }
        if (!empty($repo['locked_at'])) {
            return $repo['lock_reason'];
        }
        $path = BorgCommandBuilder::getLocalRepoPath($repo);
        if (!$path) {
            return null;
        }

        $now = $this->db->now();
        $args = [$path, $repo['checked_segment'] === null ? '-' : (string) $repo['checked_segment']];
        if ($repo['server_write_at'] !== null) {
            $args[] = 'server-wrote';
        }
        $scan = $this->helper('repo-scan', $args);
        if (empty($scan['ok'])) {
            $this->db->update('repositories', ['checked_at' => $now], 'id = ?', [$repoId]);
            $this->logOnceADay($repo, "Repository \"{$repo['name']}\" could not be checked for deletes: " . ($scan['error'] ?? 'the helper gave no answer'));
            return null;
        }

        // Closed on disk but open here, e.g. after BBS's own database was
        // restored from a backup.
        if ($scan['locked']) {
            $reason = 'Its folder on disk is locked.';
            $this->lock($repoId, $reason, null, $jobId);
            return $reason;
        }

        if ($scan['reset']) {
            $this->log($repo, 'warning', "Repository \"{$repo['name']}\" was replaced on disk by an older or different one; checking for deletes starts over from here");
            $newKey = true;
        }

        $problems = [];
        if ($scan['deleted'] > 0) {
            $when = !empty($scan['time']) ? " on {$scan['time']} UTC" : '';
            $problems[] = "The client deleted backup data ({$scan['deleted']} stored objects, starting with transaction {$scan['transaction']}{$when}).";
        }
        if ($repo['key_hash'] !== null && $repo['key_hash'] !== $scan['key_hash'] && !$newKey) {
            $problems[] = 'The repository key was replaced, and not by BBS.';
        }
        if ($problems) {
            $reason = implode(' ', $problems);
            $this->lock($repoId, $reason, null, $jobId, $scan['deleted'] > 0 ? $scan['undo_to'] : null);
            return $reason;
        }

        $update = ['checked_at' => $now];
        if ($repo['key_hash'] === null || $newKey) {
            $update['key_hash'] = $scan['key_hash'];
            $update['key_backup'] = $scan['key'] !== '' ? Encryption::encrypt($scan['key']) : null;
        }
        // While a client is writing, its transaction may be half done. It is
        // read again from the same place next time.
        if (!$scan['busy']) {
            $update['checked_segment'] = $scan['last_commit'];
            if ($settled || ($repo['server_write_at'] !== null && strtotime($repo['server_write_at']) < time() - self::SETTLE_SECONDS)) {
                $update['server_write_at'] = null;
            }
        }
        $this->db->update('repositories', $update, 'id = ?', [$repoId]);
        return null;
    }

    private function keyWasReplaced(array $repo): bool
    {
        if (empty($repo['key_backup'])) {
            return false;
        }
        $scan = $this->helper('repo-scan', [BorgCommandBuilder::getLocalRepoPath($repo)]);
        return !empty($scan['ok']) && $scan['key_hash'] !== $repo['key_hash'];
    }

    /** Run borg on the repository as its owner. Returns [ok, output]. */
    private function borg(array $repo, array $args): array
    {
        $passphrase = !empty($repo['passphrase_encrypted']) ? Encryption::decrypt($repo['passphrase_encrypted']) : '';
        if (empty($repo['ssh_unix_user'])) {
            return [false, 'the client has no system user'];
        }
        [$exit, $out, $err] = $this->run(
            array_merge(['sudo', self::HELPER, 'borg-cmd', $repo['ssh_unix_user'], '-'], $args),
            $passphrase . "\n"
        );
        return [$exit <= 1, $exit <= 1 ? $out : ($err ?: $out)];
    }

    private function cancelJobs(int $repoId, ?int $exceptJobId): void
    {
        $jobs = $this->db->fetchAll(
            "SELECT id, agent_id FROM backup_jobs WHERE repository_id = ? AND id != ? AND status IN ('queued', 'sent', 'running')",
            [$repoId, $exceptJobId ?? 0]
        );
        foreach ($jobs as $job) {
            $cancelled = $this->db->update('backup_jobs', [
                'status' => 'cancelled',
                'completed_at' => $this->db->now(),
                'error_log' => 'Cancelled: the repository was locked',
            ], "id = ? AND status IN ('queued', 'sent', 'running')", [$job['id']]);
            if ($cancelled > 0) {
                $this->db->insert('server_log', [
                    'agent_id' => $job['agent_id'],
                    'backup_job_id' => $job['id'],
                    'level' => 'warning',
                    'message' => "Job #{$job['id']} cancelled: the repository was locked",
                ]);
            }
        }
    }

    private function queueJob(array $repo, string $taskType): void
    {
        $this->db->insert('backup_jobs', [
            'agent_id' => $repo['agent_id'],
            'repository_id' => $repo['id'],
            'task_type' => $taskType,
            'status' => 'queued',
        ]);
    }

    private function repository(int $repoId): ?array
    {
        return $this->db->fetchOne("
            SELECT r.*, a.name AS agent_name, a.ssh_unix_user
            FROM repositories r JOIN agents a ON a.id = r.agent_id
            WHERE r.id = ?", [$repoId]);
    }

    /** One check, undo or unlock at a time per repository. */
    private function serialized(int $repoId, callable $work): mixed
    {
        $name = "bbs_repo_check_{$repoId}";
        $this->db->fetchOne("SELECT GET_LOCK(?, 300) AS got", [$name]);
        try {
            return $work();
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK(?) AS released", [$name]);
        }
    }

    /** Run a helper action that answers in JSON. */
    private function helper(string $action, array $args, string $stdin = ''): array
    {
        [, $out, $err] = $this->run(array_merge(['sudo', self::HELPER, $action], $args), $stdin);
        $result = json_decode(trim($out), true);
        if (!is_array($result)) {
            return ['ok' => false, 'error' => mb_substr(trim($err ?: $out), 0, 300) ?: 'no answer'];
        }
        return $result;
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function run(array $cmd, string $stdin): array
    {
        // stderr to a file: reading two pipes one after the other can hang.
        $errFile = tmpfile();
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $errFile], $pipes);
        if (!is_resource($proc)) {
            return [-1, '', 'could not start the helper'];
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($proc);
        rewind($errFile);
        return [$exit, (string) $out, (string) stream_get_contents($errFile)];
    }

    private function log(array $repo, string $level, string $message): void
    {
        $this->db->insert('server_log', [
            'agent_id' => $repo['agent_id'],
            'level' => $level,
            'message' => $message,
        ]);
    }

    private function logOnceADay(array $repo, string $message): void
    {
        $recent = $this->db->fetchOne(
            "SELECT id FROM server_log WHERE agent_id = ? AND message = ? AND created_at > ? LIMIT 1",
            [$repo['agent_id'], $message, date('Y-m-d H:i:s', time() - 86400)]
        );
        if (!$recent) {
            $this->log($repo, 'warning', $message);
        }
    }
}
