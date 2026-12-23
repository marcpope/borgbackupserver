<?php
function fmtSize($bytes) {
    $s = "\u{00A0}";
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . "{$s}GB";
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . "{$s}MB";
    if ($bytes >= 1024) return round($bytes / 1024, 1) . "{$s}KB";
    return $bytes . "{$s}B";
}

// Status codes from borg + display label and full badge class token.
// Using pre-composed class strings (rather than just a color name) lets us
// combine Bootstrap 5.3's *-subtle / *-emphasis pairs for readable badges on
// subtle variants — the old `bg-body-secondary` single-class token rendered
// near-invisibly on dark cards (#132).
$statusLabels = [
    'A' => ['Added',            'text-bg-success'],
    'M' => ['Modified',         'text-bg-warning'],
    'C' => ['Metadata Changed', 'text-bg-primary'],
    'U' => ['Unchanged',        'text-bg-secondary'],
    'D' => ['Directory',        'bg-secondary-subtle text-secondary-emphasis'],
    'S' => ['Symlink',          'bg-secondary-subtle text-secondary-emphasis'],
    'H' => ['Hardlink',         'bg-secondary-subtle text-secondary-emphasis'],
    'X' => ['Excluded',         'bg-warning-subtle text-warning-emphasis'],
    'B' => ['Block Device',     'bg-secondary-subtle text-secondary-emphasis'],
    'F' => ['FIFO',             'bg-secondary-subtle text-secondary-emphasis'],
    'E' => ['Empty',            'bg-secondary-subtle text-secondary-emphasis'],
];

// Non-file entry types — exclude from file counts and size totals
$nonFileStatuses = ['D', 'S', 'H', 'X', 'B', 'F', 'E'];

$durLabel = \BBS\Core\TimeHelper::duration((int) ($jobInfo['duration_seconds'] ?? 0));

// Separate file entries from non-file entries
$fileRows = [];
$otherRows = [];
$totalFiles = 0;
$totalSize = 0;
$otherCount = 0;
foreach ($statusBreakdown as $row) {
    if (in_array($row['status'], $nonFileStatuses)) {
        $otherRows[] = $row;
        $otherCount += (int) $row['cnt'];
    } else {
        $fileRows[] = $row;
        $totalFiles += (int) $row['cnt'];
        $totalSize += (int) $row['total_size'];
    }
}
// "Grand Total" row includes directories, symlinks, etc. per #133 feedback
$grandTotalCount = $totalFiles + $otherCount;

$hasDatabases = !empty($archive['databases_backed_up']);
$dbInfo = $hasDatabases ? json_decode($archive['databases_backed_up'], true) : null;

$savings = $archive['original_size'] > 0
    ? round((1 - $archive['deduplicated_size'] / $archive['original_size']) * 100, 1)
    : 0;
// Rounding can produce 100 even when dedup is > 0 bytes (#191).
if ($savings >= 100 && $archive['deduplicated_size'] > 0) {
    $savings = 99.9;
}
?>

<style>
/* Archive detail — Status Breakdown footer row (#133 item 2).
   The old `tfoot.border-top` with `fw-semibold` rendered the Total row
   nearly invisible on dark cards. Give it a subtle tinted background,
   bolder weight, and a proper top border so it reads as a summary row. */
.status-breakdown-foot { border-top: 2px solid var(--bs-border-color); }
.status-breakdown-foot td {
    background-color: var(--bs-tertiary-bg);
    padding-top: 0.55rem;
    padding-bottom: 0.55rem;
}
.status-breakdown-foot tr:not(:last-child) td { border-bottom: 1px solid var(--bs-border-color-translucent); }
</style>

<!-- Breadcrumb -->
<nav aria-label="breadcrumb" class="mb-3">
    <ol class="breadcrumb mb-0">
        <li class="breadcrumb-item"><a href="/clients" class="text-decoration-none">Clients</a></li>
        <li class="breadcrumb-item"><a href="/clients/<?= $agentId ?>" class="text-decoration-none"><?= htmlspecialchars($agent['name']) ?></a></li>
        <li class="breadcrumb-item"><a href="/clients/<?= $agentId ?>?tab=repos" class="text-decoration-none">Repos</a></li>
        <li class="breadcrumb-item"><a href="/clients/<?= $agentId ?>/repo/<?= $repo['id'] ?>" class="text-decoration-none"><?= htmlspecialchars($repo['name']) ?></a></li>
        <li class="breadcrumb-item active"><?= htmlspecialchars($planName ?: $archive['archive_name']) ?></li>
    </ol>
</nav>

<!-- Header -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
                <h4 class="mb-1">
                    <i class="bi bi-archive text-primary me-2"></i>
                    <?= htmlspecialchars($planName ?: $archive['archive_name']) ?>
                    <?php if ($hasDatabases): ?>
                    <span class="badge text-bg-info ms-2" style="font-size: 0.6em; vertical-align: middle;"><i class="bi bi-database me-1"></i>Databases</span>
                    <?php endif; ?>
                </h4>
                <?php if ($planName): ?>
                <div class="text-muted small"><code><?= htmlspecialchars($archive['archive_name']) ?></code></div>
                <?php endif; ?>
            </div>
            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php
                // Step through the repository's archives newest-first, the
                // order of the recovery points list (#475). Left/right arrow
                // keys do the same (see script below).
                $archiveUrl = "/clients/{$agentId}/repo/{$repo['id']}/archive/";
                $newerTitle = $nextArchive ? 'Newer: ' . \BBS\Core\TimeHelper::format($nextArchive['created_at'], 'M j, Y g:i A') . ' (←)' : 'This is the newest archive';
                $olderTitle = $prevArchive ? 'Older: ' . \BBS\Core\TimeHelper::format($prevArchive['created_at'], 'M j, Y g:i A') . ' (→)' : 'This is the oldest archive';
                ?>
                <div class="btn-group btn-group-sm me-2" role="group" aria-label="Step through archives">
                    <a href="<?= $nextArchive ? $archiveUrl . (int) $nextArchive['id'] : '#' ?>" id="archive-nav-newer" class="btn btn-outline-secondary<?= $nextArchive ? '' : ' disabled' ?>" title="<?= htmlspecialchars($newerTitle) ?>"<?= $nextArchive ? '' : ' aria-disabled="true" tabindex="-1"' ?>>
                        <i class="bi bi-chevron-left"></i><span class="d-none d-md-inline ms-1">Newer</span>
                    </a>
                    <span class="btn btn-outline-secondary disabled text-body" style="opacity:1;" title="Position in the recovery points list, newest first"><?= (int) $archivePosition ?> / <?= (int) $archiveCount ?></span>
                    <a href="<?= $prevArchive ? $archiveUrl . (int) $prevArchive['id'] : '#' ?>" id="archive-nav-older" class="btn btn-outline-secondary<?= $prevArchive ? '' : ' disabled' ?>" title="<?= htmlspecialchars($olderTitle) ?>"<?= $prevArchive ? '' : ' aria-disabled="true" tabindex="-1"' ?>>
                        <span class="d-none d-md-inline me-1">Older</span><i class="bi bi-chevron-right"></i>
                    </a>
                </div>
                <a href="/clients/<?= $agentId ?>?tab=restore&archive=<?= $archive['id'] ?>&mode=files" class="btn btn-sm btn-primary">
                    <i class="bi bi-cloud-download me-1"></i>Restore Files
                </a>
                <?php if ($hasDatabases): ?>
                <a href="/clients/<?= $agentId ?>?tab=restore&archive=<?= $archive['id'] ?>&mode=database" class="btn btn-sm btn-info">
                    <i class="bi bi-database me-1"></i>Restore Databases
                </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Stats Row — same icon-on-left pattern as /clients, /queue, dashboard -->
        <div class="row g-3 mt-3">
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100 metric-card-blue">
                    <div class="card-body d-flex align-items-center">
                        <div class="stat-icon bg-primary bg-opacity-10 text-primary rounded-3 p-3 me-3">
                            <i class="bi bi-hdd fs-3"></i>
                        </div>
                        <div>
                            <div class="text-muted small">Total Size</div>
                            <div class="fs-4 fw-bold"><?= fmtSize($archive['original_size']) ?></div>
                            <div class="text-muted small">original, pre-dedup</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100 metric-card-success">
                    <div class="card-body d-flex align-items-center">
                        <div class="stat-icon bg-success bg-opacity-10 text-success rounded-3 p-3 me-3">
                            <i class="bi bi-archive fs-3"></i>
                        </div>
                        <div>
                            <div class="text-muted small">On Disk</div>
                            <div class="fs-4 fw-bold"><?= fmtSize($archive['deduplicated_size']) ?></div>
                            <div class="text-muted small"><?= $savings ?>% dedup savings</div>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            // Two file counts coexist for an archive (#192):
            //
            //   - $grandTotalCount comes from our ClickHouse catalog —
            //     one row per path emitted by `borg create --list`. This
            //     is what's actually navigable in the restore browser.
            //   - $archive['file_count'] is borg's own `nfiles` from the
            //     archive stats. It counts each hardlink target separately,
            //     so on systems with heavy hardlinks (package caches,
            //     Docker layers, NixOS) it can run 2-3x higher than the
            //     real path count and swing wildly between backups.
            //
            // Show the catalog-derived count as the headline since it's
            // the meaningful one, and surface borg's number underneath
            // when it differs noticeably so the user has the full picture.
            $borgFileCount = (int) ($archive['file_count'] ?? 0);
            $catalogCount = (int) $grandTotalCount;
            $primaryCount = $catalogCount > 0 ? $catalogCount : $borgFileCount;
            $showBorgSub = $catalogCount > 0
                && $borgFileCount > 0
                && abs($borgFileCount - $catalogCount) > max(10, $catalogCount * 0.01);
            $tileTitle = $catalogCount > 0
                ? "Counted from one event per path emitted by borg's --list output during backup. "
                  . "Borg's archive stats also report 'nfiles' = " . number_format($borgFileCount)
                  . ($showBorgSub
                      ? "; the difference is normal on systems with many hardlinks — borg's nfiles counts each hardlink target separately, while the catalog records one entry per path."
                      : '.')
                : "File count as recorded by borg when the archive was created.";
            ?>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100 metric-card-cyan" title="<?= htmlspecialchars($tileTitle) ?>">
                    <div class="card-body d-flex align-items-center">
                        <div class="stat-icon bg-info bg-opacity-10 text-info rounded-3 p-3 me-3">
                            <i class="bi bi-files fs-3"></i>
                        </div>
                        <div>
                            <div class="text-muted small">Files in Archive</div>
                            <div class="fs-4 fw-bold"><?= number_format($primaryCount) ?></div>
                            <div class="text-muted small">
                                <?php if ($catalogCount > 0): ?>
                                    from catalog<?php if ($showBorgSub): ?> · borg: <?= number_format($borgFileCount) ?><?php endif; ?>
                                <?php else: ?>
                                    from borg manifest
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100 metric-card-warning">
                    <div class="card-body d-flex align-items-center">
                        <div class="stat-icon bg-warning bg-opacity-10 text-warning rounded-3 p-3 me-3">
                            <i class="bi bi-clock-history fs-3"></i>
                        </div>
                        <div>
                            <div class="text-muted small">Duration</div>
                            <div class="fs-4 fw-bold"><?= htmlspecialchars($durLabel) ?></div>
                            <div class="text-muted small"><?= $jobInfo['completed_at'] ?? '' ? \BBS\Core\TimeHelper::ago($jobInfo['completed_at']) : '' ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($clickhouseAvailable && !empty($statusBreakdown)): ?>
<!-- File Changes + Largest Files -->
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header card-head-gradient fw-semibold">
                <i class="bi bi-bar-chart me-1"></i> File Changes
            </div>
            <div class="card-body">
                <?php if ($totalFiles > 0): ?>
                <div class="progress mb-3" style="height: 24px;">
                    <?php foreach ($fileRows as $row):
                        $cnt = (int) $row['cnt'];
                        if ($cnt === 0) continue;
                        $pct = round(($cnt / $totalFiles) * 100, 1);
                        [$label, $badge] = $statusLabels[$row['status']] ?? [$row['status'], 'bg-secondary'];
                        // Floor present-but-tiny change categories to a visible
                        // sliver instead of dropping them — on mature backups the
                        // added/modified counts are well under 1% of the total, so
                        // a hard threshold made the bar read as 100% Unchanged even
                        // when files changed (#305). The dominant Unchanged segment
                        // flex-shrinks to make room.
                        $style = 'width: ' . $pct . '%;';
                        if ($row['status'] !== 'U') $style .= ' min-width: 6px;';
                    ?>
                    <div class="progress-bar <?= $badge ?>" style="<?= $style ?>" title="<?= $label ?>: <?= number_format($cnt) ?> files"><?php if ($pct > 5): ?><?= $label ?><?php endif; ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <table class="table table-sm small mb-0">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th class="text-end">Files</th>
                            <th class="text-end">Size</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($fileRows as $row):
                            [$label, $badge] = $statusLabels[$row['status']] ?? [$row['status'], 'bg-secondary'];
                        ?>
                        <tr>
                            <td><span class="badge <?= $badge ?>"><?= $label ?></span></td>
                            <td class="text-end"><?= number_format($row['cnt']) ?></td>
                            <td class="text-end"><?= fmtSize($row['total_size']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if ($prevArchive): ?>
                        <tr id="row-deleted" hidden>
                            <td><span class="badge text-bg-danger">Deleted</span></td>
                            <td class="text-end" id="deleted-count">--</td>
                            <td class="text-end" id="deleted-size">--</td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($otherRows)): ?>
                        <tr><td colspan="3" class="text-muted small pt-3 border-0">Other Entries</td></tr>
                        <?php foreach ($otherRows as $row):
                            [$label, $badge] = $statusLabels[$row['status']] ?? [$row['status'], 'bg-secondary'];
                        ?>
                        <tr>
                            <td><span class="badge <?= $badge ?>"><?= $label ?></span></td>
                            <td class="text-end text-muted"><?= number_format($row['cnt']) ?></td>
                            <td class="text-end text-muted">--</td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot class="status-breakdown-foot">
                        <tr>
                            <td class="fw-bold">Files Total</td>
                            <td class="text-end fw-bold"><?= number_format($totalFiles) ?></td>
                            <td class="text-end fw-bold"><?= fmtSize($totalSize) ?></td>
                        </tr>
                        <?php if ($otherCount > 0): ?>
                        <tr>
                            <td class="fw-bold">Grand Total</td>
                            <td class="text-end fw-bold"><?= number_format($grandTotalCount) ?></td>
                            <td class="text-end text-muted small">incl. dirs/links</td>
                        </tr>
                        <?php endif; ?>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header card-head-gradient fw-semibold">
                <i class="bi bi-file-earmark-arrow-up me-1"></i> Largest Files
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm small mb-0">
                        <thead>
                            <tr>
                                <th>File</th>
                                <th class="text-end" style="width: 100px;">Size</th>
                                <th style="width: 90px;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($largestFiles as $f):
                                [$label, $badge] = $statusLabels[$f['status']] ?? [$f['status'], 'bg-secondary'];
                            ?>
                            <tr>
                                <td style="word-break: break-all;" title="<?= htmlspecialchars($f['path']) ?>">
                                    <span class="small"><?= htmlspecialchars($f['path']) ?></span>
                                </td>
                                <td class="text-end text-nowrap"><?= fmtSize($f['file_size']) ?></td>
                                <td><span class="badge <?= $badge ?>"><?= $label ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($largestFiles)): ?>
                            <tr><td colspan="3" class="text-muted text-center py-3">No file data available</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- File Browser -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header card-head-gradient fw-semibold d-flex justify-content-between align-items-center">
        <div>
            <i class="bi bi-files me-1"></i> File Browser
        </div>
        <div style="width: 280px;">
            <input type="text" class="form-control form-control-sm" id="fileBrowserSearch" placeholder="Search files...">
        </div>
    </div>
    <div class="card-body pb-0">
        <ul class="nav nav-tabs" id="fileBrowserTabs">
            <li class="nav-item"><a class="nav-link active" href="javascript:void(0)" data-status="">All</a></li>
            <li class="nav-item"><a class="nav-link" href="javascript:void(0)" data-status="A">Added <span class="badge text-bg-success" id="tab-count-A"></span></a></li>
            <li class="nav-item"><a class="nav-link" href="javascript:void(0)" data-status="M">Modified <span class="badge text-bg-warning" id="tab-count-M"></span></a></li>
            <?php if ($prevArchive): ?>
            <li class="nav-item"><a class="nav-link" href="javascript:void(0)" data-status="deleted">Deleted <span class="badge text-bg-danger" id="tab-count-deleted"></span></a></li>
            <?php endif; ?>
            <li class="nav-item"><a class="nav-link" href="javascript:void(0)" data-status="U">Unchanged <span class="badge text-bg-secondary" id="tab-count-U"></span></a></li>
        </ul>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover small mb-0" id="fileBrowserTable">
                <thead>
                    <tr>
                        <th data-sort="path" style="cursor:pointer;" title="Sort by path">Path<i class="bi ms-1"></i></th>
                        <th data-sort="size" class="text-end text-nowrap" style="width:100px;cursor:pointer;" title="Sort by size">Size<i class="bi ms-1"></i></th>
                        <th style="width:90px;">Status</th>
                    </tr>
                </thead>
                <tbody id="fileBrowserBody">
                    <tr><td colspan="3" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-1"></span> Loading...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-top">
            <small class="text-muted" id="fileBrowserInfo">--</small>
            <div>
                <button class="btn btn-sm btn-outline-secondary" id="fileBrowserPrev" disabled>&laquo; Prev</button>
                <button class="btn btn-sm btn-outline-secondary" id="fileBrowserNext" disabled>Next &raquo;</button>
            </div>
        </div>
    </div>
</div>

<script>
// Left/right arrow keys step to the newer/older archive (#475), unless the
// user is typing in a field or a modal is open.
document.addEventListener('keydown', function(e) {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    var t = e.target;
    if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
    if (document.querySelector('.modal.show')) return;
    var link = document.getElementById(e.key === 'ArrowLeft' ? 'archive-nav-newer' : 'archive-nav-older');
    if (link && !link.classList.contains('disabled')) {
        e.preventDefault();
        window.location = link.href;
    }
});
(function() {
    var agentId = <?= $agentId ?>;
    var repoId = <?= $repo['id'] ?>;
    var archiveId = <?= $archiveId ?>;
    var prevArchiveId = <?= $prevArchive ? (int) $prevArchive['id'] : 'null' ?>;
    var currentStatus = '';
    var currentSearch = '';
    var currentSort = 'path';
    var currentDir = 'asc';
    var currentPage = 1;
    var perPage = 50;
    var searchTimeout = null;

    // [label, full-badge-class-token] — must mirror $statusLabels in the PHP prelude
    var statusLabels = {
        'A': ['Added',            'text-bg-success'],
        'M': ['Modified',         'text-bg-warning'],
        'C': ['Metadata Changed', 'text-bg-primary'],
        'U': ['Unchanged',        'text-bg-secondary'],
        'D': ['Directory',        'bg-secondary-subtle text-secondary-emphasis'],
        'S': ['Symlink',          'bg-secondary-subtle text-secondary-emphasis'],
        'H': ['Hardlink',         'bg-secondary-subtle text-secondary-emphasis'],
        'X': ['Excluded',         'bg-warning-subtle text-warning-emphasis'],
        'deleted': ['Deleted',    'text-bg-danger']
    };

    <?php foreach ($statusBreakdown as $row): ?>
    <?php if (!in_array($row['status'], $nonFileStatuses)): ?>
    var el = document.getElementById('tab-count-<?= $row['status'] ?>');
    if (el) el.textContent = '<?= number_format($row['cnt']) ?>';
    <?php endif; ?>
    <?php endforeach; ?>

    // Deferred: deleted-files summary. The anti-join that computes it is
    // expensive on large archives (millions of paths), so it's served by a
    // separate endpoint rather than blocking the initial page render.
    <?php if ($prevArchive): ?>
    (function loadDeletedSummary() {
        fetch('/clients/' + <?= (int) $agentId ?> + '/repo/' + <?= (int) $repo['id'] ?> + '/archive/' + <?= (int) $archiveId ?> + '/deleted-summary', { credentials: 'same-origin' })
            .then(function(r) { return r.ok ? r.json() : null; })
            .then(function(d) {
                if (!d || d.error || !d.count) return;
                var row = document.getElementById('row-deleted');
                var cnt = document.getElementById('deleted-count');
                var sz  = document.getElementById('deleted-size');
                var tab = document.getElementById('tab-count-deleted');
                if (cnt) cnt.textContent = Number(d.count).toLocaleString();
                if (sz)  sz.textContent  = fmtSize(d.size);
                if (row) row.hidden = false;
                if (tab) tab.textContent = Number(d.count).toLocaleString();
            })
            .catch(function() { /* silent */ });
    })();
    <?php endif; ?>

    function esc(s) { return s ? String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;') : ''; }

    function fmtSize(b) {
        if (!b || b == 0) return '--';
        b = parseInt(b);
        const s = '\u00A0';
        if (b >= 1073741824) return (b / 1073741824).toFixed(1) + s + 'GB';
        if (b >= 1048576) return (b / 1048576).toFixed(1) + s + 'MB';
        if (b >= 1024) return (b / 1024).toFixed(1) + s + 'KB';
        return b + s + 'B';
    }

    function loadFiles() {
        var tbody = document.getElementById('fileBrowserBody');
        tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-1"></span> Loading...</td></tr>';

        var url = '/clients/' + agentId + '/repo/' + repoId + '/archive/' + archiveId + '/files'
            + '?page=' + currentPage + '&per_page=' + perPage
            + '&sort=' + currentSort + '&dir=' + currentDir;
        if (currentStatus) url += '&status=' + encodeURIComponent(currentStatus);
        if (currentSearch) url += '&search=' + encodeURIComponent(currentSearch);
        if (currentStatus === 'deleted' && prevArchiveId) url += '&prev_archive_id=' + prevArchiveId;

        fetch(url, { credentials: 'same-origin' })
            .then(function(r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function(data) {
                if (data.error) { throw new Error(data.error); }
                var html = '';
                if (data.files && data.files.length > 0) {
                    data.files.forEach(function(f) {
                        var st = statusLabels[f.status] || [f.status, 'bg-secondary'];
                        html += '<tr>';
                        html += '<td style="word-break:break-all;">' + esc(f.path) + '</td>';
                        html += '<td class="text-end text-nowrap">' + fmtSize(f.file_size) + '</td>';
                        html += '<td><span class="badge ' + st[1] + '">' + st[0] + '</span></td>';
                        html += '</tr>';
                    });
                } else {
                    html = '<tr><td colspan="3" class="text-center text-muted py-4">No files found</td></tr>';
                }
                tbody.innerHTML = html;

                var total = data.total || 0;
                var pages = Math.ceil(total / perPage);
                document.getElementById('fileBrowserInfo').textContent =
                    'Showing ' + ((currentPage - 1) * perPage + 1) + '–' + Math.min(currentPage * perPage, total) + ' of ' + total.toLocaleString();
                document.getElementById('fileBrowserPrev').disabled = currentPage <= 1;
                document.getElementById('fileBrowserNext').disabled = currentPage >= pages;
            })
            .catch(function() {
                tbody.innerHTML = '<tr><td colspan="3" class="text-center text-danger py-4">Failed to load files</td></tr>';
            });
    }

    document.getElementById('fileBrowserTabs').addEventListener('click', function(e) {
        var link = e.target.closest('a[data-status]');
        if (!link) return;
        e.preventDefault();
        document.querySelectorAll('#fileBrowserTabs .nav-link').forEach(function(a) { a.classList.remove('active'); });
        link.classList.add('active');
        currentStatus = link.dataset.status;
        currentPage = 1;
        loadFiles();
    });

    // Sorting happens on the server, across the whole list and not just the
    // page on screen. Size starts with the largest.
    var sortHeaders = document.querySelectorAll('#fileBrowserTable th[data-sort]');
    function showSort() {
        sortHeaders.forEach(function(th) {
            var active = th.dataset.sort === currentSort;
            var icon = th.querySelector('i');
            icon.className = 'bi ms-1 ' + (!active ? 'bi-arrow-down-up text-muted' : (currentDir === 'asc' ? 'bi-sort-down-alt' : 'bi-sort-up-alt'));
            icon.style.fontSize = '0.7rem';
            icon.style.opacity = active ? '1' : '0.4';
        });
    }
    sortHeaders.forEach(function(th) {
        th.addEventListener('click', function() {
            if (currentSort === th.dataset.sort) {
                currentDir = currentDir === 'asc' ? 'desc' : 'asc';
            } else {
                currentSort = th.dataset.sort;
                currentDir = currentSort === 'size' ? 'desc' : 'asc';
            }
            currentPage = 1;
            showSort();
            loadFiles();
        });
    });
    showSort();

    document.getElementById('fileBrowserSearch').addEventListener('input', function() {
        clearTimeout(searchTimeout);
        var val = this.value;
        searchTimeout = setTimeout(function() {
            currentSearch = val;
            currentPage = 1;
            loadFiles();
        }, 300);
    });

    document.getElementById('fileBrowserPrev').addEventListener('click', function() {
        if (currentPage > 1) { currentPage--; loadFiles(); }
    });
    document.getElementById('fileBrowserNext').addEventListener('click', function() {
        currentPage++; loadFiles();
    });

    loadFiles();
})();
</script>

<?php elseif (!$clickhouseAvailable): ?>
<div class="alert alert-info">
    <i class="bi bi-info-circle me-1"></i> ClickHouse is not available. Backup file statistics require ClickHouse to be installed and running.
</div>
<?php else: ?>
<div class="alert alert-secondary">
    <i class="bi bi-info-circle me-1"></i> No file catalog data available for this archive. Run a catalog rebuild from the repository page to index file data.
</div>
<?php endif; ?>

<?php if ($hasDatabases && $dbInfo && !empty($dbInfo['databases'])): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header card-head-gradient fw-semibold">
        <i class="bi bi-database text-info me-1"></i> Database Backups
    </div>
    <div class="card-body">
        <?php foreach ($dbInfo['databases'] as $db): ?>
        <span class="badge text-bg-info me-1 mb-1"><?= htmlspecialchars($db) ?></span>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($jobInfo['directories'])): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header card-head-gradient fw-semibold">
        <i class="bi bi-folder me-1"></i> Backup Directories
    </div>
    <div class="card-body">
        <code class="small"><?= nl2br(htmlspecialchars($jobInfo['directories'])) ?></code>
    </div>
</div>
<?php endif; ?>
