<?php

namespace BBS\Controllers;

use BBS\Core\Controller;
use BBS\Services\SshKeyManager;
use BBS\Services\Encryption;
use BBS\Services\PermissionService;
use BBS\Services\S3SyncService;

class ClientController extends Controller
{
    public function index(): void
    {
        $this->requireAuth();

        [$where, $params] = $this->getAgentWhereClause('a');

        $agents = $this->db->fetchAll("
            SELECT a.*,
                   u.username as owner_name,
                   cp.name as profile_name,
                   (SELECT COUNT(*) FROM repositories r WHERE r.agent_id = a.id) as repo_count,
                   (SELECT COUNT(*) FROM schedules s JOIN backup_plans bp ON bp.id = s.backup_plan_id WHERE bp.agent_id = a.id) as schedule_count,
                   (SELECT COALESCE(SUM(r2.size_bytes), 0) FROM repositories r2 WHERE r2.agent_id = a.id) as total_size,
                   (SELECT COUNT(*) FROM archives ar JOIN repositories r3 ON r3.id = ar.repository_id WHERE r3.agent_id = a.id) as restore_points,
                   (SELECT MAX(sj.completed_at) FROM backup_jobs sj
                     WHERE sj.agent_id = a.id AND sj.task_type = 'backup' AND sj.status = 'completed') as last_success_at,
                   -- Failed backups since that success. Counted from the epoch
                   -- when there has never been one, so a client that has never
                   -- backed up successfully shows every attempt rather than 0.
                   (SELECT COUNT(*) FROM backup_jobs fj
                     WHERE fj.agent_id = a.id AND fj.task_type = 'backup' AND fj.status = 'failed'
                       AND fj.completed_at > COALESCE(
                           (SELECT MAX(sj2.completed_at) FROM backup_jobs sj2
                             WHERE sj2.agent_id = a.id AND sj2.task_type = 'backup' AND sj2.status = 'completed'),
                           '1970-01-01 00:00:00')
                   ) as missed_since_success,
                   -- Where this client's repositories live (#474): local
                   -- storage locations and remote SSH hosts, by name.
                   (SELECT GROUP_CONCAT(DISTINCT COALESCE(sl.label, rsc.name, 'Local') SEPARATOR ', ')
                      FROM repositories r
                      LEFT JOIN storage_locations sl ON sl.id = r.storage_location_id
                      LEFT JOIN remote_ssh_configs rsc ON rsc.id = r.remote_ssh_config_id
                     WHERE r.agent_id = a.id) as storage_names
            FROM agents a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN client_profiles cp ON cp.id = a.client_profile_id
            WHERE {$where}
            ORDER BY a.name ASC, a.id DESC
        ", $params);

        // Aggregate stats for stat cards - reuse the same where clause
        $jobScope = $where === '1=1' ? '' : "AND {$where}";
        $jobParams = $params;

        $totalClients = count($agents);
        $onlineCount = 0;
        $offlineCount = 0;
        $errorCount = 0;
        $totalRepos = 0;
        $totalSchedules = 0;
        $totalSize = 0;
        $totalRestorePoints = 0;
        foreach ($agents as $a) {
            if ($a['status'] === 'online') $onlineCount++;
            elseif ($a['status'] === 'offline') $offlineCount++;
            elseif ($a['status'] === 'error') $errorCount++;
            $totalRepos += (int) $a['repo_count'];
            $totalSchedules += (int) $a['schedule_count'];
            $totalSize += (int) $a['total_size'];
            $totalRestorePoints += (int) $a['restore_points'];
        }

        // Active schedules (enabled only)
        $activeSchedules = $this->db->fetchOne("
            SELECT COUNT(*) as cnt
            FROM schedules s
            JOIN backup_plans bp ON bp.id = s.backup_plan_id
            JOIN agents a ON a.id = bp.agent_id
            WHERE s.enabled = 1 AND bp.enabled = 1 AND {$where}
        ", $params)['cnt'];

        $planCount = $this->db->fetchOne("
            SELECT COUNT(*) as cnt
            FROM backup_plans bp
            JOIN agents a ON a.id = bp.agent_id
            WHERE bp.enabled = 1 AND {$where}
        ", $params)['cnt'];

        // Out of date agents — compare against server's bundled agent version
        $latestVersion = (new \BBS\Services\UpdateService())->getBundledAgentVersion();
        if (!$latestVersion) {
            // Fallback to max version from agents
            $latestVersion = $this->db->fetchOne("
                SELECT MAX(agent_version) as v FROM agents a WHERE agent_version IS NOT NULL AND {$where}
            ", $params)['v'];
        }
        // Strictly-older only. A string comparison counted an agent that is
        // AHEAD of the bundled version as needing an update (#387), which is
        // routine when a container image ships a newer agent than the server.
        $outdatedCount = 0;
        if ($latestVersion) {
            $rows = $this->db->fetchAll("
                SELECT a.agent_version FROM agents a
                WHERE a.agent_version IS NOT NULL AND a.status != 'setup'
                  AND a.auto_update_enabled = 1 AND {$where}
            ", $params);
            $updSvc = new \BBS\Services\UpdateService();
            foreach ($rows as $r) {
                if ($updSvc->isAgentOutdated($r['agent_version'], $latestVersion)) {
                    $outdatedCount++;
                }
            }
        }

        // 7-day backup activity chart — group by user's local date, segmented by category
        $utcTz = new \DateTimeZone('UTC');
        $userTz = new \DateTimeZone($_SESSION['timezone'] ?? 'UTC');
        $recentJobs = $this->db->fetchAll("
            SELECT bj.completed_at, bj.status, bj.task_type
            FROM backup_jobs bj
            JOIN agents a ON a.id = bj.agent_id
            WHERE bj.completed_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
              AND bj.status IN ('completed', 'failed')
              {$jobScope}
        ", $jobParams);

        // Group task types into categories. Failed jobs are split between
        // "backup_failed" (actual data-loss risk) and "other_failed" (update
        // jobs for sleeping clients, plugin tests, etc.) so a laptop that
        // was offline at 5am doesn't paint the chart red like a backup
        // disaster happened (#141).
        $categoryMap = [
            'backup' => 'backups',
            'restore' => 'restores', 'restore_mysql' => 'restores', 'restore_pg' => 'restores', 'restore_mongo' => 'restores', 'restore_mssql' => 'restores',
            's3_sync' => 's3_sync',
        ];

        // Convert each timestamp to user's local date, then tally
        $byDay = [];
        foreach ($recentJobs as $job) {
            $dt = new \DateTime($job['completed_at'], $utcTz);
            $dt->setTimezone($userTz);
            $dayKey = $dt->format('Y-m-d');
            if (!isset($byDay[$dayKey])) {
                $byDay[$dayKey] = ['backups' => 0, 's3_sync' => 0, 'backup_failed' => 0, 'other_failed' => 0];
            }
            if ($job['status'] === 'failed') {
                if ($job['task_type'] === 'backup') {
                    $byDay[$dayKey]['backup_failed']++;
                } else {
                    $byDay[$dayKey]['other_failed']++;
                }
            } else {
                $cat = $categoryMap[$job['task_type']] ?? null;
                if ($cat && $cat !== 'restores') {
                    $byDay[$dayKey][$cat] = ($byDay[$dayKey][$cat] ?? 0) + 1;
                }
            }
        }

        // Build 7-day series anchored to "today" in user's timezone
        $chartActivity = [];
        $today = new \DateTime('today', $userTz);
        for ($i = 6; $i >= 0; $i--) {
            $dt = clone $today;
            $dt->modify("-{$i} days");
            $dayKey = $dt->format('Y-m-d');
            $chartActivity[] = [
                'label' => $dt->format('D'),
                'backups' => $byDay[$dayKey]['backups'] ?? 0,
                's3_sync' => $byDay[$dayKey]['s3_sync'] ?? 0,
                'backup_failed' => $byDay[$dayKey]['backup_failed'] ?? 0,
                'other_failed'  => $byDay[$dayKey]['other_failed'] ?? 0,
            ];
        }

        // Storage by client (top 5 + other)
        $storageByClient = [];
        $sorted = $agents;
        usort($sorted, fn($a, $b) => (int)$b['total_size'] - (int)$a['total_size']);
        $otherSize = 0;
        foreach ($sorted as $i => $a) {
            if ($i < 5 && (int)$a['total_size'] > 0) {
                $storageByClient[] = ['name' => $a['name'], 'size' => (int)$a['total_size']];
            } else {
                $otherSize += (int)$a['total_size'];
            }
        }
        if ($otherSize > 0) {
            $storageByClient[] = ['name' => 'Other', 'size' => $otherSize];
        }

        // Format total size for display (use ServerStats for consistency)
        $totalSizeFormatted = $totalSize > 0 ? \BBS\Services\ServerStats::formatBytes((int) $totalSize) : '--';

        $this->view('clients/index', [
            'pageTitle' => 'Clients',
            'agents' => $agents,
            'totalClients' => $totalClients,
            'onlineCount' => $onlineCount,
            'offlineCount' => $offlineCount,
            'errorCount' => $errorCount,
            'totalRepos' => $totalRepos,
            'totalSizeFormatted' => $totalSizeFormatted,
            'activeSchedules' => (int) $activeSchedules,
            'planCount' => (int) $planCount,
            'outdatedCount' => $outdatedCount,
            'latestVersion' => $latestVersion,
            'chartActivity' => $chartActivity,
            'storageByClient' => $storageByClient,
        ]);
    }

    private function requireCreateClients(): void
    {
        $this->requireAuth();
        if (!(new PermissionService())->canCreateClients((int) $_SESSION['user_id'])) {
            http_response_code(403);
            echo 'Access denied';
            exit;
        }
    }

    public function add(): void
    {
        $this->requireCreateClients();

        $users = $this->isAdmin() ? $this->db->fetchAll("SELECT id, username FROM users ORDER BY username") : [];

        $this->view('clients/add', [
            'pageTitle' => 'Clients',
            'users' => $users,
            'clientProfiles' => (new \BBS\Services\ClientProfileService())->all(),
        ]);
    }

    public function store(): void
    {
        $this->requireCreateClients();
        $this->verifyCsrf();

        $name = trim($_POST['name'] ?? '');
        if (empty($name)) {
            $this->flash('danger', 'Client name is required.');
            $this->redirect('/clients/add');
        }

        $apiKey = bin2hex(random_bytes(32));
        // A non-admin always owns the clients they add (#481)
        $userId = $this->isAdmin()
            ? (!empty($_POST['user_id']) ? (int) $_POST['user_id'] : null)
            : (int) $_SESSION['user_id'];

        // Falls back to the default profile rather than null, so failure
        // settings and plan defaults always resolve to something.
        $profileService = new \BBS\Services\ClientProfileService();
        $profileId = !empty($_POST['client_profile_id'])
            ? (int) $_POST['client_profile_id']
            : $profileService->defaultProfileId();
        if ($profileId && !$profileService->find($profileId)) {
            $profileId = $profileService->defaultProfileId();
        }

        $location = mb_substr(trim($_POST['location'] ?? ''), 0, 100);

        $id = $this->db->insert('agents', [
            'name' => $name,
            'location' => $location !== '' ? $location : null,
            'api_key_hash' => hash('sha256', $apiKey),
            'api_key_encrypted' => \BBS\Services\Encryption::encrypt($apiKey),
            'status' => 'setup',
            'user_id' => $userId,
            'client_profile_id' => $profileId,
        ]);

        // Determine SSH home path: use storage_path unless a separate storage location
        // is configured for repos. SSH home dirs MUST be on a local filesystem (chown
        // is required for sshd), so if storage_path points to a NAS/NFS mount that also
        // has a matching storage location, fall back to /var/bbs/home.
        $storageSetting = $this->db->fetchOne("SELECT `value` FROM settings WHERE `key` = 'storage_path'");
        $storagePath = $storageSetting['value'] ?? null;
        if (!$storagePath) {
            $this->db->delete('agents', 'id = ?', [$id]);
            $this->flash('danger', 'Cannot create client — no storage path configured. Go to Settings to set one.');
            $this->redirect('/clients/add');
        }

        // If storage_path matches a storage location, it's intended for repo storage
        // (possibly a NAS/NFS mount). Use /var/bbs/home for SSH home dirs instead.
        $sshHomePath = $storagePath;
        $matchingLocation = $this->db->fetchOne(
            "SELECT id FROM storage_locations WHERE path = ?",
            [rtrim($storagePath, '/')]
        );
        if ($matchingLocation && is_dir('/var/bbs/home')) {
            $sshHomePath = '/var/bbs/home';
        }

        // Create storage directory
        $clientDir = rtrim($sshHomePath, '/') . '/' . $id;
        if (!is_dir($clientDir) && !@mkdir($clientDir, 0755, true)) {
            $this->db->delete('agents', 'id = ?', [$id]);
            $this->flash('danger', "Cannot create client — failed to create storage directory: {$clientDir}. Check permissions on {$sshHomePath}.");
            $this->redirect('/clients/add');
        }

        // Provision SSH access: create Unix user, SSH keys, authorized_keys
        $sshResult = SshKeyManager::provisionClient($id, $name, $sshHomePath);
        if (!$sshResult) {
            // Clean up: remove storage dir and agent record
            @rmdir($clientDir);
            $this->db->delete('agents', 'id = ?', [$id]);
            $detail = SshKeyManager::getLastHelperError();
            $this->flash('danger', 'Cannot create client — SSH provisioning failed'
                . ($detail ? ': ' . htmlspecialchars($detail) : '')
                . '. Ensure bbs-ssh-helper is installed at /usr/local/bin/bbs-ssh-helper with sudo access. See the Installation Guide: https://github.com/marcpope/borgbackupserver/wiki/Installation');
            $this->redirect('/clients/add');
        }

        $this->db->insert('server_log', [
            'agent_id' => $id,
            'level' => 'info',
            'message' => "Client created. SSH provisioned: user {$sshResult['unix_user']}, home {$sshResult['home_dir']}",
        ]);

        // The owner gets access and all permissions on their client by
        // default; an admin can back individual permissions off in the
        // user's profile (#337)
        if ($userId) {
            (new PermissionService())->grantOwnerDefaults($userId, $id);
        }

        $this->flash('success', 'Client created. To install, copy the Install Agent code and run it in a terminal on the client machine.');
        $this->redirect("/clients/{$id}?tab=install");
    }

    public function detail(int $id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Refresh archive_count from the archives table (cheap and always accurate).
        // Do NOT touch size_bytes here — it's maintained by RepositorySizeService
        // after backup/prune/compact/delete events. Summing archives.deduplicated_size
        // is always less than real on-disk size because it excludes borg repo
        // metadata and uncompacted chunks.
        $this->db->query("
            UPDATE repositories r SET
                r.archive_count = (SELECT COUNT(*) FROM archives a WHERE a.repository_id = r.id)
            WHERE r.agent_id = ?
        ", [$id]);

        $repositories = $this->db->fetchAll("
            SELECT r.*
            FROM repositories r
            WHERE r.agent_id = ?
            ORDER BY r.id DESC
        ", [$id]);

        $plans = $this->db->fetchAll("
            SELECT bp.*, r.name as repo_name, r.storage_type as repo_storage_type, s.frequency, s.times, s.day_of_week, s.day_of_month, s.timezone as schedule_timezone, s.enabled as schedule_enabled, s.id as schedule_id, s.next_run
            FROM backup_plans bp
            LEFT JOIN repositories r ON r.id = bp.repository_id
            LEFT JOIN schedules s ON s.backup_plan_id = bp.id
            WHERE bp.agent_id = ?
            ORDER BY bp.id DESC
        ", [$id]);

        $recentJobs = $this->db->fetchAll("
            SELECT bj.*, SUBSTRING(bj.error_log, 1, 255) as error_log, r.name as repo_name
            FROM backup_jobs bj
            LEFT JOIN repositories r ON r.id = bj.repository_id
            WHERE bj.agent_id = ?
            ORDER BY bj.queued_at DESC
            LIMIT 20
        ", [$id]);

        $serverHost = $this->db->fetchOne("SELECT `value` FROM settings WHERE `key` = 'server_host'");

        // Templates for schedules tab
        $templates = $this->db->fetchAll("SELECT * FROM backup_templates ORDER BY name");

        // Archives for restore tab
        $archives = $this->db->fetchAll("
            SELECT ar.*, r.name as repo_name, bp.name as plan_name
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            LEFT JOIN backup_jobs bj ON bj.id = ar.backup_job_id
            LEFT JOIN backup_plans bp ON bp.id = bj.backup_plan_id
            WHERE r.agent_id = ?
            ORDER BY r.name ASC, ar.created_at DESC
        ", [$id]);

        // Check if ClickHouse is available (needed for file catalog browsing)
        $clickhouseAvailable = false;
        try {
            $ch = \BBS\Core\ClickHouse::getInstance();
            $clickhouseAvailable = $ch->isAvailable();
        } catch (\Exception $e) {}

        // Summary stats for header
        $totalSize = array_sum(array_column($repositories, 'size_bytes'));
        $totalArchives = array_sum(array_column($repositories, 'archive_count'));
        $lastJob = $this->db->fetchOne("
            SELECT status, had_warnings, completed_at FROM backup_jobs
            WHERE agent_id = ? AND status IN ('completed','failed')
            ORDER BY completed_at DESC LIMIT 1
        ", [$id]);

        // Users list for owner assignment
        $users = $this->isAdmin() ? $this->db->fetchAll("SELECT id, username FROM users ORDER BY username") : [];

        // id → username map for notes attribution ("last updated by …", #334)
        $usersById = array_column($this->db->fetchAll("SELECT id, username FROM users"), 'username', 'id');

        // Status tab data
        $nextBackup = $this->db->fetchOne("
            SELECT s.next_run, bp.name as plan_name, bp.id as plan_id, s.id as schedule_id
            FROM schedules s
            JOIN backup_plans bp ON bp.id = s.backup_plan_id
            WHERE bp.agent_id = ? AND s.enabled = 1 AND s.next_run IS NOT NULL
            ORDER BY s.next_run ASC LIMIT 1
        ", [$id]);

        $jobStats = $this->db->fetchOne("
            SELECT
                COUNT(*) as total,
                SUM(status = 'completed') as completed,
                SUM(status = 'failed') as failed,
                AVG(CASE WHEN status = 'completed' THEN duration_seconds END) as avg_duration
            FROM (
                SELECT status, duration_seconds FROM backup_jobs
                WHERE agent_id = ? AND task_type = 'backup' AND status IN ('completed','failed')
                ORDER BY completed_at DESC LIMIT 30
            ) recent
        ", [$id]);

        $recentErrors = $this->db->fetchOne(
            "SELECT COUNT(*) as cnt FROM backup_jobs WHERE agent_id = ? AND status = 'failed' AND completed_at > DATE_SUB(NOW(), INTERVAL 7 DAY)",
            [$id]
        );

        $durationChart = $this->db->fetchAll("
            SELECT DATE_FORMAT(completed_at, '%b %d %H:%i') as label,
                   duration_seconds, status, had_warnings, task_type
            FROM backup_jobs
            WHERE agent_id = ? AND task_type = 'backup' AND status IN ('completed','failed') AND completed_at IS NOT NULL
            ORDER BY completed_at DESC LIMIT 30
        ", [$id]);

        // Plugins for schedules and plugins tabs
        $pluginManager = new \BBS\Services\PluginManager();
        $agentPlugins = $pluginManager->getAgentPlugins($id);
        $allPlugins = $pluginManager->getAllPlugins();
        $pluginConfigs = $pluginManager->getPluginConfigs($id);

        // Per-plan plugin slugs for the Status tab schedule summary: plugins
        // attached to the plan AND enabled for the agent, plus an S3 marker
        // for plans whose repository has offsite sync enabled.
        $planPlugins = [];
        foreach ($this->db->fetchAll(
            "SELECT bpp.backup_plan_id AS pid, pl.slug
             FROM backup_plan_plugins bpp
             JOIN plugins pl ON pl.id = bpp.plugin_id
             JOIN backup_plans bp ON bp.id = bpp.backup_plan_id
             JOIN agent_plugins ap ON ap.plugin_id = pl.id AND ap.agent_id = bp.agent_id AND ap.enabled = 1
             WHERE bp.agent_id = ? AND bpp.enabled = 1", [$id]
        ) as $r) {
            $planPlugins[(int) $r['pid']][] = $r['slug'];
        }
        foreach ($this->db->fetchAll(
            "SELECT DISTINCT bp.id AS pid
             FROM backup_plans bp
             JOIN repository_s3_configs rsc ON rsc.repository_id = bp.repository_id AND rsc.enabled = 1
             WHERE bp.agent_id = ?", [$id]
        ) as $r) {
            $planPlugins[(int) $r['pid']][] = 's3_sync';
        }
        foreach ($planPlugins as $pid => $slugs) {
            $planPlugins[$pid] = array_values(array_unique($slugs));
        }

        // Check if global S3 settings have a bucket configured
        $globalS3Bucket = $this->db->fetchOne("SELECT `value` FROM settings WHERE `key` = 's3_bucket'");
        $globalS3Configured = !empty($globalS3Bucket['value']);

        // Repos with S3 sync enabled (via repository_s3_configs) — a repo can
        // replicate to several destinations, so aggregate per repo
        $s3SyncRepos = $this->db->fetchAll("
            SELECT rsc.repository_id,
                   COUNT(*) AS destinations,
                   MAX(rsc.last_sync_at) AS last_s3_sync,
                   MAX(rsc.enabled) AS enabled
            FROM repository_s3_configs rsc
            JOIN repositories r ON r.id = rsc.repository_id
            WHERE r.agent_id = ?
            GROUP BY rsc.repository_id
        ", [$id]);
        $s3SyncByRepo = [];
        foreach ($s3SyncRepos as $sr) {
            $s3SyncByRepo[$sr['repository_id']] = [
                'last_sync' => $sr['last_s3_sync'],
                'destinations' => (int) $sr['destinations'],
                'enabled' => $sr['enabled'],
            ];
        }

        // Detect orphaned S3 repos (exist in S3 but not locally). Checks every
        // S3 destination config for this agent; an orphan remembers which
        // destination it was found in so restore pulls from the right one.
        $s3Orphans = []; // name => plugin_config_id
        $agentS3Configs = $this->db->fetchAll("
            SELECT pc.id as plugin_config_id, pc.config
            FROM plugin_configs pc
            JOIN plugins p ON p.id = pc.plugin_id
            WHERE p.slug = 's3_sync' AND pc.agent_id = ?
        ", [$id]);

        if (!empty($agentS3Configs)) {
            $s3Service = new S3SyncService();
            // Local repo names, sanitized the same way as S3
            $localRepoNames = array_map(
                fn($r) => preg_replace('/[^a-zA-Z0-9_-]/', '_', $r['name']),
                $repositories
            );

            foreach ($agentS3Configs as $s3PluginConfig) {
                $config = json_decode($s3PluginConfig['config'] ?? '{}', true) ?: [];
                $creds = $s3Service->resolveDestination($config);
                if ($creds['error']) {
                    continue;
                }
                $remoteResult = $s3Service->listRemoteRepos($agent['name'], $creds);
                if (!$remoteResult['success'] || empty($remoteResult['repos'])) {
                    continue;
                }
                foreach ($remoteResult['repos'] as $remoteName) {
                    if (!in_array($remoteName, $localRepoNames) && !isset($s3Orphans[$remoteName])) {
                        $s3Orphans[$remoteName] = $s3PluginConfig['plugin_config_id'];
                    }
                }
            }
        }

        $this->view('clients/detail', [
            'profileDefaults' => (new \BBS\Services\ClientProfileService())->planDefaults((int) $id),
            // Zone a plan created on this page is stored in; shown on the form (#559)
            'planTimezone' => (new \BBS\Services\ClientProfileService())->planTimezoneFor((int) $id, $_SESSION['timezone'] ?? null),
            'clientProfiles' => (new \BBS\Services\ClientProfileService())->all(),
            'pageTitle' => 'Clients',
            'agent' => $agent,
            'totalSize' => $totalSize,
            'totalArchives' => $totalArchives,
            'lastJob' => $lastJob,
            'users' => $users,
            'usersById' => $usersById,
            'repositories' => $repositories,
            'plans' => $plans,
            'recentJobs' => $recentJobs,
            'serverHost' => $serverHost['value'] ?? 'YOUR_SERVER_HOST',
            'archives' => $archives,
            'templates' => $templates,
            'nextBackup' => $nextBackup,
            'jobStats' => $jobStats,
            'recentErrors' => (int) ($recentErrors['cnt'] ?? 0),
            'durationChart' => array_reverse($durationChart),
            'agentPlugins' => $agentPlugins,
            'allPlugins' => $allPlugins,
            'pluginManager' => $pluginManager,
            'pluginConfigs' => $pluginConfigs,
            'planPlugins' => $planPlugins,
            's3SyncByRepo' => $s3SyncByRepo,
            's3Orphans' => $s3Orphans,
            'globalS3Configured' => $globalS3Configured,
            'remoteSshConfigs' => (new \BBS\Services\RemoteSshService())->getAll(),
            'storageLocations' => $this->db->fetchAll("SELECT * FROM storage_locations ORDER BY is_default DESC, label"),
            'clickhouseAvailable' => $clickhouseAvailable,
        ]);
    }

    public function detailJson(int $id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            return;
        }

        $seenAgo = $agent['last_heartbeat']
            ? \BBS\Core\TimeHelper::ago($agent['last_heartbeat'])
            : 'Never';

        // Refresh archive_count from archives; size_bytes is maintained by
        // RepositorySizeService after backup/prune/compact/delete — don't overwrite
        // it with SUM(deduplicated_size) which excludes repo metadata/uncompacted chunks.
        $this->db->query("
            UPDATE repositories r SET
                r.archive_count = (SELECT COUNT(*) FROM archives a WHERE a.repository_id = r.id)
            WHERE r.agent_id = ?
        ", [$id]);

        $repositories = $this->db->fetchAll("SELECT name, size_bytes, archive_count FROM repositories WHERE agent_id = ? ORDER BY id DESC", [$id]);
        $totalSize = array_sum(array_column($repositories, 'size_bytes'));
        $totalArchives = array_sum(array_column($repositories, 'archive_count'));

        $plans = $this->db->fetchAll("
            SELECT bp.id, bp.name, s.enabled as schedule_enabled, s.id as schedule_id
            FROM backup_plans bp LEFT JOIN schedules s ON s.backup_plan_id = bp.id
            WHERE bp.agent_id = ?
        ", [$id]);

        $lastJob = $this->db->fetchOne("
            SELECT status, had_warnings, completed_at FROM backup_jobs
            WHERE agent_id = ? AND status IN ('completed','failed')
            ORDER BY completed_at DESC LIMIT 1
        ", [$id]);

        $nextBackup = $this->db->fetchOne("
            SELECT s.next_run, bp.name as plan_name
            FROM schedules s JOIN backup_plans bp ON bp.id = s.backup_plan_id
            WHERE bp.agent_id = ? AND s.enabled = 1 AND s.next_run IS NOT NULL
            ORDER BY s.next_run ASC LIMIT 1
        ", [$id]);

        $jobStats = $this->db->fetchOne("
            SELECT COUNT(*) as total, SUM(status = 'completed') as completed, SUM(status = 'failed') as failed,
                   AVG(CASE WHEN status = 'completed' THEN duration_seconds END) as avg_duration
            FROM (SELECT status, duration_seconds FROM backup_jobs
                  WHERE agent_id = ? AND task_type = 'backup' AND status IN ('completed','failed')
                  ORDER BY completed_at DESC LIMIT 30) recent
        ", [$id]);

        $recentErrors = $this->db->fetchOne(
            "SELECT COUNT(*) as cnt FROM backup_jobs WHERE agent_id = ? AND status = 'failed' AND completed_at > DATE_SUB(NOW(), INTERVAL 7 DAY)",
            [$id]
        );

        // Format size
        $sizeDisplay = $totalSize > 0 ? \BBS\Services\ServerStats::formatBytes((int) $totalSize) : '0';

        // Format next backup
        $nextRunLabel = '--';
        $nextRunSub = 'No schedule';
        $pausedCount = 0;
        $totalSchedules = 0;
        foreach ($plans as $p) {
            if ($p['schedule_id'] ?? null) {
                $totalSchedules++;
                if (!($p['schedule_enabled'] ?? false)) $pausedCount++;
            }
        }
        if ($nextBackup && $nextBackup['next_run']) {
            $nextDiff = strtotime($nextBackup['next_run']) - time();
            if ($nextDiff < 0) $nextRunLabel = 'Overdue';
            elseif ($nextDiff < 3600) $nextRunLabel = floor($nextDiff / 60) . 'm';
            elseif ($nextDiff < 86400) $nextRunLabel = floor($nextDiff / 3600) . 'h ' . floor(($nextDiff % 3600) / 60) . 'm';
            else $nextRunLabel = floor($nextDiff / 86400) . 'd ' . floor(($nextDiff % 86400) / 3600) . 'h';
            $nextRunSub = $nextBackup['plan_name'];
        } elseif ($pausedCount > 0) {
            $nextRunLabel = 'No Jobs';
            $nextRunSub = $pausedCount . ' Paused Schedule' . ($pausedCount > 1 ? 's' : '');
        }

        // Format avg duration
        $avgDurLabel = \BBS\Core\TimeHelper::duration((int) ($jobStats['avg_duration'] ?? 0));

        // Format last backup
        $lastBackupLabel = $lastJob ? \BBS\Core\TimeHelper::format($lastJob['completed_at'], 'M j g:ia') : '--';
        $lastBackupStatus = $lastJob ? $lastJob['status'] : null;
        if ($lastBackupStatus === 'completed' && !empty($lastJob['had_warnings'])) {
            $lastBackupStatus = 'warning';
        }

        $successRate = ($jobStats['total'] ?? 0) > 0
            ? round(($jobStats['completed'] / $jobStats['total']) * 100) : 0;

        header('Content-Type: application/json');
        echo json_encode([
            'status' => $agent['status'],
            'last_heartbeat' => $agent['last_heartbeat'],
            'seen_ago' => $seenAgo,
            'agent_version' => $agent['agent_version'],
            // Decided here rather than by comparing strings in the browser, so
            // an agent ahead of the server's bundle isn't offered a downgrade
            // dressed up as an upgrade (#387).
            'agent_needs_update' => !empty($agent['auto_update_enabled'])
                && (new \BBS\Services\UpdateService())->isAgentOutdated($agent['agent_version'] ?? null),
            'repos_count' => count($repositories),
            'total_archives' => $totalArchives,
            'size_display' => $sizeDisplay,
            'plans_count' => count($plans),
            'last_backup_label' => $lastBackupLabel,
            'last_backup_status' => $lastBackupStatus,
            'next_run_label' => $nextRunLabel,
            'next_run_sub' => $nextRunSub,
            'avg_duration' => $avgDurLabel,
            'success_rate' => $successRate,
            'completed_jobs' => (int) ($jobStats['completed'] ?? 0),
            'total_jobs' => (int) ($jobStats['total'] ?? 0),
            'recent_errors' => (int) ($recentErrors['cnt'] ?? 0),
            'repositories' => array_map(fn($r) => [
                'name' => $r['name'],
                'size_bytes' => (int) $r['size_bytes'],
                'archive_count' => (int) $r['archive_count'],
            ], $repositories),
        ]);
    }

    public function repos(int $id): void
    {
        $this->detail($id);
    }

    public function schedules(int $id): void
    {
        $this->detail($id);
    }

    public function restore(int $id): void
    {
        $this->detail($id);
    }

    /**
     * GET /clients/{id}/catalog/{archive_id}
     * Returns paginated file catalog as JSON for AJAX.
     */
    public function catalog(int $id, int $archive_id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        $ch = \BBS\Core\ClickHouse::getInstance();
        $search = trim($_GET['search'] ?? '');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 100;
        $offset = ($page - 1) * $perPage;

        $where = 'agent_id = ? AND archive_id = ?';
        $params = [$id, $archive_id];

        if ($search !== '') {
            $where .= ' AND (file_name LIKE ? OR path LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $total = $ch->fetchOne(
            "SELECT count() as cnt FROM file_catalog WHERE {$where}",
            $params
        );

        // fetchAllOrdered: dodge the CH 26.5 ORDER BY..LIMIT lazy-materialization bug (#301)
        $files = $ch->fetchAllOrdered(
            "SELECT path as file_path, file_name, file_size, status,
                    toString(mtime) as mtime
             FROM file_catalog
             WHERE {$where}
             ORDER BY path
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        $this->json([
            'files' => $files,
            'total' => (int) ($total['cnt'] ?? 0),
            'page' => $page,
            'pages' => max(1, ceil(($total['cnt'] ?? 0) / $perPage)),
        ]);
    }

    /**
     * GET /clients/{id}/catalog/{archive_id}/tree
     * Returns directory tree children for a given path prefix.
     */
    public function catalogTree(int $id, int $archive_id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        $ch = \BBS\Core\ClickHouse::getInstance();
        $prefix = $_GET['path'] ?? '/';
        // Ensure prefix ends with /
        if ($prefix !== '/' && !str_ends_with($prefix, '/')) {
            $prefix .= '/';
        }

        // parent_dir for this level: strip trailing slash (root stays as '/')
        $parentDir = $prefix === '/' ? '/' : rtrim($prefix, '/');

        // Get subdirectories from catalog_dirs (exact match, instant via ORDER BY)
        $dirs = $ch->fetchAll("
            SELECT name, dir_path, file_count, total_size
            FROM catalog_dirs
            WHERE agent_id = ? AND archive_id = ? AND parent_dir = ?
            ORDER BY name
        ", [$id, $archive_id, $parentDir]);

        $directories = [];
        foreach ($dirs as $d) {
            $directories[] = [
                'name' => $d['name'],
                'path' => $d['dir_path'] . '/',
                'file_count' => (int) $d['file_count'],
                'total_size' => (int) $d['total_size'],
            ];
        }

        // Get files directly at this level (exact parent_dir match)
        $files = $ch->fetchAll("
            SELECT path as file_path, file_name, file_size, status,
                   toString(mtime) as mtime
            FROM file_catalog
            WHERE agent_id = ? AND archive_id = ? AND parent_dir = ? AND status != 'D'
            ORDER BY file_name
        ", [$id, $archive_id, $parentDir]);

        $this->json([
            'dirs' => $directories,
            'files' => $files,
            'path' => $prefix,
        ]);
    }

    /**
     * GET /clients/{id}/catalog/search-all
     * Search for a file across ALL archives for this agent, showing version history.
     */
    public function catalogSearchAll(int $id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        $search = trim($_GET['q'] ?? '');
        if ($search === '') {
            $this->json(['files' => [], 'total' => 0, 'page' => 1, 'pages' => 1]);
            return;
        }

        $ch = \BBS\Core\ClickHouse::getInstance();
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 20;

        // Find distinct file paths matching the search
        $countRow = $ch->fetchOne(
            "SELECT uniqExact(path) as cnt
             FROM file_catalog
             WHERE agent_id = ? AND (file_name LIKE ? OR path LIKE ?)",
            [$id, "%{$search}%", "%{$search}%"]
        );
        $total = (int) ($countRow['cnt'] ?? 0);
        $pages = max(1, ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        // Get the matching paths (paginated by unique path)
        $pathRows = $ch->fetchAll(
            "SELECT DISTINCT path, file_name
             FROM file_catalog
             WHERE agent_id = ? AND (file_name LIKE ? OR path LIKE ?)
             ORDER BY path
             LIMIT {$perPage} OFFSET {$offset}",
            [$id, "%{$search}%", "%{$search}%"]
        );

        if (empty($pathRows)) {
            $this->json(['files' => [], 'total' => $total, 'page' => $page, 'pages' => $pages]);
            return;
        }

        // Get all versions for these paths from ClickHouse
        $paths = array_column($pathRows, 'path');
        $placeholders = implode(', ', array_fill(0, count($paths), '?'));

        $versions = $ch->fetchAll(
            "SELECT path, archive_id, file_size, status,
                    toString(mtime) as mtime
             FROM file_catalog
             WHERE agent_id = ? AND path IN ({$placeholders})
             ORDER BY path, archive_id DESC",
            array_merge([(int) $id], $paths)
        );

        // Get archive metadata from MySQL
        $archiveIds = array_unique(array_column($versions, 'archive_id'));
        $archiveMap = [];
        if (!empty($archiveIds)) {
            $placeholders = implode(',', array_fill(0, count($archiveIds), '?'));
            $archiveRows = $this->db->fetchAll("
                SELECT ar.id, ar.archive_name, ar.created_at as archive_date,
                       r.name as repo_name
                FROM archives ar
                JOIN repositories r ON r.id = ar.repository_id
                WHERE ar.id IN ({$placeholders})
            ", $archiveIds);
            foreach ($archiveRows as $ar) {
                $archiveMap[$ar['id']] = $ar;
            }
        }

        // Merge archive metadata into versions
        $versionMap = [];
        foreach ($versions as $v) {
            $ar = $archiveMap[$v['archive_id']] ?? null;
            $versionMap[$v['path']][] = [
                'path' => $v['path'],
                'archive_id' => (int) $v['archive_id'],
                'file_size' => $v['file_size'],
                'status' => $v['status'],
                'mtime' => $v['mtime'],
                'archive_name' => $ar['archive_name'] ?? null,
                'archive_date' => $ar['archive_date'] ?? null,
                'repo_name' => $ar['repo_name'] ?? null,
            ];
        }

        // Build response
        $files = [];
        foreach ($pathRows as $pr) {
            $files[] = [
                'path' => $pr['path'],
                'file_name' => $pr['file_name'],
                'versions' => $versionMap[$pr['path']] ?? [],
            ];
        }

        $this->json([
            'files' => $files,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    /**
     * POST /clients/{id}/restore
     * Creates a restore job for selected files from an archive.
     */
    public function restoreSubmit(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $selectedFiles = $_POST['files'] ?? [];
        $destination = trim($_POST['destination'] ?? '');

        if (!$archive_id) {
            $this->flash('danger', 'Select an archive to restore.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        // Get archive and repo info
        $archive = $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive) {
            $this->flash('danger', 'Archive not found.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (($locked = \BBS\Services\RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            $this->flash('danger', $locked);
            $this->redirect("/clients/{$id}?tab=restore");
        }

        // Resolve the expected file count up front so the queue's existing
        // files-based progress bar works for restores — the agent counts
        // each extracted file from `borg extract --list` but can't know the
        // total itself. Full archive: the stored count. Selected paths:
        // count matching catalog rows. Left NULL when the catalog can't
        // answer (progress falls back to byte totals).
        $filesTotal = null;
        if (empty($selectedFiles)) {
            $filesTotal = (int) ($archive['file_count'] ?? 0) ?: null;
        } else {
            try {
                $ch = \BBS\Core\ClickHouse::getInstance();
                if ($ch->isAvailable()) {
                    // Catalog paths always carry a leading slash (the indexer
                    // prepends one); selections from the UI may or may not —
                    // normalize so the prefix match works either way. Then
                    // drop selections nested inside another selection so
                    // overlapping prefixes aren't counted twice.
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
                    $params = [$id, $archive_id];
                    foreach ($roots as $p) {
                        $conds[] = '(path = ? OR startsWith(path, ?))';
                        $params[] = $p;
                        $params[] = $p . '/';
                    }
                    if ($conds) {
                        $row = $ch->fetchOne(
                            "SELECT count() AS cnt FROM file_catalog
                             WHERE agent_id = ? AND archive_id = ? AND (" . implode(' OR ', $conds) . ")",
                            $params
                        );
                        $filesTotal = (int) ($row['cnt'] ?? 0) ?: null;
                    }
                }
            } catch (\Exception $e) {
                // Catalog unavailable — byte-based progress still applies
            }
        }

        // Create restore job
        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'backup_plan_id' => null,
            'repository_id' => $archive['repository_id'],
            'task_type' => 'restore',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
            'restore_archive_id' => $archive_id,
            'restore_paths' => json_encode($selectedFiles),
            'restore_destination' => $destination ?: null,
            'files_total' => $filesTotal,
        ]);

        $this->db->insert('server_log', [
            'agent_id' => $id,
            'backup_job_id' => $jobId,
            'level' => 'info',
            'message' => empty($selectedFiles)
                ? "Restore queued: full archive {$archive['archive_name']}"
                : "Restore queued: " . count($selectedFiles) . " paths from archive {$archive['archive_name']}",
        ]);

        $this->flash('success', 'Restore job queued. It will run when a slot is available.');
        $this->redirect("/queue/{$jobId}");
    }

    /**
     * GET /clients/{id}/archive/{archive_id}/databases
     * Returns the list of databases backed up in this archive (JSON).
     */
    public function archiveDatabases(int $id, int $archive_id): void
    {
        $this->requireAuth();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        $archive = $this->db->fetchOne("
            SELECT ar.databases_backed_up, ar.created_at
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive) {
            $this->json(['error' => 'Archive not found'], 404);
        }

        // Normalising the stored shape and resolving dump timestamps is shared
        // with the API — see ArchiveDatabaseService.
        $groups = (new \BBS\Services\ArchiveDatabaseService())
            ->groups($id, $archive_id, $archive['databases_backed_up']);

        // The service returns raw timestamps; this page shows them in the
        // viewer's timezone.
        foreach ($groups as &$g) {
            foreach (($g['mtimes'] ?? []) as $dbName => $mtime) {
                $g['mtimes'][$dbName] = $mtime ? \BBS\Core\TimeHelper::format($mtime, 'M j, Y g:i A') : null;
            }
        }
        unset($g);

        // Flat union for backward compatibility with older restore.js.
        $allDb = [];
        $unionMtimes = [];
        foreach ($groups as $g) {
            foreach (($g['databases'] ?? []) as $db) $allDb[$db] = true;
            $unionMtimes += $g['mtimes'];
        }

        $this->json([
            'groups' => $groups,
            'databases' => array_keys($allDb),
            'per_database' => $groups[0]['per_database'] ?? true,
            'compress' => $groups[0]['compress'] ?? true,
            'backed_up_at' => $archive['created_at'] ? \BBS\Core\TimeHelper::format($archive['created_at'], 'M j, Y g:i A') : null,
            'mtimes' => $unionMtimes,
        ]);
    }

    /**
     * POST /clients/{id}/restore-mysql
     * Creates a MySQL database restore job.
     */
    public function restoreMysqlSubmit(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $databases = $_POST['databases'] ?? [];
        $pluginConfigId = (int) ($_POST['plugin_config_id'] ?? 0);

        if (!$archive_id || empty($databases)) {
            $this->flash('danger', 'Select an archive and at least one database to restore.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        // Validate plugin config exists and belongs to this agent
        if ($pluginConfigId) {
            $pluginManager = new \BBS\Services\PluginManager();
            $configCheck = $pluginManager->getPluginConfig($pluginConfigId);
            if (!$configCheck || $configCheck['agent_id'] != $id || $configCheck['slug'] !== 'mysql_dump') {
                $this->flash('danger', 'Invalid MySQL connection selected.');
                $this->redirect("/clients/{$id}?tab=restore");
            }
        }

        // Validate archive exists and has database info
        $archive = $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive || empty($archive['databases_backed_up'])) {
            $this->flash('danger', 'Archive not found or has no database backup info.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (($locked = \BBS\Services\RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            $this->flash('danger', $locked);
            $this->redirect("/clients/{$id}?tab=restore");
        }

        // Check mysql_dump plugin is enabled
        $pluginManager = new \BBS\Services\PluginManager();
        $enabledPlugins = $pluginManager->getEnabledAgentPlugins($id);
        $mysqlEnabled = false;
        foreach ($enabledPlugins as $p) {
            if ($p['slug'] === 'mysql_dump') {
                $mysqlEnabled = true;
                break;
            }
        }
        if (!$mysqlEnabled) {
            $this->flash('danger', 'MySQL plugin is not enabled for this client.');
            $this->redirect("/clients/{$id}?tab=restore");
        }


        // Build restore_databases JSON: [{database: name, mode: replace|rename, target_name: ...}, ...]
        try {
            $restoreDatabases = \BBS\Services\ArchiveDatabaseService::restoreSelection(
                $archive['databases_backed_up'],
                (array) $databases
            );
        } catch (\InvalidArgumentException $e) {
            $this->flash('danger', $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (empty($restoreDatabases)) {
            $this->flash('danger', 'No valid databases selected.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'backup_plan_id' => null,
            'repository_id' => $archive['repository_id'],
            'task_type' => 'restore_mysql',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
            'restore_archive_id' => $archive_id,
            'restore_databases' => json_encode($restoreDatabases),
            'plugin_config_id' => $pluginConfigId ?: null,
        ]);

        $dbNames = array_column($restoreDatabases, 'database');
        $this->db->insert('server_log', [
            'agent_id' => $id,
            'backup_job_id' => $jobId,
            'level' => 'info',
            'message' => "MySQL restore queued: " . implode(', ', $dbNames) . " from archive {$archive['archive_name']}",
        ]);

        $this->flash('success', 'MySQL restore job queued. It will run when a slot is available.');
        $this->redirect("/queue/{$jobId}");
    }

    /**
     * Submit a PostgreSQL database restore job.
     * POST /clients/{id}/restore-pg
     */
    public function restorePgSubmit(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $databases = $_POST['databases'] ?? [];
        $pluginConfigId = (int) ($_POST['plugin_config_id'] ?? 0);

        if (!$archive_id || empty($databases)) {
            $this->flash('danger', 'Select an archive and at least one database to restore.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if ($pluginConfigId) {
            $pluginManager = new \BBS\Services\PluginManager();
            $configCheck = $pluginManager->getPluginConfig($pluginConfigId);
            if (!$configCheck || $configCheck['agent_id'] != $id || $configCheck['slug'] !== 'pg_dump') {
                $this->flash('danger', 'Invalid PostgreSQL connection selected.');
                $this->redirect("/clients/{$id}?tab=restore");
            }
        }

        $archive = $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive || empty($archive['databases_backed_up'])) {
            $this->flash('danger', 'Archive not found or has no database backup info.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (($locked = \BBS\Services\RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            $this->flash('danger', $locked);
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $pluginManager = new \BBS\Services\PluginManager();
        $enabledPlugins = $pluginManager->getEnabledAgentPlugins($id);
        $pgEnabled = false;
        foreach ($enabledPlugins as $p) {
            if ($p['slug'] === 'pg_dump') {
                $pgEnabled = true;
                break;
            }
        }
        if (!$pgEnabled) {
            $this->flash('danger', 'PostgreSQL plugin is not enabled for this client.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        try {
            $restoreDatabases = \BBS\Services\ArchiveDatabaseService::restoreSelection(
                $archive['databases_backed_up'],
                (array) $databases
            );
        } catch (\InvalidArgumentException $e) {
            $this->flash('danger', $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (empty($restoreDatabases)) {
            $this->flash('danger', 'No valid databases selected.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'backup_plan_id' => null,
            'repository_id' => $archive['repository_id'],
            'task_type' => 'restore_pg',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
            'restore_archive_id' => $archive_id,
            'restore_databases' => json_encode($restoreDatabases),
            'plugin_config_id' => $pluginConfigId ?: null,
        ]);

        $dbNames = array_column($restoreDatabases, 'database');
        $this->db->insert('server_log', [
            'agent_id' => $id,
            'backup_job_id' => $jobId,
            'level' => 'info',
            'message' => "PostgreSQL restore queued: " . implode(', ', $dbNames) . " from archive {$archive['archive_name']}",
        ]);

        $this->flash('success', 'PostgreSQL restore job queued. It will run when a slot is available.');
        $this->redirect("/queue/{$jobId}");
    }

    /**
     * Submit a MongoDB database restore job.
     * POST /clients/{id}/restore-mongo
     */
    public function restoreMongoSubmit(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $databases = $_POST['databases'] ?? [];
        $pluginConfigId = (int) ($_POST['plugin_config_id'] ?? 0);

        if (!$archive_id || empty($databases)) {
            $this->flash('danger', 'Select an archive and at least one database to restore.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $pluginManager = new \BBS\Services\PluginManager($this->db);
        if ($pluginConfigId) {
            $configCheck = $pluginManager->getPluginConfig($pluginConfigId);
            if (!$configCheck || $configCheck['agent_id'] != $id || $configCheck['slug'] !== 'mongo_dump') {
                $this->flash('danger', 'Invalid MongoDB connection selected.');
                $this->redirect("/clients/{$id}?tab=restore");
            }
        }

        $archive = $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive || empty($archive['databases_backed_up'])) {
            $this->flash('danger', 'Archive not found or has no database backup info.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (($locked = \BBS\Services\RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            $this->flash('danger', $locked);
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $enabledPlugins = $pluginManager->getEnabledAgentPlugins($id);
        $mongoEnabled = false;
        foreach ($enabledPlugins as $p) {
            if ($p['slug'] === 'mongo_dump') {
                $mongoEnabled = true;
                break;
            }
        }
        if (!$mongoEnabled) {
            $this->flash('danger', 'MongoDB plugin is not enabled for this client.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        try {
            $restoreDatabases = \BBS\Services\ArchiveDatabaseService::restoreSelection(
                $archive['databases_backed_up'],
                (array) $databases
            );
        } catch (\InvalidArgumentException $e) {
            $this->flash('danger', $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (empty($restoreDatabases)) {
            $this->flash('danger', 'No valid databases selected.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'backup_plan_id' => null,
            'repository_id' => $archive['repository_id'],
            'task_type' => 'restore_mongo',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
            'restore_archive_id' => $archive_id,
            'restore_databases' => json_encode($restoreDatabases),
            'plugin_config_id' => $pluginConfigId ?: null,
        ]);

        $dbNames = array_column($restoreDatabases, 'database');
        $this->db->insert('server_log', [
            'agent_id' => $id,
            'backup_job_id' => $jobId,
            'level' => 'info',
            'message' => "MongoDB restore queued: " . implode(', ', $dbNames) . " from archive {$archive['archive_name']}",
        ]);

        $this->flash('success', 'MongoDB restore job queued. It will run when a slot is available.');
        $this->redirect("/queue/{$jobId}");
    }

    /**
     * Submit a SQL Server database restore job.
     * POST /clients/{id}/restore-mssql
     */
    public function restoreMssqlSubmit(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $databases = $_POST['databases'] ?? [];
        $pluginConfigId = (int) ($_POST['plugin_config_id'] ?? 0);

        if (!$archive_id || empty($databases)) {
            $this->flash('danger', 'Select an archive and at least one database to restore.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $pluginManager = new \BBS\Services\PluginManager($this->db);
        if ($pluginConfigId) {
            $configCheck = $pluginManager->getPluginConfig($pluginConfigId);
            if (!$configCheck || $configCheck['agent_id'] != $id || $configCheck['slug'] !== 'mssql_dump') {
                $this->flash('danger', 'Invalid SQL Server connection selected.');
                $this->redirect("/clients/{$id}?tab=restore");
            }
        }

        $archive = $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archive_id, $id]);

        if (!$archive || empty($archive['databases_backed_up'])) {
            $this->flash('danger', 'Archive not found or has no database backup info.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (($locked = \BBS\Services\RepositoryLockService::refusalFor((int) $archive['repository_id'])) !== null) {
            $this->flash('danger', $locked);
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $enabledPlugins = $pluginManager->getEnabledAgentPlugins($id);
        $mssqlEnabled = false;
        foreach ($enabledPlugins as $p) {
            if ($p['slug'] === 'mssql_dump') {
                $mssqlEnabled = true;
                break;
            }
        }
        if (!$mssqlEnabled) {
            $this->flash('danger', 'SQL Server plugin is not enabled for this client.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        try {
            $restoreDatabases = \BBS\Services\ArchiveDatabaseService::restoreSelection(
                $archive['databases_backed_up'],
                (array) $databases
            );
        } catch (\InvalidArgumentException $e) {
            $this->flash('danger', $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }

        if (empty($restoreDatabases)) {
            $this->flash('danger', 'No valid databases selected.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'backup_plan_id' => null,
            'repository_id' => $archive['repository_id'],
            'task_type' => 'restore_mssql',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
            'restore_archive_id' => $archive_id,
            'restore_databases' => json_encode($restoreDatabases),
            'plugin_config_id' => $pluginConfigId ?: null,
        ]);

        $dbNames = array_column($restoreDatabases, 'database');
        $this->db->insert('server_log', [
            'agent_id' => $id,
            'backup_job_id' => $jobId,
            'level' => 'info',
            'message' => "SQL Server restore queued: " . implode(', ', $dbNames) . " from archive {$archive['archive_name']}",
        ]);

        $this->flash('success', 'SQL Server restore job queued. It will run when a slot is available.');
        $this->redirect("/queue/{$jobId}");
    }

    /**
     * POST /clients/{id}/download
     * Streams selected paths from a borg archive as tar.gz.
     */
    public function download(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Require restore permission (download is a form of restore)
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archive_id = (int) ($_POST['archive_id'] ?? 0);
        $selectedFiles = $_POST['files'] ?? [];

        if (!$archive_id) {
            $this->flash('danger', 'Select an archive to download.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $archive = $this->loadArchiveForDownload($archive_id, $id);
        if (!$archive) {
            $this->flash('danger', 'Archive not found.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        // A download can take many minutes. Holding the session that long
        // left every other page in this browser waiting until it finished
        // (#601), so the lock goes now and comes back only to save an error.
        session_write_close();
        $this->sendDownloadToken();

        // The export and streaming live in ArchiveDownloadService so the
        // API shares one implementation rather than a second copy of the most
        // intricate path in the app.
        try {
            (new \BBS\Services\ArchiveDownloadService())->stream($agent, $archive, is_array($selectedFiles) ? $selectedFiles : []);
        } catch (\Exception $e) {
            session_start();
            $this->flash('danger', 'Download failed: ' . $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }
    }

    /**
     * Echo the form's token back as a cookie. It arrives with the first bytes
     * of the download, which tells the page to stop showing "Preparing".
     */
    private function sendDownloadToken(): void
    {
        $token = $_POST['download_token'] ?? '';
        if (is_string($token) && preg_match('/^[a-z0-9]{1,32}$/', $token)) {
            setcookie('bbs_download', $token, ['expires' => time() + 60, 'path' => '/', 'samesite' => 'Lax']);
        }
    }

    /** Download only database dumps recorded for this archive and connector. */
    public function downloadDatabases(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }
        $this->requirePermission(PermissionService::RESTORE, $id);

        $archiveId = (int) ($_POST['archive_id'] ?? 0);
        $configId = (int) ($_POST['plugin_config_id'] ?? 0);
        $names = $_POST['databases'] ?? [];
        if (!$archiveId || !$configId || !is_array($names) || !$names) {
            $this->flash('danger', 'Select an archive, connector, and at least one database to download.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        $archive = $this->loadArchiveForDownload($archiveId, $id);
        $config = (new \BBS\Services\PluginManager())->getPluginConfig($configId);
        if (!$archive || empty($archive['databases_backed_up']) || !$config
            || (int) $config['agent_id'] !== $id
            || !in_array($config['slug'], ['mysql_dump', 'pg_dump', 'mongo_dump'], true)) {
            $this->flash('danger', 'Archive or database connector not found.');
            $this->redirect("/clients/{$id}?tab=restore");
        }

        session_write_close(); // as in download() (#601)
        $this->sendDownloadToken();
        try {
            $groups = (new \BBS\Services\ArchiveDatabaseService())->groups($id, $archiveId, $archive['databases_backed_up']);
            $paths = \BBS\Services\ArchiveDatabaseService::downloadPaths($groups, $configId, $config['slug'], $names);
            (new \BBS\Services\ArchiveDownloadService())->stream($agent, $archive, $paths);
        } catch (\Exception $e) {
            session_start();
            $this->flash('danger', 'Download failed: ' . $e->getMessage());
            $this->redirect("/clients/{$id}?tab=restore");
        }
    }

    /**
     * The archive row a download needs, joined with its repository and any
     * remote-SSH configuration. Shared by the web and API download paths.
     */
    public function loadArchiveForDownload(int $archiveId, int $agentId): ?array
    {
        return $this->db->fetchOne("
            SELECT ar.*, r.path as repo_path, r.passphrase_encrypted, r.encryption,
                   r.agent_id as repo_agent_id, r.name as repo_name,
                   r.storage_type, r.storage_location_id, r.remote_ssh_config_id,
                   rsc.remote_host, rsc.remote_port, rsc.remote_user,
                   rsc.ssh_private_key_encrypted as remote_ssh_key_encrypted,
                   rsc.borg_remote_path
            FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            LEFT JOIN remote_ssh_configs rsc ON rsc.id = r.remote_ssh_config_id
            WHERE ar.id = ? AND r.agent_id = ?
        ", [$archiveId, $agentId]);
    }

    public function update(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        $data = [];
        if (isset($_POST['name']) && trim($_POST['name']) !== '') {
            $data['name'] = trim($_POST['name']);
        }
        if (array_key_exists('location', $_POST)) {
            $loc = mb_substr(trim($_POST['location']), 0, 100);
            $data['location'] = $loc !== '' ? $loc : null;
        }
        if ($this->isAdmin() && array_key_exists('offline_alerts', $_POST)) {
            $data['offline_alerts'] = !empty($_POST['offline_alerts']) ? 1 : 0;
        }
        if ($this->isAdmin() && array_key_exists('user_id', $_POST)) {
            $data['user_id'] = $_POST['user_id'] !== '' ? (int) $_POST['user_id'] : null;
        }
        if ($this->isAdmin() && array_key_exists('client_profile_id', $_POST)) {
            $profileService = new \BBS\Services\ClientProfileService();
            $pid = $_POST['client_profile_id'] !== '' ? (int) $_POST['client_profile_id'] : null;
            // Unknown id falls back to the default rather than nulling the
            // column, so failure settings always resolve to something.
            $data['client_profile_id'] = ($pid && $profileService->find($pid)) ? $pid : $profileService->defaultProfileId();
        }
        if ($this->isAdmin() && array_key_exists('server_host_override', $_POST)) {
            $host = trim($_POST['server_host_override']);
            if ($host !== '' && !\BBS\Core\Config::isValidHost($host, false)) {
                $this->flash('danger', 'Server host override must be a hostname or IP address, without a port or path.');
                $this->redirect("/clients/{$id}");
            }
            $data['server_host_override'] = $host !== '' ? $host : null;
        }
        if ($this->isAdmin() && array_key_exists('ssh_port_override', $_POST)) {
            $port = trim($_POST['ssh_port_override']);
            $data['ssh_port_override'] = ($port !== '' && (int) $port > 0 && (int) $port <= 65535) ? (int) $port : null;
        }
        if ($this->isAdmin() && array_key_exists('wol_enabled', $_POST)) {
            $data['wol_enabled'] = !empty($_POST['wol_enabled']) ? 1 : 0;

            $mac = \BBS\Services\WakeOnLanService::normalizeMac(trim($_POST['wol_mac'] ?? ''));
            $data['wol_mac'] = $mac;
            if ($data['wol_enabled'] && $mac === null && trim($_POST['wol_mac'] ?? '') !== '') {
                $this->flash('danger', 'Invalid MAC address — use the form aa:bb:cc:dd:ee:ff.');
                $this->redirect("/clients/{$id}");
                return;
            }

            $broadcast = trim($_POST['wol_broadcast'] ?? '');
            $data['wol_broadcast'] = ($broadcast !== '' && filter_var($broadcast, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) ? $broadcast : null;

            $timeout = (int) ($_POST['wol_timeout_minutes'] ?? 5);
            $data['wol_timeout_minutes'] = min(60, max(1, $timeout));
        }

        if (!empty($data)) {
            $this->db->update('agents', $data, 'id = ?', [$id]);

            // Repo paths bake the server host in at creation time — when the
            // override changes (set, changed, or cleared), rewrite this
            // client's local repo paths to the new effective host (#367)
            if (array_key_exists('server_host_override', $data)
                && $data['server_host_override'] !== ($agent['server_host_override'] ?? null)) {
                $effectiveHost = $data['server_host_override'];
                if ($effectiveHost === null) {
                    $serverHost = $this->db->fetchOne("SELECT `value` FROM settings WHERE `key` = 'server_host'");
                    $effectiveHost = $serverHost['value'] ?? '';
                }
                $updated = SshKeyManager::rewriteAgentRepoHosts($this->db, $id, $effectiveHost);
                if ($updated > 0) {
                    $this->db->insert('server_log', [
                        'agent_id' => $id,
                        'level' => 'info',
                        'message' => "Server host override changed — updated {$updated} repository path(s)",
                    ]);
                }
            }

            // A newly assigned owner gets access and all permissions by
            // default, revocable in the user's profile (#337)
            if (!empty($data['user_id']) && $data['user_id'] !== (int) ($agent['user_id'] ?? 0)) {
                (new PermissionService())->grantOwnerDefaults($data['user_id'], $id);
            }

            $this->flash('success', 'Client updated.');
        }

        $this->redirect("/clients/{$id}");
    }

    public function delete(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->flash('danger', 'Client not found.');
            $this->redirect('/clients');
        }

        // Admins, or the client's owner — owners manage the full lifecycle
        // of their own clients (#337)
        if (!$this->isAdmin() && (int) ($agent['user_id'] ?? 0) !== (int) ($_SESSION['user_id'] ?? 0)) {
            $this->flash('danger', 'Only an admin or the client\'s owner can delete it.');
            $this->redirect("/clients/{$id}");
        }

        // Deleting a client cascades its repositories — locked archives
        // (legal hold, #314) must not be removable that way either
        $lockedCount = $this->db->fetchOne("
            SELECT COUNT(*) as cnt FROM archives ar
            JOIN repositories r ON r.id = ar.repository_id
            WHERE r.agent_id = ? AND ar.locked = 1", [$id]);
        if ((int) ($lockedCount['cnt'] ?? 0) > 0) {
            $this->flash('danger', 'Cannot delete this client — it has locked archives. Unlock them first.');
            $this->redirect("/clients/{$id}?tab=repos");
        }
        if (\BBS\Services\RepositoryLockService::clientHasLocked($id)) {
            $this->flash('danger', 'Cannot delete this client — it has a locked repository. Unlock it first.');
            $this->redirect("/clients/{$id}?tab=repos");
        }

        // Deprovision SSH user
        if (!empty($agent['ssh_unix_user'])) {
            SshKeyManager::deprovisionClient($agent['ssh_unix_user']);
        }

        // Remove storage directory (runs as root via SSH helper)
        $clientDir = $agent['ssh_home_dir'] ?? null;
        if ($clientDir && is_dir($clientDir)) {
            SshKeyManager::deleteStorage($clientDir);
        }

        // Drop catalog data from ClickHouse (instant partition drop)
        try {
            $ch = \BBS\Core\ClickHouse::getInstance();
            $ch->exec("ALTER TABLE file_catalog DROP PARTITION " . (int) $id);
            $ch->exec("ALTER TABLE catalog_dirs DROP PARTITION " . (int) $id);
        } catch (\Exception $e) { /* ignore */ }

        // Clear S3 sync links first: repository_s3_configs RESTRICTs
        // plugin_config deletion, and the agent cascade reaches
        // plugin_configs before the repository cascade clears these rows,
        // so deleting the agent directly 500s with an FK violation (#378)
        $this->db->query(
            "DELETE rsc FROM repository_s3_configs rsc
             JOIN repositories r ON r.id = rsc.repository_id
             WHERE r.agent_id = ?", [$id]
        );
        $this->db->query(
            "DELETE rsc FROM repository_s3_configs rsc
             JOIN plugin_configs pc ON pc.id = rsc.plugin_config_id
             WHERE pc.agent_id = ?", [$id]
        );

        $this->db->delete('agents', 'id = ?', [$id]);
        $this->flash('success', "Client \"{$agent['name']}\" deleted.");
        $this->redirect('/clients');
    }

    /**
     * Admins, or the client's owner: who may change how a client runs
     * (delete it, rotate its key, update its agent or borg). Users who can
     * merely see a client can't (GHSA-f9mm-7r3c-wmw2).
     */
    private function isOwnerOrAdmin(array $agent): bool
    {
        return $this->isAdmin() || (int) ($agent['user_id'] ?? 0) === (int) ($_SESSION['user_id'] ?? 0);
    }

    private function getAgent(int $id): ?array
    {
        $agent = $this->db->fetchOne("
            SELECT a.*, u.username as owner_name
            FROM agents a
            LEFT JOIN users u ON u.id = a.user_id
            WHERE a.id = ?
        ", [$id]);

        if (!$agent) {
            return null;
        }

        // Use the new permission service to check access
        if (!$this->canAccessAgent($id)) {
            return null;
        }

        // Populate plaintext token for display (install command) from stored
        // encrypted blob. Falls back silently if decrypt fails.
        if (empty($agent['api_key']) && !empty($agent['api_key_encrypted'])) {
            try {
                $agent['api_key'] = \BBS\Services\Encryption::decrypt($agent['api_key_encrypted']);
            } catch (\Throwable $e) { /* leave blank */ }
        }

        return $agent;
    }

    /**
     * POST /clients/{id}/rotate-key
     *
     * Returns the new key so the page can show it and rebuild the install
     * command without a reload. It is shown in full because the admin has to
     * copy it onto the client — unlike an API token, this one is recoverable
     * from the client page afterwards, since the install command needs it.
     */
    public function rotateApiKey(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        // Rotating revokes the running agent and returns the new key, which
        // authenticates as that agent. Same rule as delete and the Install
        // tab: admins, or the client's owner (GHSA-f9mm-7r3c-wmw2).
        if (!$this->isOwnerOrAdmin($agent)) {
            $this->json(['error' => "Only an admin or the client's owner can rotate its key."], 403);
        }

        $svc = new \BBS\Services\AgentKeyService();
        $key = $svc->rotate($id, $_SESSION['username'] ?? null);
        [$location, $instructions] = $svc->reconfigureHint($agent);

        $this->json([
            'status' => 'ok',
            'api_key' => $key,
            'reconfigure_location' => $location,
            'reconfigure_instructions' => $instructions,
        ]);
    }

    /**
     * POST /clients/{id}/reprovision-ssh
     *
     * New SSH key pair, Unix user and authorized_keys on this server, for a
     * client whose borg connections fail with "Permission denied (publickey)"
     * (#537). The private key is not returned: the agent fetches it over the
     * API when it restarts. Same rule as rotate-key: admins, or the owner.
     */
    public function reprovisionSsh(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            $this->json(['error' => 'Client not found'], 404);
        }

        if (!$this->isOwnerOrAdmin($agent)) {
            $this->json(['error' => "Only an admin or the client's owner can repair its SSH access."], 403);
        }

        $blocked = SshKeyManager::reprovisionBlockedReason($id);
        if ($blocked !== null) {
            $this->json(['error' => $blocked], 409);
        }

        $result = SshKeyManager::reprovisionClient($agent, $_SESSION['username'] ?? null);
        if (!$result) {
            $this->json(['error' => 'SSH access repair failed: ' . (SshKeyManager::getLastHelperError() ?? 'unknown error')], 500);
        }

        $this->json([
            'status' => 'ok',
            'ssh_unix_user' => $result['unix_user'],
            'ssh_home_dir' => $result['home_dir'],
            'restart_instructions' => SshKeyManager::restartAgentHint($agent),
        ]);
    }

    public function updateBorg(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            http_response_code(404);
            echo 'Not found';
            return;
        }

        if (!$this->isOwnerOrAdmin($agent)) {
            $this->flash('danger', "Only an admin or the client's owner can update borg on it.");
            $this->redirect("/clients/{$id}");
        }

        // Create an update_borg job
        $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'task_type' => 'update_borg',
            'status' => 'queued',
        ]);

        $this->db->insert('server_log', [
            'agent_id' => $id,
            'level' => 'info',
            'message' => 'Borg update requested by ' . ($_SESSION['username'] ?? 'unknown'),
        ]);

        $this->flash('success', 'Borg update job queued for ' . $agent['name']);
        $this->redirect("/clients/{$id}");
    }

    public function updateAgent(int $id): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $agent = $this->getAgent($id);
        if (!$agent) {
            http_response_code(404);
            echo 'Not found';
            return;
        }

        if (!$this->isOwnerOrAdmin($agent)) {
            $this->flash('danger', "Only an admin or the client's owner can update its agent.");
            $this->redirect("/clients/{$id}");
        }

        $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'task_type' => 'update_agent',
            'status' => 'queued',
        ]);

        $this->db->insert('server_log', [
            'agent_id' => $id,
            'level' => 'info',
            'message' => 'Agent update requested by ' . ($_SESSION['username'] ?? 'unknown'),
        ]);

        $this->flash('success', 'Agent update job queued for ' . $agent['name']);
        $this->redirect("/clients/{$id}");
    }

    /**
     * POST /clients/{id}/browse — queue a list_dir task on the agent so
     * the user can interactively pick backup directories from the plan-
     * create modal. Body: { path, depth, show_hidden, show_all }.
     * Returns either the task_id (poll /browse/{task_id} for the result)
     * or the cached tree if the same params hit the per-agent cache.
     */
    public function browse(int $id): void
    {
        $this->requireAuth();
        // Lists directories on the client machine; it is the folder picker
        // for backup plans, so it needs the plan permission, not just access.
        if (!$this->hasPermission(PermissionService::MANAGE_PLANS, $id)) {
            $this->json(['error' => 'Access denied'], 403);
        }
        $this->verifyCsrf();

        $agent = $this->db->fetchOne("SELECT id, name, status FROM agents WHERE id = ?", [$id]);
        if (!$agent) {
            $this->json(['error' => 'Agent not found'], 404);
        }
        if (($agent['status'] ?? 'offline') !== 'online') {
            $this->json(['error' => 'Agent is offline; cannot browse filesystem'], 409);
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $path = trim((string) ($input['path'] ?? '/'));
        if ($path === '') $path = '/';
        $depth = max(0, min(5, (int) ($input['depth'] ?? 2)));
        $showHidden = !empty($input['show_hidden']);
        $showAll    = !empty($input['show_all']);

        $cache = \BBS\Services\Cache::getInstance();
        $cacheKey = sprintf(
            'browse_tree:%d:%s',
            $id,
            md5("{$path}|{$depth}|" . ($showHidden ? '1' : '0') . '|' . ($showAll ? '1' : '0'))
        );
        // Absolute TTL, not sliding. This caches what another machine's
        // filesystem looked like, and re-setting it on every read meant it
        // never expired while anyone was looking — so someone who had just
        // added a mount and kept reopening the picker to find it was, each
        // time, extending the life of the listing that didn't have it (#429).
        // Fifteen minutes from the moment it was fetched, and no longer.
        $cached = !empty($input['refresh']) ? null : $cache->get($cacheKey);
        if (is_array($cached)) {
            $this->json(['status' => 'completed', 'tree' => $cached, 'cached' => true]);
            return;
        }

        $jobId = $this->db->insert('backup_jobs', [
            'agent_id' => $id,
            'task_type' => 'list_dir',
            'status' => 'queued',
            'status_message' => json_encode([
                'path' => $path,
                'depth' => $depth,
                'show_hidden' => $showHidden,
                'show_all' => $showAll,
                'cache_key' => $cacheKey,
            ]),
        ]);

        $this->json(['status' => 'pending', 'task_id' => $jobId]);
    }

    /**
     * GET /clients/{id}/browse/{task_id} — poll for a browse() result.
     * Returns pending until the agent reports back; then completed with
     * the tree, which is also stashed in the params-keyed cache for
     * 15 minutes so the next identical request short-circuits.
     */
    public function browsePoll(int $id, int $taskId): void
    {
        $this->requireAuth();
        // Lists directories on the client machine; it is the folder picker
        // for backup plans, so it needs the plan permission, not just access.
        if (!$this->hasPermission(PermissionService::MANAGE_PLANS, $id)) {
            $this->json(['error' => 'Access denied'], 403);
        }

        $job = $this->db->fetchOne(
            "SELECT id, status, status_message, error_log, task_result FROM backup_jobs WHERE id = ? AND agent_id = ? AND task_type = 'list_dir'",
            [$taskId, $id]
        );
        if (!$job) {
            $this->json(['error' => 'Task not found'], 404);
        }

        if ($job['status'] === 'failed') {
            $this->json(['status' => 'failed', 'error' => $job['error_log'] ?? 'list_dir failed']);
            return;
        }
        if ($job['status'] !== 'completed') {
            $this->json(['status' => 'pending']);
            return;
        }

        // Primary source: the task_result column on the job row (always
        // available regardless of cache state). Fall back to the cache
        // for older rows that completed before the DB persistence was
        // added.
        $cache = \BBS\Services\Cache::getInstance();
        $tree = null;
        if (!empty($job['task_result'])) {
            $decoded = json_decode($job['task_result'], true);
            if (is_array($decoded)) $tree = $decoded;
        }
        if ($tree === null) {
            $tree = $cache->get("browse_result:{$taskId}");
        }
        if (!is_array($tree)) {
            $this->json(['status' => 'failed', 'error' => 'Result not available (may have expired)']);
            return;
        }

        // Populate the per-params cache so repeat browses with the same
        // params short-circuit. No-op if memcached isn't available.
        $params = json_decode($job['status_message'] ?? '{}', true) ?: [];
        if (!empty($params['cache_key'])) {
            $cache->set($params['cache_key'], $tree, 900);
        }
        $this->json(['status' => 'completed', 'tree' => $tree]);
    }
}
