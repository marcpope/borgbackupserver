<?php

namespace BBS\Services;

use BBS\Core\Database;

/**
 * Raised when the staging volume cannot hold the requested selection.
 * Separate from a generic failure so a caller can report the size figures
 * rather than just "it didn't work".
 */
class InsufficientSpaceException extends \RuntimeException
{
    public int $neededBytes;
    public int $freeBytes;

    public function __construct(string $message, int $neededBytes, int $freeBytes)
    {
        parent::__construct($message);
        $this->neededBytes = $neededBytes;
        $this->freeBytes = $freeBytes;
    }
}

/**
 * Streams a selection from an archive back as a .tar.gz.
 *
 * The web page and the API share this one implementation: spooling on the
 * data volume rather than the OS disk, a disk pre-flight, remote-SSH key
 * handling, export through the privileged helper, and stopping borg when the
 * client hangs up. Failures are thrown, and each caller reports in its own
 * idiom.
 */
class ArchiveDownloadService
{
    /** Held back until this much is ready, so an early failure is still an error page. */
    private const HEAD_BYTES = 65536;

    /** CRC and length at the end of a gzip stream. */
    private const GZIP_TRAILER = 8;

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /**
     * Export and stream. Sends headers and the body itself, so nothing may be
     * written to the response before calling it.
     *
     * borg writes the .tar.gz to a spool file and this sends it on while it
     * grows. Piping borg straight to the browser would hold the repository
     * lock for as long as the download takes, and a backup gives up on that
     * lock after 10 minutes. gzip runs at its fastest level for the same reason.
     *
     * @param array $agent   the client row
     * @param array $archive the archive row, joined with its repository
     * @param array $selectedFiles paths to include; empty means the whole archive
     * @throws InsufficientSpaceException|\RuntimeException
     */
    public function stream(array $agent, array $archive, array $selectedFiles): void
    {
        $id = (int) $agent['id'];
        $archive_id = (int) $archive['id'];

        if (($locked = RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            throw new \RuntimeException($locked);
        }

        // Build environment — server-side execution uses local paths
        $repo = [
            'path' => $archive['repo_path'],
            'passphrase_encrypted' => $archive['passphrase_encrypted'],
            'encryption' => $archive['encryption'],
            'agent_id' => $archive['repo_agent_id'] ?? $id,
            'name' => $archive['repo_name'] ?? '',
            'storage_type' => $archive['storage_type'] ?? 'local',
            'storage_location_id' => $archive['storage_location_id'] ?? null,
        ];
        $isRemoteSsh = ($repo['storage_type'] === 'remote_ssh');
        $localPath = $isRemoteSsh ? $archive['repo_path'] : \BBS\Services\BorgCommandBuilder::getLocalRepoPath($repo);
        $env = \BBS\Services\BorgCommandBuilder::buildEnv($repo, false);

        // Spool under the data volume, NOT the OS disk (#344):
        // /tmp lives on the (often small) root filesystem — a large download
        // filled it and starved borg-serve of temp space, crashing every
        // running backup. /var/bbs is the volume actually sized for backups.
        $stagingBase = '/var/bbs/tmp';
        if (!is_dir($stagingBase) && !@mkdir($stagingBase, 0770, true)) {
            $stagingBase = sys_get_temp_dir(); // fall back to /tmp if the volume is unwritable
        }

        // Pre-flight: refuse up front when the staging disk can't hold the
        // selection, instead of dying part way with a full disk.
        $neededBytes = $this->estimateDownloadBytes($id, $archive_id, $selectedFiles, (int) $archive['original_size']);
        $freeBytes = (float) @disk_free_space($stagingBase);
        if ($neededBytes !== null && $freeBytes > 0 && $neededBytes * 1.05 > $freeBytes) {
            throw new InsufficientSpaceException(sprintf(
                'Not enough space to prepare this download: it needs about %s, but only %s is free on the server (%s). Download a smaller selection or free up space.',
                ServerStats::formatBytes((int) $neededBytes),
                ServerStats::formatBytes((int) $freeBytes),
                $stagingBase
            ), (int) $neededBytes, (int) $freeBytes);
        }

        // Exporting and streaming a large selection takes far longer than
        // PHP's default 30 seconds of script time, which cut downloads off
        // part way (around 500 MB) with a truncated .tar.gz.
        set_time_limit(0);

        // Keep running when the browser hangs up, so borg gets stopped below.
        ignore_user_abort(true);

        // The spool is unlinked as soon as both ends are open: the space comes
        // back when they close, however the request ends.
        $spoolPath = $stagingBase . '/bbs-download-' . bin2hex(random_bytes(8));
        $spoolOut = @fopen($spoolPath, 'xb');
        $spool = $spoolOut ? @fopen($spoolPath, 'rb') : false;
        @unlink($spoolPath);
        $stderr = tmpfile();
        if (!$spoolOut || !$spool || !$stderr) {
            throw new \RuntimeException("Cannot write to {$stagingBase}");
        }

        $remoteSshKeyFile = null; // Track temp SSH key for cleanup
        $proc = null;
        $stdin = null;
        $exitCode = null; // Null while borg runs

        try {
            $paths = [];
            foreach ($selectedFiles as $path) {
                $path = trim($path, '/');
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
            $borgArchive = $localPath . '::' . $archive['archive_name'];

            // Local repos: Use SSH helper to run borg as the repo-owning user
            // (www-data can't read repo files owned by the bbs-* user)
            $sshUser = $agent['ssh_unix_user'] ?? '';
            $useHelper = !$isRemoteSsh && !empty($sshUser);

            if ($useHelper) {
                // Passphrase piped on stdin ("-" marker) so it's not in argv.
                $cmd = array_merge(['sudo', '/usr/local/bin/bbs-ssh-helper', 'borg-export-tar', $sshUser, '-', $borgArchive], $paths);
                $envStrings = null; // helper handles env; null inherits current env (for PATH)
            } else {
                $cmd = ['borg', 'export-tar', '--tar-filter=gzip -1'];
                if ($isRemoteSsh && !empty($archive['remote_ssh_key_encrypted'])) {
                    // Remote SSH repos: run borg over SSH from BBS server
                    try {
                        $sshKey = \BBS\Services\Encryption::decrypt($archive['remote_ssh_key_encrypted']);
                    } catch (\Exception $e) {
                        $sshKey = $archive['remote_ssh_key_encrypted'];
                    }
                    $remoteSshKeyFile = tempnam(sys_get_temp_dir(), 'bbs-ssh-');
                    // Normalize line endings (Windows \r\n → Unix \n) and ensure trailing newline
                    $sshKey = str_replace("\r\n", "\n", $sshKey);
                    $sshKey = str_replace("\r", "\n", $sshKey);
                    $sshKey = rtrim($sshKey) . "\n";
                    file_put_contents($remoteSshKeyFile, $sshKey);
                    chmod($remoteSshKeyFile, 0600);

                    $port = (int) ($archive['remote_port'] ?? 22);
                    $env['BORG_RSH'] = "ssh -i {$remoteSshKeyFile} -p {$port} -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=30 -o LogLevel=ERROR";

                    if (RemoteSshService::safeBorgPath($archive['borg_remote_path'] ?? null) !== null) {
                        $cmd[] = '--remote-path=' . RemoteSshService::safeBorgPath($archive['borg_remote_path']);
                    }
                }
                // "--" so the selected paths can only ever be paths, never options.
                $cmd = array_merge($cmd, ['--', $borgArchive, '-'], $paths);

                $envStrings = [];
                foreach ($_SERVER as $k => $v) {
                    if (is_string($v)) $envStrings[$k] = $v;
                }
                foreach ($env as $k => $v) {
                    $envStrings[$k] = $v;
                }
            }

            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $spoolOut, 2 => $stderr], $pipes, null, $envStrings);
            if (!is_resource($proc)) {
                throw new \RuntimeException('Failed to run borg export-tar');
            }
            fclose($spoolOut);
            $stdin = $pipes[0];
            if ($useHelper) {
                // Left open: the helper stops borg when this pipe closes.
                fwrite($stdin, ($env['BORG_PASSPHRASE'] ?? '') . "\n");
            }

            // PHP before 8.3 reports the exit code only once.
            $poll = function () use ($proc, &$exitCode): void {
                if ($exitCode === null && !($status = proc_get_status($proc))['running']) {
                    $exitCode = $status['exitcode'];
                }
            };

            // Wait for the start of the file, or for borg to finish. Until the
            // first byte goes out a failure can still be reported properly.
            for ($poll(); $exitCode === null && fstat($spool)['size'] < self::HEAD_BYTES; $poll()) {
                usleep(100000);
            }

            if ($exitCode !== null) {
                $borgOutput = $this->borgOutput($stderr);
                if ($exitCode < 0 || $exitCode > 1) {
                    $this->logFailure($id, $exitCode, $borgOutput);
                    throw new \RuntimeException('borg export-tar failed (exit ' . $exitCode . '): ' . substr($borgOutput, 0, 500));
                }
                if ($this->isEmptyTar($spool)) {
                    $this->logFailure($id, $exitCode, $borgOutput);
                    throw new \RuntimeException('None of the selected files were found in the archive. ' . substr($borgOutput, 0, 300));
                }
            }

            // Generate filename
            $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $agent['name'] . '-' . $archive['archive_name']);

            // Clear any buffered output (e.g. debug notices)
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $safeName . '.tar.gz"');
            header('Cache-Control: no-cache');
            if ($exitCode !== null) {
                header('Content-Length: ' . fstat($spool)['size']);
            }

            // The gzip trailer goes out only once borg has succeeded, so a
            // download that failed part way doesn't unpack as a complete one.
            $sent = 0;
            while (true) {
                $poll(); // before the size, so a finished borg means a final size
                $finished = $exitCode === 0 || $exitCode === 1;
                $ready = fstat($spool)['size'] - ($finished ? 0 : self::GZIP_TRAILER) - $sent;
                if ($ready <= 0) {
                    if ($exitCode !== null) {
                        break;
                    }
                    usleep(100000);
                    continue;
                }
                fseek($spool, $sent); // also clears the end-of-file flag
                $chunk = fread($spool, min($ready, 1048576));
                echo $chunk;
                flush();
                $sent += strlen($chunk);
                if (connection_aborted()) {
                    break;
                }
            }

            if ($exitCode !== null && !$finished) {
                $this->logFailure($id, $exitCode, $this->borgOutput($stderr));
            }
        } finally {
            if (is_resource($stdin)) {
                fclose($stdin);
            }
            if (is_resource($proc)) {
                if ($exitCode === null && !$useHelper) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
            if ($remoteSshKeyFile && file_exists($remoteSshKeyFile)) {
                @unlink($remoteSshKeyFile);
            }
        }

        exit;
    }

    /** What borg printed, up to 4000 characters. */
    private function borgOutput($stderr): string
    {
        rewind($stderr);
        return trim((string) stream_get_contents($stderr, 4000));
    }

    /**
     * Log borg's output so it survives the failed request. Never throws: the
     * download may already be on its way to the browser.
     */
    private function logFailure(int $agentId, int $exitCode, string $borgOutput): void
    {
        try {
            $this->db->insert('server_log', [
                'agent_id' => $agentId,
                'level' => 'error',
                'message' => "Download failed — borg export-tar exit {$exitCode}: {$borgOutput}",
            ]);
        } catch (\Exception $e) {
            error_log('Download failed: ' . $borgOutput);
        }
    }

    /** Whether the spooled .tar.gz has no entries, i.e. nothing matched. */
    private function isEmptyTar($spool): bool
    {
        rewind($spool);
        $head = (string) @inflate_add(inflate_init(ZLIB_ENCODING_GZIP), (string) fread($spool, 4096));
        return trim(substr($head, 0, 512), "\0") === '';
    }

    /**
     * Best-effort size of the selection, for the pre-flight.
     * Moved verbatim from ClientController — nested selections are
     * collapsed to their roots so a parent and child aren't counted twice.
     */
    private function estimateDownloadBytes(int $agentId, int $archiveId, array $selectedFiles, int $archiveOriginalSize): ?int
    {
        if (empty($selectedFiles)) {
            return $archiveOriginalSize > 0 ? $archiveOriginalSize : null;
        }
        try {
            $ch = \BBS\Core\ClickHouse::getInstance();
            if (!$ch->isAvailable()) {
                return null;
            }
            $paths = array_values(array_filter(array_map(
                fn($p) => '/' . trim((string) $p, '/'),
                $selectedFiles
            ), fn($p) => $p !== '/'));
            $roots = array_filter($paths, function ($p) use ($paths) {
                foreach ($paths as $other) {
                    if ($other !== $p && str_starts_with($p, $other . '/')) return false;
                }
                return true;
            });

            $conds = [];
            $params = [$agentId, $archiveId];
            foreach ($roots as $p) {
                $conds[] = '(path = ? OR startsWith(path, ?))';
                $params[] = $p;
                $params[] = $p . '/';
            }
            if (!$conds) {
                return null;
            }
            $row = $ch->fetchOne(
                "SELECT sum(file_size) AS bytes FROM file_catalog
                 WHERE agent_id = ? AND archive_id = ? AND (" . implode(' OR ', $conds) . ")",
                $params
            );
            $bytes = (int) ($row['bytes'] ?? 0);
            return $bytes > 0 ? $bytes : null;
        } catch (\Exception $e) {
            return null;
        }
    }
}
