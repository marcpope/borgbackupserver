<?php
$sizeLabel = $totalSize > 0 ? \BBS\Services\ServerStats::formatBytes((int) $totalSize) : '0';
$repoLocked = !empty($repo['locked_at']);
$isRemoteRepo = ($repo['storage_type'] ?? 'local') === 'remote_ssh';
?>

<!-- Breadcrumb -->
<nav aria-label="breadcrumb" class="mb-3">
    <ol class="breadcrumb mb-0">
        <li class="breadcrumb-item"><a href="/clients" class="text-decoration-none">Clients</a></li>
        <li class="breadcrumb-item"><a href="/clients/<?= $agentId ?>" class="text-decoration-none"><?= htmlspecialchars($repo['agent_name']) ?></a></li>
        <li class="breadcrumb-item"><a href="/clients/<?= $agentId ?>?tab=repos" class="text-decoration-none">Repos</a></li>
        <li class="breadcrumb-item active"><?= htmlspecialchars($repo['name']) ?></li>
    </ol>
</nav>

<!-- Header -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start">
            <div>
                <h4 class="mb-0">
                    <i class="bi bi-archive text-primary me-2"></i><span id="repoNameDisplay"><?= htmlspecialchars($repo['name']) ?></span>
                    <?php if (($repo['storage_type'] ?? 'local') === 'remote_ssh'): ?>
                    <span class="badge text-bg-info ms-2" style="font-size: 0.6em; vertical-align: middle;"><i class="bi bi-hdd-network me-1"></i>Remote SSH</span>
                    <?php else: ?>
                    <span class="badge text-bg-secondary ms-2" style="font-size: 0.6em; vertical-align: middle;"><i class="bi bi-hdd me-1"></i>Local</span>
                    <?php if (!empty($repo['read_only'])): ?>
                    <span class="badge text-bg-warning ms-1" style="font-size: 0.6em; vertical-align: middle;"><i class="bi bi-lock me-1"></i>Read-only copy</span>
                    <?php endif; ?>
                    <?php if (!$repoLocked): ?>
                    <button type="button" class="btn btn-sm btn-link text-muted p-0 ms-2" id="renameToggle" title="Rename repository"><i class="bi bi-pencil"></i></button>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($repoLocked): ?>
                    <span class="badge text-bg-danger ms-1" style="font-size: 0.6em; vertical-align: middle;"><i class="bi bi-lock-fill me-1"></i>Locked</span>
                    <?php endif; ?>
                </h4>
                <?php if (!empty($repo['read_only'])): ?>
                <div class="text-muted small mt-1">Restored from an offsite sync. You can browse, restore and download from it; backups, pruning and offsite sync are off.</div>
                <?php endif; ?>
                <?php if (($repo['storage_type'] ?? 'local') !== 'remote_ssh'): ?>
                <form method="POST" action="/repositories/<?= $repo['id'] ?>/rename" class="mt-2 d-none" id="renameForm">
                    <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                    <div class="d-flex align-items-center gap-2">
                        <input type="text" name="name" class="form-control form-control-sm" style="max-width: 300px;" value="<?= htmlspecialchars($repo['name']) ?>" required>
                        <button type="submit" class="btn btn-sm btn-primary"<?= $activeJob ? ' disabled title="Wait for active jobs to finish"' : '' ?>>Rename</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="renameCancel">Cancel</button>
                    </div>
                    <?php if ($activeJob): ?>
                    <div class="form-text text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Cannot rename while jobs are running.</div>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($activeJob): ?>
            <span class="badge text-bg-info"><i class="bi bi-hourglass-split me-1"></i>Active: <?= htmlspecialchars(\BBS\Core\JobType::label($activeJob['task_type'])) ?></span>
            <?php endif; ?>
        </div>

        <!-- Stats Row -->
        <div class="row g-3 mt-3">
            <div class="col-6 col-md-3">
                <div class="d-flex align-items-center p-2 rounded bg-body-secondary">
                    <div class="stat-icon-sm bg-primary bg-opacity-10 text-primary rounded-2 p-2 me-2">
                        <i class="bi bi-hdd"></i>
                    </div>
                    <div>
                        <div class="fw-bold"><?= $sizeLabel ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Size</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <a href="#archives-section" class="text-decoration-none">
                <div class="d-flex align-items-center p-2 rounded bg-body-secondary" style="cursor:pointer;">
                    <div class="stat-icon-sm bg-info bg-opacity-10 text-info rounded-2 p-2 me-2">
                        <i class="bi bi-stack"></i>
                    </div>
                    <div>
                        <div class="fw-bold"><?= $archiveCount ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Archives</div>
                    </div>
                </div>
                </a>
            </div>
            <div class="col-6 col-md-3">
                <div class="d-flex align-items-center p-2 rounded bg-body-secondary">
                    <div class="stat-icon-sm bg-success bg-opacity-10 text-success rounded-2 p-2 me-2">
                        <i class="bi bi-calendar-check"></i>
                    </div>
                    <div>
                        <div class="fw-bold"><?= $oldestArchive ? \BBS\Core\TimeHelper::format($oldestArchive, 'M j, Y') : '--' ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Oldest</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="d-flex align-items-center p-2 rounded bg-body-secondary">
                    <div class="stat-icon-sm bg-warning bg-opacity-10 text-warning rounded-2 p-2 me-2">
                        <i class="bi bi-clock-history"></i>
                    </div>
                    <div>
                        <div class="fw-bold"><?= $newestArchive ? \BBS\Core\TimeHelper::ago($newestArchive) : '--' ?></div>
                        <div class="text-muted" style="font-size: 0.7rem;">Latest</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($repoLocked): ?>
<div class="alert alert-danger mb-4">
    <h5 class="alert-heading"><i class="bi bi-lock-fill me-1"></i>This repository is locked</h5>
    <p class="mb-2"><?= htmlspecialchars($repo['lock_reason'] ?? '') ?> <span class="text-muted">(<?= \BBS\Core\TimeHelper::format($repo['locked_at'], 'M j, Y g:i A') ?>)</span></p>
    <p class="mb-2">Its jobs were cancelled and its schedules are paused. Backups, restores, pruning and offsite sync stay off until an admin unlocks it.
        <?php if ($isRemoteRepo): ?>The repository is on a remote SSH host, so the lock only stops BBS. It does not stop someone who has the SSH key for that host.<?php endif; ?></p>
    <?php if ($canUndoDeletes): ?>
    <p class="mb-2">The deleted data is still on disk. <strong>Undo</strong> takes the repository back to how it was before the client's deletes. Backups made after that point are lost; the files taken out are kept in a <code>.bbs-undo-*</code> folder inside the repository.</p>
    <?php elseif (!empty($repo['undone_at'])): ?>
    <p class="mb-2">The client's deletes were undone. Make sure the client is clean, then unlock the repository. A check runs after that.</p>
    <?php endif; ?>
    <?php if ($this->isAdmin()): ?>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <?php if ($canUndoDeletes): ?>
        <form method="POST" action="/repositories/<?= $repo['id'] ?>/undo-deletes" data-confirm="Take this repository back to before the client's deletes?&#10;&#10;Backups made after that point are lost. The repository stays locked." data-confirm-danger="Undo Deletes">
            <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
            <button type="submit" class="btn btn-sm btn-danger"><i class="bi bi-arrow-counterclockwise me-1"></i>Undo deletes</button>
        </form>
        <?php endif; ?>
        <form method="POST" action="/repositories/<?= $repo['id'] ?>/unlock" data-confirm="Unlock this repository?&#10;&#10;<?= $canUndoDeletes ? "The client's deletes have not been undone. After unlocking, the next prune or compact makes them permanent." : 'Backups and scheduled jobs start again.' ?>"<?= $canUndoDeletes ? ' data-confirm-danger="Unlock"' : '' ?>>
            <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-unlock me-1"></i>Unlock</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Repository Info & Recent Jobs (Left) -->
    <div class="col-lg-6">
        <?php if (!$repoLocked && empty($repo['read_only']) && ($repo['storage_type'] ?? 'local') !== 'remote_ssh' && (!empty($s3SyncConfigs) || !empty($s3PluginConfigs))): ?>
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-semibold">
                <i class="bi bi-cloud <?= !empty($s3SyncConfigs) ? 'text-info' : 'text-muted' ?> me-1"></i> Offsite Copies
            </div>
            <div class="card-body">
                <?php if (!empty($s3SyncConfigs)): ?>
                <!-- Destination list — a repo can replicate to several S3 destinations -->
                <?php foreach ($s3SyncConfigs as $dest): ?>
                <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded mb-2">
                    <?php $destIcon = ['sftp' => 'bi-hdd-network', 'local' => 'bi-device-hdd'][$dest['type'] ?? 's3'] ?? 'bi-cloud-check'; ?>
                    <div class="text-info" style="font-size: 1.5rem;">
                        <i class="bi <?= $destIcon ?>"></i>
                    </div>
                    <div class="flex-grow-1">
                        <h6 class="mb-1"><?= htmlspecialchars($dest['config_name']) ?></h6>
                        <p class="text-muted small mb-0">
                            <?= htmlspecialchars($dest['label'] ?? '') ?><br>
                            Last sync: <strong><?= $dest['last_s3_sync'] ? \BBS\Core\TimeHelper::ago($dest['last_s3_sync']) : 'Never' ?></strong>
                        </p>
                    </div>
                    <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/s3-sync/run" class="d-inline" title="<?= $activeJob ? 'Runs after the job that is on this repository now' : 'Copy the repository to this destination now' ?>">
                        <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                        <input type="hidden" name="plugin_config_id" value="<?= $dest['plugin_config_id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-info me-1">
                            <i class="bi bi-arrow-repeat me-1"></i>Sync now
                        </button>
                    </form>
                    <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/s3-config/delete" class="d-inline" data-confirm="Stop syncing to &quot;<?= htmlspecialchars($dest['config_name'], ENT_QUOTES) ?>&quot;?&#10;&#10;The repository will no longer sync to this destination after backups. The copy already there stays.">
                        <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                        <input type="hidden" name="plugin_config_id" value="<?= $dest['plugin_config_id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-cloud-slash me-1"></i>Remove
                        </button>
                    </form>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>

                <?php if (empty($s3PluginConfigs) && !empty($s3SyncConfigs)): ?>
                <div class="form-text mt-2">
                    <i class="bi bi-info-circle me-1"></i>
                    To copy to another place, create another <em>Offsite Sync</em>
                    configuration on the <a href="/clients/<?= $agentId ?>?tab=plugins">client's Plugins tab</a>
                    (an S3 bucket, an SSH host, or a second disk), then attach it here.
                </div>
                <?php endif; ?>

                <?php if (!empty($s3PluginConfigs)): ?>
                <!-- Add a(nother) destination -->
                <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/s3-config" class="<?= !empty($s3SyncConfigs) ? 'mt-3' : '' ?>">
                    <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                    <?php if (empty($s3SyncConfigs)): ?>
                    <p class="text-muted small mb-3">Copy this repository to another place after each backup: an S3 bucket, an SSH host, or a second disk. You can add more than one destination. Saving takes effect at once; there is nothing else to submit on this page.</p>
                    <?php endif; ?>
                    <div class="row g-2 align-items-end">
                        <div class="col-auto">
                            <label class="form-label small"><?= !empty($s3SyncConfigs) ? 'Add another destination' : 'Destination' ?></label>
                            <select name="plugin_config_id" class="form-select form-select-sm" required>
                                <?php foreach ($s3PluginConfigs as $cfg): ?>
                                <option value="<?= $cfg['id'] ?>"><?= htmlspecialchars($cfg['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-sm btn-info">
                                <i class="bi bi-cloud-plus me-1"></i><?= !empty($s3SyncConfigs) ? 'Save destination' : 'Save and enable' ?>
                            </button>
                        </div>
                    </div>
                </form>
                <?php endif; ?>

                <?php if (!empty($s3SyncConfigs)): ?>
                <!-- Restore from S3 -->
                <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded mt-3">
                    <div class="text-primary" style="font-size: 1.5rem;">
                        <i class="bi bi-cloud-download"></i>
                    </div>
                    <div class="flex-grow-1">
                        <h6 class="mb-1">Restore from the offsite copy</h6>
                        <p class="text-muted small mb-2">Bring the repository back from its copy. Use this to recover from local data loss or sync issues.</p>
                        <?php if (count($s3SyncConfigs) > 1): ?>
                        <div class="mb-2" style="max-width: 280px;">
                            <label class="form-label small mb-1">Restore from destination</label>
                            <select class="form-select form-select-sm" id="s3RestoreSource" onchange="document.querySelectorAll('.s3-restore-source').forEach(el => el.value = this.value)">
                                <?php foreach ($s3SyncConfigs as $dest): ?>
                                <option value="<?= $dest['plugin_config_id'] ?>"><?= htmlspecialchars($dest['config_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="d-flex gap-2 flex-wrap align-items-end">
                            <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/s3-restore" class="d-inline" data-confirm="Restore (replace) from the offsite copy?&#10;&#10;This will copy the repository data back and OVERWRITE local files.">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="mode" value="replace">
                                <input type="hidden" name="plugin_config_id" class="s3-restore-source" value="<?= $s3SyncConfigs[0]['plugin_config_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-primary" <?= $activeJob ? 'disabled' : '' ?>>
                                    <i class="bi bi-arrow-repeat me-1"></i>Restore (replace)
                                </button>
                            </form>
                            <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/s3-restore" class="d-inline" data-confirm="Restore (copy) from the offsite copy?&#10;&#10;This will create a NEW, READ-ONLY repository and copy the data into it. You can browse, restore and download from it, but not back up to it.">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="mode" value="copy">
                                <input type="hidden" name="plugin_config_id" class="s3-restore-source" value="<?= $s3SyncConfigs[0]['plugin_config_id'] ?>">
                                <div class="input-group input-group-sm" style="width: auto;">
                                    <input type="text" name="copy_name" class="form-control form-control-sm" placeholder="New repo name" value="<?= htmlspecialchars($repo['name']) ?>-copy" style="width: 140px;" required <?= $activeJob ? 'disabled' : '' ?>>
                                    <button type="submit" class="btn btn-outline-secondary" <?= $activeJob ? 'disabled' : '' ?>>
                                        <i class="bi bi-files me-1"></i>Restore (copy)
                                    </button>
                                </div>
                            </form>
                            <div class="text-muted small mt-2"><i class="bi bi-lock me-1"></i>A copy is read-only: browse, restore and download from it, but no backups, pruning or offsite sync.</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Repository Info -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-semibold">
                <i class="bi bi-info-circle me-1"></i> Repository Info
            </div>
            <div class="card-body">
                <!-- Storage Location -->
                <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded mb-3">
                    <?php if (($repo['storage_type'] ?? 'local') === 'remote_ssh'): ?>
                    <div class="text-info" style="font-size: 1.5rem;"><i class="bi bi-hdd-network"></i></div>
                    <div>
                        <h6 class="mb-1">Remote SSH</h6>
                        <div class="small text-muted">
                            <?php if (!empty($repo['remote_config_name'])): ?>
                            <div><strong><?= htmlspecialchars($repo['remote_config_name']) ?></strong></div>
                            <?php endif; ?>
                            <div>
                                <code class="text-muted"><?= htmlspecialchars(($repo['remote_user'] ?? '') . '@' . ($repo['remote_host'] ?? '')) ?><?= ((int)($repo['remote_port'] ?? 22)) !== 22 ? ':' . (int)$repo['remote_port'] : '' ?></code>
                            </div>
                            <div class="mt-1"><i class="bi bi-folder2 me-1"></i><?= htmlspecialchars($repo['path']) ?></div>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="text-primary" style="font-size: 1.5rem;"><i class="bi bi-hdd"></i></div>
                    <div>
                        <h6 class="mb-1">Local Storage<?php if (!empty($storageLocationLabel)): ?> <span class="text-muted fw-normal">&mdash; <?= htmlspecialchars($storageLocationLabel) ?></span><?php endif; ?></h6>
                        <div class="small"><code class="text-muted"><?= htmlspecialchars($localPath ?? $repo['path']) ?></code></div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php
                // Dedup ratio
                $dedupRatio = '--';
                $dedupSaved = '';
                if ($totalOriginal > 0 && $totalDedup > 0) {
                    $ratio = $totalOriginal / $totalDedup;
                    $dedupRatio = number_format($ratio, 1) . 'x';
                    $saved = $totalOriginal - $totalDedup;
                    if ($saved > 0) {
                        $fmtBytes = function(int $b) {
                            return \BBS\Services\ServerStats::formatBytes($b);
                        };
                        $dedupSaved = $fmtBytes($saved) . ' saved';
                    }
                }
                ?>

                <!-- Dedup & Encryption Stats -->
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <div class="p-3 bg-body-secondary rounded text-center h-100">
                            <div class="fw-bold fs-5 text-success"><?= $dedupRatio ?></div>
                            <div class="text-muted" style="font-size: 0.7rem;">Dedup Ratio</div>
                            <?php if ($dedupSaved): ?>
                            <div class="text-success" style="font-size: 0.7rem;"><?= $dedupSaved ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-3 bg-body-secondary rounded text-center h-100">
                            <div class="fw-bold fs-5"><i class="bi bi-shield-lock text-warning me-1" style="font-size: 0.9rem;"></i><?= htmlspecialchars($repo['encryption'] ?: 'none') ?></div>
                            <div class="text-muted" style="font-size: 0.7rem;">Encryption</div>
                        </div>
                    </div>
                </div>

                <!-- Details -->
                <table class="table table-sm small mb-0">
                    <?php
                        $borgVer = $repo['borg_version_last'] ?: ($agentBorgVersion ?? null);
                    ?>
                    <?php if ($borgVer): ?>
                    <tr>
                        <td class="text-muted" style="width: 40%;"><i class="bi bi-box-seam me-1"></i>Borg Version</td>
                        <td><code><?= htmlspecialchars($borgVer) ?></code></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted"><i class="bi bi-calendar-plus me-1"></i>Created</td>
                        <td><?= \BBS\Core\TimeHelper::format($repo['created_at'], 'M j, Y g:i A') ?></td>
                    </tr>
                    <?php if ($repo['encryption'] !== 'none' && !empty($repoPassphrase)): ?>
                    <tr>
                        <td class="text-muted"><i class="bi bi-key me-1"></i>Passphrase</td>
                        <td>
                            <code id="repoPassphrase" data-passphrase="<?= htmlspecialchars($repoPassphrase) ?>">*****</code>
                            <button type="button" class="btn btn-sm btn-link p-0 ms-2" id="togglePassphrase" title="Show/Hide passphrase">
                                <i class="bi bi-eye"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-link p-0 ms-1" id="copyPassphrase" title="Copy passphrase">
                                <i class="bi bi-clipboard"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-link p-0 ms-1" id="changePassphraseToggle" title="Change passphrase"
                                    <?= $activeJob ? 'disabled' : '' ?>>
                                <i class="bi bi-pencil"></i>
                            </button>

                            <div class="mt-2 d-none" id="changePassphraseBox">
                                <div class="input-group input-group-sm" style="max-width: 420px;">
                                    <input type="text" class="form-control font-monospace" id="newPassphrase" placeholder="New passphrase">
                                    <button class="btn btn-outline-secondary" type="button" id="suggestPassphrase" title="Generate one">
                                        <i class="bi bi-shuffle"></i>
                                    </button>
                                    <button class="btn btn-primary" type="button" id="savePassphrase">Change</button>
                                    <button class="btn btn-outline-secondary" type="button" id="cancelPassphrase">Cancel</button>
                                </div>
                                <div class="form-text">
                                    borg re-encrypts the repository key in place. Archives are untouched and clients need no change — they are given the passphrase with each job.
                                    <?php if ($activeJob): ?>
                                    <br><span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Not while a job is running on this repository.</span>
                                    <?php endif; ?>
                                </div>
                                <div id="passphraseResult" class="mt-2"></div>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td class="text-muted"><i class="bi bi-journal-text me-1"></i>Backup Plans</td>
                        <td>
                            <?php if (!empty($plans)): ?>
                                <?php foreach ($plans as $plan): ?>
                                <a href="/clients/<?= $agentId ?>?tab=schedules" class="text-decoration-none"><?= htmlspecialchars($plan['name']) ?></a><?php if ($plan !== end($plans)) echo ', '; ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                            <span class="text-muted">None</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>

        <!-- Recent Jobs -->
        <?php if (!empty($recentJobs)): ?>
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-semibold">
                <i class="bi bi-clock-history me-1"></i> Recent Jobs
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Time</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Duration</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($recentJobs, 0, 10) as $job): ?>
                            <tr style="cursor: pointer;" onclick="window.location='/queue/<?= $job['id'] ?>'">
                                <td class="small" style="white-space: nowrap;">
                                    <?= $job['completed_at'] ? \BBS\Core\TimeHelper::ago($job['completed_at']) : \BBS\Core\TimeHelper::ago($job['queued_at']) ?>
                                </td>
                                <td><?= htmlspecialchars(\BBS\Core\JobType::label($job['task_type'])) ?></td>
                                <td>
                                    <?php
                                    // Full class tokens with text-color pairings so warning/info
                                    // badges stay readable on light fills (#169).
                                    $jobWarn = $job['status'] === 'completed' && !empty($job['had_warnings']);
                                    $statusBadge = match($job['status']) {
                                        'completed' => $jobWarn ? 'bg-warning text-dark' : 'bg-success',
                                        'failed'    => 'bg-danger',
                                        'running'   => 'bg-info text-dark',
                                        'sent'      => 'bg-primary',
                                        'queued'    => 'bg-warning text-dark',
                                        default     => 'bg-secondary',
                                    };
                                    ?>
                                    <span class="badge <?= $statusBadge ?>"<?= $jobWarn ? ' title="' . htmlspecialchars(mb_substr($job['error_log'] ?? '', 0, 500)) . '"' : '' ?>><?= $jobWarn ? 'completed with warnings' : $job['status'] ?></span>
                                </td>
                                <td>
                                    <?php
                                    echo \BBS\Core\TimeHelper::duration((int) ($job['duration_seconds'] ?? 0));
                                    ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Maintenance Actions (Right) -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-semibold">
                <i class="bi bi-tools me-1"></i> Maintenance
            </div>
            <div class="card-body">
                <?php if ($repoLocked): ?>
                <p class="text-muted small mb-0">Nothing runs on this repository while it is locked.</p>
                <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <!-- Check -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-primary" style="font-size: 1.5rem;">
                            <i class="bi bi-shield-check"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Check Repository</h6>
                            <p class="text-muted small mb-2">Verify repository integrity by checking all archives for corruption or data errors. Safe to run anytime.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="check">
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-play-fill me-1"></i>Run Check
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if (empty($repo['read_only'])): ?>
                    <!-- Compact -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-success" style="font-size: 1.5rem;">
                            <i class="bi bi-arrows-collapse"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Compact Repository</h6>
                            <p class="text-muted small mb-2">Reclaim disk space by removing unused data chunks after pruning archives. Runs automatically every Saturday at 2 AM.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="compact">
                                <button type="submit" class="btn btn-sm btn-outline-success">
                                    <i class="bi bi-play-fill me-1"></i>Run Compact
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Rebuild Catalog -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-info" style="font-size: 1.5rem;">
                            <i class="bi bi-database-gear"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Rebuild Catalog</h6>
                            <p class="text-muted small mb-2">Re-scan recovery points to rebuild the browse catalog. <strong>Missing</strong> only indexes recovery points not yet in the catalog. <strong>Full</strong> drops all catalog data and re-indexes everything from scratch.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline" data-confirm="Rebuild missing catalog entries for this repository?&#10;&#10;This will scan for recovery points not yet indexed and add them to the catalog. Already-indexed data is preserved.">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="catalog_rebuild">
                                <button type="submit" class="btn btn-sm btn-outline-info">
                                    <i class="bi bi-play-fill me-1"></i>Rebuild Missing
                                </button>
                            </form>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline ms-2" data-confirm="FULL catalog rebuild for this repository?&#10;&#10;This will DROP all existing catalog data for this client and re-scan every recovery point from scratch.&#10;&#10;This may take a long time for large repositories.">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="catalog_rebuild_full">
                                <button type="submit" class="btn btn-sm btn-outline-warning">
                                    <i class="bi bi-arrow-clockwise me-1"></i>Rebuild Full
                                </button>
                            </form>
                        </div>
                    </div>

                    <hr class="my-1">

                    <?php if (empty($repo['read_only'])): ?>
                    <!-- Repair -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-warning" style="font-size: 1.5rem;">
                            <i class="bi bi-bandaid"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Repair Repository</h6>
                            <p class="text-muted small mb-2">Attempt to fix repository errors. <strong class="text-danger">Warning:</strong> May delete damaged data to restore consistency. Only use if Check reports errors.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline" data-confirm="Run REPAIR on this repository?&#10;&#10;This may delete damaged data to restore consistency. Only proceed if Check reported errors." data-confirm-danger="Repair">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="repair">
                                <button type="submit" class="btn btn-sm btn-outline-warning">
                                    <i class="bi bi-play-fill me-1"></i>Run Repair
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Break Lock -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-danger" style="font-size: 1.5rem;">
                            <i class="bi bi-unlock"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Break Lock</h6>
                            <p class="text-muted small mb-2">Forcibly remove stale locks from interrupted operations. <strong class="text-danger">Warning:</strong> Only use if you're certain no backup operations are currently running.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/maintenance" class="d-inline" data-confirm="BREAK LOCK on this repository?&#10;&#10;Only proceed if you're CERTAIN no backup operations are running." data-confirm-danger="Break Lock">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <input type="hidden" name="action" value="break_lock">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-play-fill me-1"></i>Break Lock
                                </button>
                            </form>
                        </div>
                    </div>

                    <?php if ($this->isAdmin()): ?>
                    <!-- Lock Repository -->
                    <div class="d-flex align-items-start gap-3 p-3 bg-body-secondary rounded">
                        <div class="text-danger" style="font-size: 1.5rem;">
                            <i class="bi bi-lock-fill"></i>
                        </div>
                        <div class="flex-grow-1">
                            <h6 class="mb-1">Lock Repository</h6>
                            <p class="text-muted small mb-2">Stop everything on this repository: its jobs are cancelled, its schedules pause<?= $isRemoteRepo ? '' : ', and the client can no longer reach it' ?>. BBS does this by itself when a client deletes backup data.</p>
                            <form method="POST" action="/repositories/<?= $repo['id'] ?>/lock" class="d-inline" data-confirm="Lock this repository?&#10;&#10;Running jobs on it are cancelled, and no backup, restore or maintenance runs until an admin unlocks it." data-confirm-danger="Lock">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-lock-fill me-1"></i>Lock
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php
// Size over time (#406): one point per archive, oldest first. The line is
// what each backup saw (original size); the bars are what each backup added
// to the repository after deduplication, which is where a wrong include or
// an un-deduplicable source (nightly tarballs) shows up as a spike. Capped
// at the latest 365 archives so a long-lived hourly plan still draws.
$sizeSeries = [];
foreach (array_reverse(array_slice($archives, 0, 365)) as $ar) {
    $sizeSeries[] = [
        'label' => \BBS\Core\TimeHelper::format($ar['created_at'], 'M j'),
        'full'  => \BBS\Core\TimeHelper::format($ar['created_at'], 'M j, Y g:i A'),
        'name'  => $ar['archive_name'],
        'plan'  => $ar['plan_name'] ?? '',
        'original' => (int) $ar['original_size'],
        'added' => (int) $ar['deduplicated_size'],
    ];
}
?>
<?php if (count($sizeSeries) >= 2): ?>
<div class="card border-0 shadow-sm mt-4" id="size-chart-section">
    <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-graph-up me-1"></i> Size over time</span>
        <span class="text-muted small fw-normal">Line: what each backup saw. Bars: what it added to the repository after deduplication.</span>
    </div>
    <div class="card-body" style="height: 240px;">
        <canvas id="sizeChart"></canvas>
    </div>
</div>
<?php endif; ?>

<!-- Archives -->
<div class="card border-0 shadow-sm mt-4" id="archives-section">
    <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-stack me-1"></i> Recovery Points (<?= $archiveCount ?>)</span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($archives)): ?>
        <div class="p-3 text-muted small">No archives yet. Run a backup to create the first recovery point.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th>Archive</th>
                        <th>Date</th>
                        <th>Files</th>
                        <th>Original Size</th>
                        <th>Dedup Size</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($archives as $ar):
                        $origLabel = \BBS\Services\ServerStats::formatBytes((int) $ar['original_size']);
                        $dedupLabel = \BBS\Services\ServerStats::formatBytes((int) $ar['deduplicated_size']);
                    ?>
                    <tr style="cursor:pointer" onclick="window.location='/clients/<?= $repo['agent_id'] ?>/repo/<?= $repo['id'] ?>/archive/<?= $ar['id'] ?>'">
                        <td>
                            <a href="/clients/<?= $repo['agent_id'] ?>/repo/<?= $repo['id'] ?>/archive/<?= $ar['id'] ?>" class="text-decoration-none">
                            <?php if (!empty($ar['plan_name'])): ?>
                                <span class="fw-semibold"><?= htmlspecialchars($ar['plan_name']) ?></span>
                                <br><code class="small text-muted"><?= htmlspecialchars($ar['archive_name']) ?></code>
                            <?php else: ?>
                                <code class="small"><?= htmlspecialchars($ar['archive_name']) ?></code>
                            <?php endif; ?>
                            </a>
                            <?php if (!empty($ar['databases_backed_up'])): ?>
                            <i class="bi bi-database text-info ms-1" title="Contains database backup"></i>
                            <?php endif; ?>
                            <?php if (!empty($ar['locked'])): ?>
                            <span class="badge text-bg-warning ms-1" title="Locked — excluded from pruning and deletion"><i class="bi bi-lock-fill"></i> Locked</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?= \BBS\Core\TimeHelper::format($ar['created_at'], 'M j, Y g:i A') ?></td>
                        <td><?= number_format($ar['file_count']) ?></td>
                        <td><?= $origLabel ?></td>
                        <td><?= $dedupLabel ?></td>
                        <td class="text-end text-nowrap" onclick="event.stopPropagation()">
                            <?php if ($repoLocked): ?>
                            <span class="text-muted small" title="The repository is locked">&mdash;</span>
                            <?php elseif (!empty($repo['read_only'])): ?>
                            <span class="text-muted small" title="Read-only copy">&mdash;</span>
                            <?php elseif (!empty($ar['locked'])): ?>
                            <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/archive/<?= $ar['id'] ?>/lock" class="d-inline"
                                  data-confirm="Unlock this archive?&#10;&#10;Normal retention rules will apply again — it can be pruned on the next cycle.">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <button type="submit" class="btn btn-sm btn-warning" title="Unlock — allow pruning again">
                                    <i class="bi bi-unlock"></i>
                                </button>
                            </form>
                            <button type="button" class="btn btn-sm btn-outline-danger" disabled title="Locked — unlock first to delete">
                                <i class="bi bi-trash"></i>
                            </button>
                            <?php else: ?>
                            <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/archive/<?= $ar['id'] ?>/lock" class="d-inline"
                                  data-confirm="Lock this archive?&#10;&#10;It will be excluded from pruning and cannot be deleted until unlocked (e.g. for a legal hold).">
                                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Lock — never prune or delete">
                                    <i class="bi bi-lock"></i>
                                </button>
                            </form>
                            <button type="button" class="btn btn-sm btn-outline-danger"
                                    data-bs-toggle="modal" data-bs-target="#deleteArchiveModal<?= $ar['id'] ?>">
                                <i class="bi bi-trash"></i>
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php foreach ($archives as $ar): ?>
<div class="modal fade" id="deleteArchiveModal<?= $ar['id'] ?>" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header border-danger">
                <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Delete Archive</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to permanently delete this archive? This action cannot be undone.</p>
                <table class="table table-sm small mb-0">
                    <tr><td class="text-muted" style="width:35%;">Client</td><td class="fw-semibold"><?= htmlspecialchars($repo['agent_name'] ?? '') ?></td></tr>
                    <tr><td class="text-muted">Repository</td><td class="fw-semibold"><?= htmlspecialchars($repo['name']) ?></td></tr>
                    <tr><td class="text-muted">Archive</td><td><code><?= htmlspecialchars($ar['archive_name']) ?></code></td></tr>
                    <tr><td class="text-muted">Created</td><td><?= \BBS\Core\TimeHelper::format($ar['created_at'], 'M j, Y g:i A') ?></td></tr>
                    <tr><td class="text-muted">Files</td><td><?= number_format($ar['file_count']) ?></td></tr>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" action="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>/archive/<?= $ar['id'] ?>/delete" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                    <button type="submit" class="btn btn-sm btn-danger"><i class="bi bi-trash me-1"></i>Delete Archive</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<!-- Danger Zone -->
<?php if ($this->isAdmin()): ?>
<hr class="mt-4 mb-0">
<div class="card border-0 shadow-sm mt-4 border-danger">
    <div class="card-header fw-semibold text-danger">
        <i class="bi bi-exclamation-triangle me-1"></i> Danger Zone
    </div>
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h6 class="mb-1">Delete Repository</h6>
                <p class="text-muted small mb-0">Permanently delete this repository and all its data. This cannot be undone.</p>
            </div>
            <?php
            $hasLockedArchives = !empty(array_filter($archives, fn($a) => !empty($a['locked'])));
            $deleteBlocked = count($plans) > 0 || $activeJob || $hasLockedArchives;
            $blockReason = $hasLockedArchives
                ? 'Repository contains locked archives — unlock them first'
                : (count($plans) > 0
                    ? "Delete the " . count($plans) . " backup plan(s) using this repo first"
                    : "Wait for active jobs to finish first");
            ?>
            <?php if ($deleteBlocked): ?>
            <button class="btn btn-outline-danger" disabled title="<?= htmlspecialchars($blockReason) ?>">
                <i class="bi bi-trash me-1"></i>Delete
            </button>
            <?php else: ?>
            <form method="POST" action="/repositories/<?= $repo['id'] ?>/delete" id="deleteRepoForm">
                <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                <?php if (($repo['storage_type'] ?? 'local') !== 'remote_ssh' && !empty($s3SyncConfigs)): ?>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="delete_from_s3" id="deleteFromS3" value="1">
                    <label class="form-check-label small" for="deleteFromS3">
                        <i class="bi bi-cloud text-info me-1"></i>Also delete the offsite copy<?= count($s3SyncConfigs) > 1 ? ' (all ' . count($s3SyncConfigs) . ' destinations)' : '' ?>
                    </label>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-outline-danger">
                    <i class="bi bi-trash me-1"></i>Delete Repository
                </button>
            </form>
            <script>
            document.getElementById('deleteRepoForm').addEventListener('submit', function(e) {
                var deleteS3 = document.getElementById('deleteFromS3');
                var msg = 'PERMANENTLY delete repository "<?= htmlspecialchars($repo['name'], ENT_QUOTES) ?>", all its archives, and the data on disk?';
                if (deleteS3 && deleteS3.checked) {
                    msg += '\n\nThis will ALSO delete the offsite copy!';
                }
                msg += '\n\nThis action is NOT reversible.';
                if (!confirm(msg)) {
                    e.preventDefault();
                }
            });
            </script>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($repoPassphrase)): ?>
<script>
(function() {
    var el = document.getElementById('repoPassphrase');
    var toggleBtn = document.getElementById('togglePassphrase');
    var copyBtn = document.getElementById('copyPassphrase');
    if (!el || !toggleBtn) return;
    var visible = false;

    toggleBtn.addEventListener('click', function() {
        visible = !visible;
        el.textContent = visible ? el.dataset.passphrase : '*****';
        toggleBtn.querySelector('i').className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
    });

    if (copyBtn) {
        copyBtn.addEventListener('click', function() {
            BBS.copyText(el.dataset.passphrase).then(function() {
                var icon = copyBtn.querySelector('i');
                icon.className = 'bi bi-check';
                setTimeout(function() { icon.className = 'bi bi-clipboard'; }, 1500);
            });
        });
    }
})();

// Rename toggle
var renameToggle = document.getElementById('renameToggle');
var renameForm = document.getElementById('renameForm');
var renameCancel = document.getElementById('renameCancel');
if (renameToggle && renameForm) {
    renameToggle.addEventListener('click', function() {
        renameForm.classList.remove('d-none');
        renameToggle.classList.add('d-none');
        renameForm.querySelector('input[name="name"]').focus();
    });
    if (renameCancel) {
        renameCancel.addEventListener('click', function() {
            renameForm.classList.add('d-none');
            renameToggle.classList.remove('d-none');
        });
    }
}
</script>
<?php endif; ?>

<script>
(function () {
    const toggle = document.getElementById('changePassphraseToggle');
    if (!toggle) return;
    const box     = document.getElementById('changePassphraseBox');
    const input   = document.getElementById('newPassphrase');
    const result  = document.getElementById('passphraseResult');
    const repoId  = <?= (int) $repo['id'] ?>;
    const csrf    = '<?= $this->csrfToken() ?>';

    function randomPassphrase() {
        const b = new Uint8Array(16);
        crypto.getRandomValues(b);
        return Array.from(b).map(x => x.toString(16).padStart(2, '0')).join('');
    }

    toggle.addEventListener('click', function () {
        box.classList.toggle('d-none');
        if (!box.classList.contains('d-none') && !input.value) {
            input.value = randomPassphrase();
            input.focus();
            input.select();
        }
    });
    document.getElementById('cancelPassphrase').addEventListener('click', function () {
        box.classList.add('d-none');
        result.innerHTML = '';
    });
    document.getElementById('suggestPassphrase').addEventListener('click', function () {
        input.value = randomPassphrase();
        input.focus();
        input.select();
    });

    document.getElementById('savePassphrase').addEventListener('click', async function () {
        const value = input.value.trim();
        if (!value) { input.focus(); return; }
        if (!confirm('Change the passphrase for this repository?\n\nThe current passphrase stops working. Make sure you have a copy of the new one before continuing.')) return;

        const btn = this;
        btn.disabled = true;
        const label = btn.textContent;
        btn.textContent = 'Changing…';
        result.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>borg is re-encrypting the repository key…</div>';
        try {
            const body = new URLSearchParams({ csrf_token: csrf, passphrase: value });
            const r = await fetch('/repositories/' + repoId + '/passphrase', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf },
                credentials: 'same-origin',
                body,
            });
            const d = await r.json();
            if (d.status === 'ok') {
                // Update the row in place so the copy button hands out the
                // new one rather than the passphrase that no longer opens it.
                const code = document.getElementById('repoPassphrase');
                if (code) {
                    code.dataset.passphrase = value;
                    if (code.textContent !== '*****') code.textContent = value;
                }
                result.innerHTML = '<div class="alert alert-success py-2 px-3 mb-0 small">' + bbsEsc(d.message) + '</div>';
                input.value = '';
                setTimeout(() => box.classList.add('d-none'), 2500);
            } else if (d.orphaned) {
                // borg took it, we could not store it. Do not auto-dismiss.
                result.innerHTML = '<div class="alert alert-danger py-2 px-3 mb-0 small"><strong>Write this down now.</strong><br>' + bbsEsc(d.message) + '</div>';
            } else {
                result.innerHTML = '<div class="alert alert-warning py-2 px-3 mb-0 small">' + bbsEsc(d.message || d.error || 'Failed') +
                    (d.output ? '<pre class="mt-2 mb-0 small" style="white-space:pre-wrap;">' + d.output.replace(/</g, '&lt;') + '</pre>' : '') + '</div>';
            }
        } catch (e) {
            result.innerHTML = '<div class="alert alert-danger py-2 px-3 mb-0 small">Request failed: ' + e.message + '</div>';
        } finally {
            btn.disabled = false;
            btn.textContent = label;
        }
    });
})();
</script>

<?php if (count($sizeSeries) >= 2): ?>
<script src="/assets/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    const el = document.getElementById('sizeChart');
    if (!el || !window.Chart) return;
    const pts = <?= json_encode($sizeSeries) ?>;
    const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    const tc = isDark ? '#8b929a' : '#6c757d';
    const gc = isDark ? 'rgba(255,255,255,0.06)' : 'rgba(0,0,0,0.04)';
    const fmtB = b => { b = Number(b); const s = '\u00A0'; if (b >= 1099511627776) return (b/1099511627776).toFixed(2)+s+'TB'; if (b >= 1073741824) return (b/1073741824).toFixed(2)+s+'GB'; if (b >= 1048576) return (b/1048576).toFixed(1)+s+'MB'; if (b >= 1024) return (b/1024).toFixed(0)+s+'KB'; return b+s+'B'; };
    // Label every Nth point so the axis stays readable on long runs.
    const step = Math.max(1, Math.ceil(pts.length / 12));
    new Chart(el.getContext('2d'), {
        data: {
            labels: pts.map(p => p.label),
            datasets: [
                { type: 'line', label: 'Archive size', yAxisID: 'y', data: pts.map(p => p.original),
                  borderColor: 'rgba(54, 162, 235, 0.9)', backgroundColor: 'rgba(54, 162, 235, 0.15)', fill: true, tension: 0.2,
                  pointRadius: pts.length > 120 ? 0 : 2, borderWidth: 1.5, order: 2 },
                { type: 'bar', label: 'Added after dedup', yAxisID: 'y2', data: pts.map(p => p.added),
                  backgroundColor: 'rgba(75, 192, 192, 0.7)', borderRadius: 2, order: 1 },
            ]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    position: 'bottom', labels: { boxWidth: 10, font: { size: 10 }, padding: 10, color: tc },
                    // Clicking a series shows only that series; clicking it again
                    // shows both. Chart.js's default hides the clicked one, which
                    // reads backwards (#500).
                    onClick: (e, item, legend) => {
                        const chart = legend.chart;
                        const n = chart.data.datasets.length;
                        const onlyThis = [...Array(n).keys()].every(i => i === item.datasetIndex ? chart.isDatasetVisible(i) : !chart.isDatasetVisible(i));
                        for (let i = 0; i < n; i++) chart.setDatasetVisibility(i, onlyThis ? true : i === item.datasetIndex);
                        chart.update();
                    },
                },
                tooltip: {
                    callbacks: {
                        title: items => { const p = pts[items[0].dataIndex]; return p.full + (p.plan ? ' \u00B7 ' + p.plan : ''); },
                        label: item => ' ' + item.dataset.label + ': ' + fmtB(item.raw),
                        afterBody: items => [pts[items[0].dataIndex].name],
                    }
                }
            },
            scales: {
                x: { ticks: { color: tc, font: { size: 9 }, maxRotation: 0, autoSkip: false, callback: function (v, i) { return i % step === 0 ? this.getLabelForValue(v) : ''; } }, grid: { display: false } },
                y: { position: 'left', beginAtZero: true, ticks: { color: tc, font: { size: 10 }, callback: v => fmtB(v) }, grid: { color: gc }, title: { display: true, text: 'Archive size', color: tc, font: { size: 10 } } },
                y2: { position: 'right', beginAtZero: true, ticks: { color: tc, font: { size: 10 }, callback: v => fmtB(v) }, grid: { drawOnChartArea: false }, title: { display: true, text: 'Added', color: tc, font: { size: 10 } } },
            }
        }
    });
})();
</script>
<?php endif; ?>
