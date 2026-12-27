<!DOCTYPE html>
<html lang="en" data-bs-theme="<?= htmlspecialchars($_SESSION['theme'] ?? 'dark') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? 'Dashboard') ?> - Borg Backup Server</title>
    <!-- Self-hosted assets (no CDN). A self-hosted backup server must work in
         airgapped / firewalled networks; loading Bootstrap & fonts from a CDN
         meant the UI (buttons, dropdowns, modals) silently broke when the CDN
         was unreachable or slow, since the blocking bootstrap script stalls the
         whole page (#320). Served from /public/assets, shipped in the image. -->
    <link href="/assets/inter/inter.css" rel="stylesheet">
    <link href="/assets/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/bootstrap-icons/bootstrap-icons.min.css" rel="stylesheet">
    <link href="/css/style.css?v=<?= filemtime(__DIR__ . '/../../../public/css/style.css') ?>" rel="stylesheet">
    <!-- bootstrap.bundle here (head, blocking) instead of at body-end so view
         inline scripts that reference `bootstrap` (Tooltip, Collapse) don't
         race against the loader. Without this, the first uncached page load
         on tabs with inline bootstrap calls intermittently throws
         "bootstrap is not defined" and the page renders in a broken state.
         Now local, so it loads instantly and reliably. -->
    <script src="/assets/bootstrap/bootstrap.bundle.min.js"></script>
    <script src="/js/app-utils.js?v=<?= filemtime(__DIR__ . '/../../../public/js/app-utils.js') ?>"></script>
    <link rel="manifest" href="/manifest.json">
    <!-- Favicons + apple-touch-icon. Served by BrandingController, which
         resizes a single uploaded source (or the bundled mascot default)
         to whatever size the browser asks for. The legacy /favicon.ico
         at the public root still catches old auto-requests. -->
    <link rel="icon" type="image/png" sizes="16x16" href="/branding/icon/16">
    <link rel="icon" type="image/png" sizes="32x32" href="/branding/icon/32">
    <link rel="icon" type="image/png" sizes="96x96" href="/branding/icon/96">
    <link rel="shortcut icon" href="/favicon.ico">
    <link rel="apple-touch-icon" sizes="180x180" href="/branding/icon/180">
    <meta name="theme-color" content="#101417">
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    <script>
    // Escape text for HTML built in JS (innerHTML, attributes). Use it for
    // anything a client agent reported: agents are untrusted, and their
    // output, file names and host details can carry markup.
    window.bbsEsc = function (s) {
        return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    };
    </script>
</head>
<body>
    <!-- Top bar -->
    <nav class="navbar navbar-expand navbar-dark topbar p-0">
        <div class="container-fluid p-0">
            <button class="btn btn-link text-white d-md-none px-3 border-0 topbar-burger" type="button"
                    data-bs-toggle="offcanvas" data-bs-target="#mobileNav" aria-controls="mobileNav" aria-label="Menu">
                <i class="bi bi-list" style="font-size:1.5rem;"></i>
            </button>
            <a href="/" class="navbar-brand d-flex align-items-center justify-content-center m-0 p-0 topbar-logo overflow-hidden">
                <?php
                    $brandIcon = \BBS\Core\Database::getInstance()->fetchOne("SELECT `value` FROM settings WHERE `key` = 'branding_icon'");
                    if (!empty($brandIcon['value'])):
                ?>
                <img src="data:image/png;base64,<?= $brandIcon['value'] ?>" alt="Logo" class="topbar-brand-logo">
                <?php else: ?>
                <img src="/images/bbs-logo-mascot.png" alt="BBS" class="topbar-mascot">
                <?php endif; ?>
            </a>
            <?php
            $navIcons = [
                'Dashboard' => 'bi-speedometer2', 'Clients' => 'bi-display',
                'Queue' => 'bi-clock-history', 'Schedules' => 'bi-calendar-week',
                'Log' => 'bi-journal-text', 'Storage' => 'bi-hdd-stack',
                'Settings' => 'bi-gear', 'Users' => 'bi-people',
                'User Management' => 'bi-people',
                'Notifications' => 'bi-bell', 'Profile' => 'bi-person',
            ];
            $navIcon = $navIcons[$pageTitle ?? ''] ?? '';
            $badge = $pageTitleBadge ?? '';
            ?>
            <span class="navbar-text fw-semibold ms-3 d-none d-sm-inline" style="font-size:1.125rem;color:rgba(255,255,255,0.75);">
                <?php if ($navIcon): ?><i class="bi <?= $navIcon ?> me-2"></i><?php endif; ?>
                <?= htmlspecialchars($pageTitle ?? '') ?>
                <?php if ($badge): ?><span class="badge bg-primary bg-opacity-25 text-primary ms-2" style="font-size:0.55rem;vertical-align:middle;"><?= htmlspecialchars($badge) ?></span><?php endif; ?>
            </span>
            <span class="navbar-text fw-semibold ms-2 d-sm-none" style="font-size:1rem;color:rgba(255,255,255,0.75);">
                <?php if ($navIcon): ?><i class="bi <?= $navIcon ?> me-1"></i><?php endif; ?>
                <?= htmlspecialchars($pageTitle ?? '') ?>
            </span>
            <div class="d-flex align-items-center ms-auto me-2 me-md-3">
                <?php
                $notifCount = $notifCount ?? (new \BBS\Services\NotificationService())->unreadCount($_SESSION['user_id'] ?? null);
                ?>
                <a href="/notifications" class="btn btn-link position-relative me-2 me-md-3 text-white p-1">
                    <i class="bi bi-bell fs-5"></i>
                    <?php if ($notifCount > 0): ?>
                    <span class="position-absolute badge rounded-pill bg-danger" style="top: 0; right: -4px; font-size: 0.6em;">
                        <?= $notifCount ?>
                    </span>
                    <?php endif; ?>
                </a>
                <?php
                $isAdmin = (($_SESSION['user_role'] ?? '') === 'admin');
                $updateService = new \BBS\Services\UpdateService();
                $upgradeAvailable = $isAdmin ? $updateService->isUpdateAvailable() : false;
                // Server updates take precedence over agent updates in this menu,
                // so the agent count is only needed when there's no server update.
                $agentUpgradeCount = ($isAdmin && !$upgradeAvailable)
                    ? $updateService->countOutdatedAgents()
                    : 0;
                if ($upgradeAvailable): ?>
                <a href="/settings?tab=updates" class="badge bg-warning text-dark text-decoration-none me-2 me-md-3 py-2 px-2 d-none d-sm-inline-block">
                    <i class="bi bi-cloud-arrow-down me-1"></i> Upgrade
                </a>
                <?php elseif ($agentUpgradeCount > 0): ?>
                <a href="/settings?tab=updates" class="badge text-bg-primary text-decoration-none me-2 me-md-3 py-2 px-2 d-none d-sm-inline-block">
                    <i class="bi bi-box-seam me-1"></i> Upgrade Agents
                </a>
                <?php endif; ?>
                <?php
                $maintenanceMode = \BBS\Core\Database::getInstance()->fetchOne("SELECT `value` FROM settings WHERE `key` = 'maintenance_mode'");
                if (($maintenanceMode['value'] ?? '0') === '1'): ?>
                <a href="/settings" class="badge bg-warning text-dark text-decoration-none me-2 me-md-3 py-2 px-2">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i> Maintenance Mode: On
                </a>
                <?php endif; ?>
                <div class="dropdown">
                    <a class="btn btn-link text-white dropdown-toggle text-decoration-none p-1" href="#" role="button" data-bs-toggle="dropdown" style="font-size:0.875rem;">
                        <i class="bi bi-person-circle"></i>
                        <span class="d-none d-md-inline ms-1"><?= htmlspecialchars($_SESSION['username'] ?? 'User') ?></span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><span class="dropdown-item-text text-muted small"><?= ucfirst($_SESSION['user_role'] ?? 'user') ?></span></li>
                        <li><a class="dropdown-item" href="/notifications"><i class="bi bi-bell me-1"></i> Notifications<?php if ($notifCount > 0): ?> <span class="badge bg-danger"><?= $notifCount ?></span><?php endif; ?></a></li>
                        <?php if ($upgradeAvailable ?? false): ?>
                        <li><a class="dropdown-item" href="/settings?tab=updates"><i class="bi bi-cloud-arrow-down me-1"></i> Upgrade Available</a></li>
                        <?php elseif (($agentUpgradeCount ?? 0) > 0): ?>
                        <li><a class="dropdown-item" href="/settings?tab=updates"><i class="bi bi-box-seam me-1"></i> Upgrade Agents (<?= $agentUpgradeCount ?>)</a></li>
                        <?php endif; ?>
                        <li><a class="dropdown-item" href="/profile"><i class="bi bi-person me-1"></i> Profile</a></li>
                        <li><a class="dropdown-item" href="/settings"><i class="bi bi-gear me-1"></i> Settings</a></li>
                        <li>
                            <a class="dropdown-item" href="#" onclick="toggleTheme(); return false;">
                                <i class="bi bi-moon me-1" id="themeIcon"></i> <span id="themeLabel">Dark Mode</span>
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="/logout"><i class="bi bi-box-arrow-right me-1"></i> Logout</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </nav>

    <div class="d-flex">
        <!-- Sidebar (desktop only) -->
        <nav id="sidebar" class="sidebar d-none d-md-flex flex-column flex-shrink-0 text-white">
            <?php
            $pt = $pageTitle ?? '';
            $isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
            // Which settings page is showing, so the matching child highlights
            // and the group starts open on the page you are already on.
            $settingsTab = $_GET['tab'] ?? 'general';
            $onSettings = $pt === 'Settings';

            // Reads the cached latest_version the update checker already
            // stores — no network call on a page render.
            $sidebarUpdateService = new \BBS\Services\UpdateService();
            $sidebarUpdateAvailable = $sidebarUpdateService->isUpdateAvailable();

            $settingsPages = \BBS\Services\SettingsNav::pages();
            ?>
            <ul class="nav flex-column mb-auto">
                <li class="nav-item">
                    <a href="/" class="nav-link sidebar-link <?= $pt === 'Dashboard' ? 'active' : '' ?>">
                        <i class="bi bi-speedometer2"></i><span class="sidebar-label">Dashboard</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/clients" class="nav-link sidebar-link <?= $pt === 'Clients' ? 'active' : '' ?>">
                        <i class="bi bi-display"></i><span class="sidebar-label">Clients</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/queue" class="nav-link sidebar-link <?= $pt === 'Queue' ? 'active' : '' ?>">
                        <i class="bi bi-clock-history"></i><span class="sidebar-label">Queue</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a href="/schedules" class="nav-link sidebar-link <?= $pt === 'Schedules' ? 'active' : '' ?>">
                        <i class="bi bi-calendar-week"></i><span class="sidebar-label">Schedules</span>
                    </a>
                </li>
                <?php if ($isAdmin && !\BBS\Core\Config::isHosted()): ?>
                <li class="nav-item">
                    <a href="/storage-locations" class="nav-link sidebar-link <?= $pt === 'Storage' ? 'active' : '' ?>">
                        <i class="bi bi-hdd-stack"></i><span class="sidebar-label">Storage</span>
                    </a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a href="/log" class="nav-link sidebar-link <?= $pt === 'Log' ? 'active' : '' ?>">
                        <i class="bi bi-journal-text"></i><span class="sidebar-label">Log</span>
                    </a>
                </li>

                <?php if ($isAdmin): ?>
                <li class="nav-item">
                    <div class="sidebar-section">Management</div>
                </li>
                <li class="nav-item">
                    <a href="/users" class="nav-link sidebar-link <?= str_contains($pt, 'User') ? 'active' : '' ?>">
                        <i class="bi bi-people"></i><span class="sidebar-label">Users</span>
                    </a>
                </li>

                <li class="nav-item">
                    <button class="nav-link sidebar-link sidebar-group-toggle <?= $onSettings ? 'active' : '' ?>"
                            type="button" data-bs-toggle="collapse" data-bs-target="#sidebarSettings"
                            aria-expanded="<?= $onSettings ? 'true' : 'false' ?>" aria-controls="sidebarSettings">
                        <i class="bi bi-sliders"></i><span class="sidebar-label">Settings</span>
                        <i class="bi bi-chevron-up sidebar-group-caret"></i>
                    </button>
                    <div class="collapse <?= $onSettings ? 'show' : '' ?>" id="sidebarSettings">
                        <ul class="sidebar-sub">
                            <?php foreach ($settingsPages as $sp): ?>
                            <li>
                                <a href="/settings?tab=<?= $sp['tab'] ?>"
                                   class="nav-link sidebar-link <?= ($onSettings && $settingsTab === $sp['tab']) ? 'active' : '' ?>">
                                    <i class="bi <?= $sp['icon'] ?>"></i><span class="sidebar-label"><?= htmlspecialchars($sp['label']) ?></span>
                                    <?php if ($sp['tab'] === 'updates' && !empty($sidebarUpdateAvailable)): ?>
                                        <span class="badge bg-warning text-dark ms-1" style="font-size:.6rem;">New</span>
                                    <?php endif; ?>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </li>
                <?php endif; ?>
            </ul>
            <?php
                $bbsVersionForSidebar = $sidebarUpdateService->getCurrentVersion();
            ?>
            <div class="text-center pb-2">
                <span class="badge rounded-pill sidebar-version-pill">
                    v<?= htmlspecialchars($bbsVersionForSidebar) ?>
                </span>
            </div>
            <div class="border-top p-2">
                <a href="/logout" class="nav-link sidebar-link">
                    <i class="bi bi-box-arrow-left"></i><span class="sidebar-label">Logout</span>
                </a>
            </div>
        </nav>

        <!-- Main content -->
        <div class="flex-grow-1 main-content">

            <?php $flash = $flash ?? $this->getFlash(); ?>

            <?php
            // Locked repositories this user can see: their backups are off
            [$lockedWhere, $lockedParams] = $this->getAgentWhereClause('a');
            $lockedRepos = \BBS\Core\Database::getInstance()->fetchAll(
                "SELECT r.id, r.name, r.agent_id, a.name AS agent_name FROM repositories r
                 JOIN agents a ON a.id = r.agent_id
                 WHERE r.locked_at IS NOT NULL AND {$lockedWhere} ORDER BY r.locked_at DESC", $lockedParams
            );
            if ($lockedRepos): ?>
            <div class="alert alert-danger rounded-0 border-0 mb-0 py-2 small" role="alert">
                <i class="bi bi-lock-fill me-1"></i><?= count($lockedRepos) === 1 ? 'A repository is locked and is not being backed up:' : count($lockedRepos) . ' repositories are locked and are not being backed up:' ?>
                <?php foreach (array_slice($lockedRepos, 0, 5) as $i => $lr): ?><?= $i ? ', ' : '' ?><a href="/clients/<?= $lr['agent_id'] ?>/repo/<?= $lr['id'] ?>" class="alert-link"><?= htmlspecialchars($lr['name']) ?></a> on <?= htmlspecialchars($lr['agent_name']) ?><?php endforeach; ?><?= count($lockedRepos) > 5 ? ' and more' : '' ?>.
            </div>
            <?php endif; ?>

            <!-- Page content -->
            <div class="page-canvas">
                <?php require $viewPath . $template . '.php'; ?>
            </div>
        </div>
    </div>

    <!-- Mobile navigation drawer.
         One menu with everything the desktop sidebar has, rather than five
         bottom-bar slots and a "More" sheet holding whatever didn't fit. -->
    <div class="offcanvas offcanvas-start mobile-nav-drawer" tabindex="-1" id="mobileNav" aria-labelledby="mobileNavLabel">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title" id="mobileNavLabel">Menu</h5>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="list-group list-group-flush">
                <a href="/" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Dashboard' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2 fs-6 me-3"></i>Dashboard
                </a>
                <a href="/clients" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Clients' ? 'active' : '' ?>">
                    <i class="bi bi-display fs-6 me-3"></i>Clients
                </a>
                <a href="/queue" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Queue' ? 'active' : '' ?>">
                    <i class="bi bi-clock-history fs-6 me-3"></i>Queue
                </a>
                <a href="/schedules" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Schedules' ? 'active' : '' ?>">
                    <i class="bi bi-calendar-week fs-6 me-3"></i>Schedules
                </a>
                <?php if ($isAdmin && !\BBS\Core\Config::isHosted()): ?>
                <a href="/storage-locations" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Storage' ? 'active' : '' ?>">
                    <i class="bi bi-hdd-stack fs-6 me-3"></i>Storage
                </a>
                <?php endif; ?>
                <a href="/log" class="list-group-item list-group-item-action d-flex align-items-center <?= $pt === 'Log' ? 'active' : '' ?>">
                    <i class="bi bi-journal-text fs-6 me-3"></i>Log
                </a>

                <?php if ($isAdmin): ?>
                <div class="mobile-nav-heading">Management</div>
                <a href="/users" class="list-group-item list-group-item-action d-flex align-items-center <?= str_contains($pt, 'User') ? 'active' : '' ?>">
                    <i class="bi bi-people fs-6 me-3"></i>Users
                </a>

                <div class="mobile-nav-heading">Settings</div>
                <?php foreach (\BBS\Services\SettingsNav::pages() as $sp): ?>
                <a href="/settings?tab=<?= $sp['tab'] ?>"
                   class="list-group-item list-group-item-action d-flex align-items-center <?= ($pt === 'Settings' && ($_GET['tab'] ?? 'general') === $sp['tab']) ? 'active' : '' ?>">
                    <i class="bi <?= $sp['icon'] ?> fs-6 me-3"></i><?= htmlspecialchars($sp['label']) ?>
                </a>
                <?php endforeach; ?>
                <?php endif; ?>

                <a href="/logout" class="list-group-item list-group-item-action d-flex align-items-center text-danger">
                    <i class="bi bi-box-arrow-right fs-6 me-3"></i>Logout
                </a>
            </div>
        </div>
    </div>

    <!-- Confirm modal -->
    <div class="modal fade" id="confirmModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-body text-center p-4">
                    <i class="bi bi-question-circle text-warning d-block mb-3" style="font-size:2.5rem;"></i>
                    <p class="mb-0 fs-6" id="confirmMessage"></p>
                </div>
                <div class="modal-footer border-0 justify-content-center pb-4 pt-0">
                    <button type="button" class="btn btn-outline-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success px-4" id="confirmOk">OK</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Toast container -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer" style="z-index:1090;"></div>

    <script>
    window.BBS_TIME_24H = <?= json_encode(($_SESSION['time_format'] ?? '12h') === '24h') ?>;
    window.BBS_TIMEZONE = <?= json_encode($_SESSION['timezone'] ?? 'America/New_York') ?>;
    window.BBS_SERVER_NOW = <?= time() ?>;
    // Job type names (#497): the type strings never change, the words do.
    window.BBS_TASK_LABELS = <?= json_encode(\BBS\Core\JobType::labels()) ?>;
    window.bbsTaskLabel = function (t) { t = String(t || ''); return window.BBS_TASK_LABELS[t] || (t.replace(/_/g, ' ').replace(/^\w/, c => c.toUpperCase())); };
    </script>
    <!-- bootstrap.bundle moved to <head> (see comment there) — no second tag here. -->
    <script>
    // Global dropdown/tooltip escape fix (issue #161 and predecessors).
    // Every dropdown menu is positioned with Popper's fixed strategy so it
    // escapes parent containers that clip it (cards with overflow:hidden,
    // table wrappers, sticky headers, and `body` itself — which is the app's
    // scroll container via overflow-y:auto, so on a short page an absolutely
    // positioned menu is cut off at the end of the content, not the viewport).
    // Tooltips get boundary:'viewport' + container:'body' via a default instance
    // so they also clear parent clipping. This replaces the per-element patches
    // we were adding case-by-case.
    //
    // NB: the strategy has to be passed through popperConfig. `strategy` is a
    // Popper option, not a Bootstrap one — there is no data-bs-strategy, so
    // setting that attribute (as this did until v2.75.0) silently did nothing
    // and every menu stayed position:absolute. That is why the plan menu lost
    // its last item once "Dry Run" made it one row taller (#390).
    (function() {
        function upgradeDropdown(el) {
            if (el.dataset.bsDropdownFixed === '1') return;
            el.dataset.bsDropdownFixed = '1';
            if (!(window.bootstrap && bootstrap.Dropdown)) return;
            // Replace any instance Bootstrap auto-created without our config.
            var existing = bootstrap.Dropdown.getInstance(el);
            if (existing) existing.dispose();
            new bootstrap.Dropdown(el, {
                popperConfig: function (defaults) {
                    return Object.assign({}, defaults, { strategy: 'fixed' });
                }
            });
        }
        function upgradeTooltip(el) {
            if (el.dataset.bsTooltipFixed === '1') return;
            el.dataset.bsTooltipFixed = '1';
            // Set container/boundary via data attributes so that any tooltip
            // instance (whether created here or later by a view-level script
            // doing `new bootstrap.Tooltip(el)`) picks up the same config.
            if (!el.hasAttribute('data-bs-container')) el.setAttribute('data-bs-container', 'body');
            if (!el.hasAttribute('data-bs-boundary')) el.setAttribute('data-bs-boundary', 'viewport');
            if (window.bootstrap && bootstrap.Tooltip && !bootstrap.Tooltip.getInstance(el)) {
                new bootstrap.Tooltip(el);
            }
        }
        function upgradeAll(root) {
            root = root || document;
            root.querySelectorAll('[data-bs-toggle="dropdown"]').forEach(upgradeDropdown);
            root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(upgradeTooltip);
        }
        function init() {
            upgradeAll();
            // Pick up dropdowns/tooltips added to the DOM later (AJAX rows, modals).
            var obs = new MutationObserver(function(muts) {
                muts.forEach(function(m) {
                    m.addedNodes.forEach(function(n) {
                        if (n.nodeType !== 1) return;
                        if (n.matches) {
                            if (n.matches('[data-bs-toggle="dropdown"]')) upgradeDropdown(n);
                            if (n.matches('[data-bs-toggle="tooltip"]')) upgradeTooltip(n);
                        }
                        if (n.querySelectorAll) upgradeAll(n);
                    });
                });
            });
            obs.observe(document.body, { childList: true, subtree: true });

            // A dropdown left open on the page floats over a modal that opens
            // afterward: the global max z-index on .dropdown-menu.show puts it
            // (and its toggle's three-dots) above the modal backdrop, so it
            // bleeds through — e.g. a plan's Actions kebab showing inside the
            // Browse Filesystem modal (#328). Close any open dropdown when a
            // modal is shown.
            // A menu inside a positioned wrapper that has its own z-index
            // (the kebab on a plan or repository card) paints inside that
            // wrapper's stacking context, so the wrappers of the cards after
            // it, at the same z-index and later in the DOM, cover the open
            // menu (#463). Lift only the open menu's wrapper above its
            // siblings and put it back when the menu closes.
            document.addEventListener('show.bs.dropdown', function(e) {
                var wrap = e.target.closest('.dropdown, .btn-group, .dropup, .dropend, .dropstart');
                if (!wrap || wrap.dataset.bbsZ !== undefined) return;
                wrap.dataset.bbsZ = wrap.style.zIndex;
                wrap.style.zIndex = '2147483647';
            });
            document.addEventListener('hidden.bs.dropdown', function(e) {
                var wrap = e.target.closest('.dropdown, .btn-group, .dropup, .dropend, .dropstart');
                if (!wrap || wrap.dataset.bbsZ === undefined) return;
                wrap.style.zIndex = wrap.dataset.bbsZ;
                delete wrap.dataset.bbsZ;
            });

            document.addEventListener('show.bs.modal', function() {
                document.querySelectorAll('[data-bs-toggle="dropdown"][aria-expanded="true"]').forEach(function(t) {
                    if (window.bootstrap && bootstrap.Dropdown) {
                        var inst = bootstrap.Dropdown.getInstance(t);
                        if (inst) inst.hide();
                    }
                });
            });
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init);
        } else {
            init();
        }
    })();
    </script>
    <script>
    function toggleTheme() {
        var html = document.documentElement;
        var newTheme = html.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        html.setAttribute('data-bs-theme', newTheme);
        localStorage.setItem('bbs-theme', newTheme);
        updateThemeUI(newTheme);
        fetch('/profile/theme', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'theme='+newTheme, credentials:'same-origin'});
    }
    function updateThemeUI(theme) {
        var icon = document.getElementById('themeIcon');
        var label = document.getElementById('themeLabel');
        if (icon) icon.className = 'bi ' + (theme === 'dark' ? 'bi-sun' : 'bi-moon') + ' me-1';
        if (label) label.textContent = theme === 'dark' ? 'Light Mode' : 'Dark Mode';
    }
    updateThemeUI(document.documentElement.getAttribute('data-bs-theme') || 'dark');
    </script>
    <script>
    function confirmAction(message, callback, options) {
        options = options || {};
        var msgEl = document.getElementById('confirmMessage');
        var okBtn = document.getElementById('confirmOk');
        var icon = document.querySelector('#confirmModal .modal-body > i');
        // Escaped: messages carry names users and agents set (GHSA-jwq4-qmhw-54mm)
        msgEl.innerHTML = bbsEsc(message).replace(/\n/g, '<br>');
        // Style the OK button based on type
        okBtn.className = 'btn px-4 btn-' + (options.btnClass || 'success');
        okBtn.textContent = options.okText || 'OK';
        // Icon
        if (options.danger) {
            icon.className = 'bi bi-exclamation-triangle-fill text-danger d-block mb-3';
        } else {
            icon.className = 'bi bi-question-circle text-warning d-block mb-3';
        }
        var modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal'));
        // Remove old listener
        var newOk = okBtn.cloneNode(true);
        okBtn.parentNode.replaceChild(newOk, okBtn);
        newOk.id = 'confirmOk';
        newOk.addEventListener('click', function() { modal.hide(); callback(); });
        modal.show();
    }
    // Global handler for data-confirm on forms and buttons
    document.addEventListener('submit', function(e) {
        var form = e.target;
        var msg = form.getAttribute('data-confirm');
        if (!msg) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        var opts = {};
        if (form.hasAttribute('data-confirm-danger')) opts = {danger:true, btnClass:'danger', okText:form.getAttribute('data-confirm-danger') || 'Delete'};
        confirmAction(msg, function() {
            form.removeAttribute('data-confirm');
            form.requestSubmit ? form.requestSubmit() : form.submit();
        }, opts);
    });
    document.addEventListener('click', function(e) {
        var btn = e.target.closest('[data-confirm]');
        if (!btn || btn.tagName === 'FORM') return;
        var msg = btn.getAttribute('data-confirm');
        e.preventDefault();
        e.stopImmediatePropagation();
        var opts = {};
        if (btn.hasAttribute('data-confirm-danger')) opts = {danger:true, btnClass:'danger', okText:btn.getAttribute('data-confirm-danger') || 'Delete'};
        var form = btn.closest('form');
        if (form) {
            confirmAction(msg, function() {
                btn.removeAttribute('data-confirm');
                form.requestSubmit ? form.requestSubmit() : form.submit();
            }, opts);
        } else {
            confirmAction(msg, function() { btn.removeAttribute('data-confirm'); btn.click(); }, opts);
        }
    });
    function showToast(message, type) {
        var iconColors = {success:'#2ecc71',danger:'#e74c3c',warning:'#f39c12',info:'#3498db'};
        var icons = {success:'bi-check-circle-fill',danger:'bi-x-circle-fill',warning:'bi-exclamation-triangle-fill',info:'bi-info-circle-fill'};
        var iconColor = iconColors[type] || iconColors.info;
        var icon = icons[type] || icons.info;
        var el = document.createElement('div');
        el.className = 'toast show';
        el.setAttribute('role', 'alert');
        el.style.cssText = 'max-width:400px;background:#2c3e50;color:#fff;box-shadow:0 8px 32px rgba(0,0,0,.3);border-radius:8px;overflow:hidden;';
        el.innerHTML = '<div class="d-flex align-items-center p-3">' +
            '<i class="bi '+icon+' me-2 flex-shrink-0" style="color:'+iconColor+';font-size:1.25rem;"></i>' +
            '<div class="small flex-grow-1" style="line-height:1.4;">'+message.replace(/</g,'&lt;')+'</div>' +
            '<button type="button" class="btn-close btn-close-white ms-2 flex-shrink-0" style="font-size:.6rem;" onclick="this.closest(\'.toast\').remove()"></button>' +
            '</div>';
        document.getElementById('toastContainer').appendChild(el);
        setTimeout(function(){ if(el.parentNode) el.style.transition='opacity .4s';el.style.opacity='0';setTimeout(function(){if(el.parentNode)el.remove();},400); }, 6000);
    }
    <?php if (!empty($_SESSION['user_id'])): ?>
    (function(){
        var lastCheck = new Date().toISOString().slice(0,19).replace('T',' ');
        var seen = {};
        setInterval(function(){
            fetch('/api/toasts?since='+encodeURIComponent(lastCheck),{credentials:'same-origin'})
                .then(function(r){return r.ok?r.json():null;})
                .then(function(data){
                    if(!data)return;
                    lastCheck=data.server_time;
                    (data.toasts||[]).forEach(function(t){
                        var key=t.type+':'+t.message;
                        if(!seen[key]){seen[key]=1;showToast(t.message,t.type);}
                    });
                    if(Object.keys(seen).length>200)seen={};
                })
                .catch(function(){});
        }, 8000);
    })();
    <?php endif; ?>
    </script>
    <?php if ($flash): ?>
    <script>document.addEventListener('DOMContentLoaded', function(){ showToast(<?= json_encode($flash['message']) ?>, <?= json_encode($flash['type']) ?>); });</script>
    <?php endif; ?>
    <?php if (isset($scripts)): ?>
        <?php foreach ($scripts as $script): ?>
        <script src="<?= $script ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if (empty($_SESSION['timezone'])): ?>
    <script>
    (function(){
        try {
            var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (tz) fetch('/profile/detect-timezone', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'timezone='+encodeURIComponent(tz)});
        } catch(e){}
    })();
    </script>
    <?php endif; ?>
    <?php
    // Docker first-run setup modal
    $showDockerSetup = false;
    if ((file_exists('/.dockerenv') || file_exists('/run/.containerenv')) && (($_SESSION['user_role'] ?? '') === 'admin')) {
        $dockerSetupRow = \BBS\Core\Database::getInstance()->fetchOne("SELECT `value` FROM settings WHERE `key` = 'docker_setup_complete'");
        $showDockerSetup = empty($dockerSetupRow['value']) || $dockerSetupRow['value'] !== '1';
    }
    if ($showDockerSetup):
        $dbSettings = \BBS\Core\Database::getInstance()->fetchAll("SELECT `key`, `value` FROM settings WHERE `key` IN ('server_host', 'ssh_port')");
        $dockerSettings = [];
        foreach ($dbSettings as $r) $dockerSettings[$r['key']] = $r['value'];
        $currentHost = $dockerSettings['server_host'] ?? 'localhost';
        $currentSshPort = $dockerSettings['ssh_port'] ?? '22';
        // Split host:port
        if (preg_match('/^(.+):(\d+)$/', $currentHost, $m)) {
            $dockerHostname = $m[1];
            $dockerWebPort = $m[2];
        } else {
            $dockerHostname = $currentHost;
            $dockerWebPort = '8080';
        }
    ?>
    <!-- Docker First-Run Setup Modal -->
    <div class="modal fade" id="dockerSetupModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold"><i class="bi bi-box-seam me-2"></i>Docker Setup</h5>
                        <p class="text-muted small mb-0 mt-1">Configure your network settings so agents can connect to this server.</p>
                    </div>
                </div>
                <form method="POST" action="/settings/docker-setup">
                    <input type="hidden" name="csrf_token" value="<?= $this->csrfToken() ?>">
                    <div class="modal-body pt-3">
                        <div class="alert alert-info small mb-3">
                            <i class="bi bi-info-circle me-1"></i>
                            Set these to match the ports you mapped when creating this Docker container.
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Server Hostname or IP</label>
                            <input type="text" class="form-control" name="hostname" value="<?= htmlspecialchars($dockerHostname !== 'localhost' ? $dockerHostname : '') ?>" placeholder="e.g. 192.168.1.50 or backup.example.com" required>
                            <div class="form-text">The address your backup clients will use to reach this server. Cannot be <code>localhost</code>.</div>
                        </div>
                        <div class="row g-3">
                            <div class="col-6">
                                <label class="form-label fw-semibold">Web Port</label>
                                <input type="number" class="form-control" name="web_port" value="<?= htmlspecialchars($dockerWebPort) ?>" min="1" max="65535">
                                <div class="form-text">Host port mapped to container port 80.</div>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-semibold">SSH Port</label>
                                <input type="number" class="form-control" name="ssh_port" value="<?= htmlspecialchars($currentSshPort) ?>" min="1" max="65535">
                                <div class="form-text">Host port mapped to container port 22.</div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="submit" class="btn btn-primary px-4"><i class="bi bi-check-lg me-1"></i> Save Settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>document.addEventListener('DOMContentLoaded', function(){ new bootstrap.Modal(document.getElementById('dockerSetupModal')).show(); });</script>
    <?php endif; ?>
    <script>
    (function(){
        if (localStorage.getItem('pwa-dismissed')) return;
        var isStandalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone;
        if (isStandalone) return;
        var isMobile = /iPhone|iPad|iPod|Android/i.test(navigator.userAgent);
        if (!isMobile) return;

        var deferredPrompt = null;
        window.addEventListener('beforeinstallprompt', function(e) {
            e.preventDefault();
            deferredPrompt = e;
            showBanner();
        });

        // iOS doesn't fire beforeinstallprompt — show banner with instructions
        if (/iPhone|iPad|iPod/i.test(navigator.userAgent) && !navigator.standalone) {
            setTimeout(showBanner, 2000);
        }

        function showBanner() {
            if (document.getElementById('pwa-banner')) return;
            var b = document.createElement('div');
            b.id = 'pwa-banner';
            b.style.cssText = 'position:fixed;bottom:0;left:0;right:0;z-index:9999;padding:12px 16px;display:flex;align-items:center;gap:12px;background:#2c3e50;color:#fff;box-shadow:0 -2px 12px rgba(0,0,0,.3);font-size:14px;';
            b.innerHTML = '<img src="/images/icon-192.png" style="width:36px;height:36px;border-radius:8px;flex-shrink:0;">' +
                '<div style="flex:1;line-height:1.3;"><strong>Borg Backup Server</strong><br><span style="font-size:12px;opacity:.8;">Add to your home screen for quick access</span></div>' +
                '<button id="pwa-install" style="background:#3498db;color:#fff;border:none;border-radius:6px;padding:6px 14px;font-size:13px;font-weight:600;white-space:nowrap;cursor:pointer;">Add</button>' +
                '<button id="pwa-close" style="background:none;border:none;color:#fff;opacity:.6;font-size:20px;padding:0 4px;cursor:pointer;line-height:1;">&times;</button>';
            document.body.appendChild(b);

            document.getElementById('pwa-close').addEventListener('click', function() {
                b.remove();
                localStorage.setItem('pwa-dismissed', '1');
            });

            document.getElementById('pwa-install').addEventListener('click', function() {
                if (deferredPrompt) {
                    deferredPrompt.prompt();
                    deferredPrompt.userChoice.then(function() { b.remove(); localStorage.setItem('pwa-dismissed', '1'); });
                } else {
                    // iOS: show instructions
                    b.querySelector('div').innerHTML = '<strong>Tap <svg style="display:inline;vertical-align:middle;width:18px;height:18px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12l7-7 7 7"/><rect x="4" y="19" width="16" height="1" rx=".5" fill="currentColor" stroke="none"/></svg> then "Add to Home Screen"</strong>';
                    document.getElementById('pwa-install').style.display = 'none';
                }
            });
        }
    })();
    </script>
</body>
</html>
