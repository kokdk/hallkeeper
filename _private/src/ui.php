<?php
declare(strict_types=1);

require_once __DIR__ . '/push.php';

/** The new recovery code, shown once, with a copy button. Focus goes to it, so a screen reader starts there. */
function recovery_code_box(string $code): void { ?>
    <div class="alert alert-info ow-code" id="newcode" role="status" tabindex="-1">
        <span>Your new recovery code. It is shown only once, so save it now in a safe place. An older code no longer works.</span>
        <code><?= e($code) ?></code>
        <button type="button" class="btn btn-primary btn-sm" data-done="<?= e(t('Copied')) ?>" onclick="var b=this;navigator.clipboard.writeText(b.previousElementSibling.textContent).then(function(){b.textContent=b.dataset.done})">Copy the code</button>
    </div>
    <script>addEventListener('load', function () { var c = document.getElementById('newcode'); c.focus({ preventScroll: true }); c.scrollIntoView({ block: 'center' }); });</script>
<?php }

date_default_timezone_set('Europe/Istanbul');

// Day and month names in the chosen language (the cookie does not change during a request)
define('SHORT', array_map('t', [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']));
define('LONG', array_map('t', [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday']));
define('MONTHS', array_map('t', [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
    7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December']));

function format_date_long(string $dateStr): string {
    $t = strtotime($dateStr);
    $d = date('j', $t);
    $m = MONTHS[(int)date('n', $t)] ?? '';
    $y = date('Y', $t);
    $w = LONG[(int)date('N', $t)] ?? '';
    return lang() === 'en' ? "$w, $d $m $y" : "$d $m $y $w";
}

function rows_for_day(PDO $db, int $wd, ?string $date): array {
    // Without a date, that day of this week is used, so finished/not yet started classes and that day's events are filtered correctly
    $date = $date ?: date('Y-m-d', strtotime('this week Monday +' . ($wd - 1) . ' days'));
    $sql = "SELECT s.*, r.name AS room, (SELECT COUNT(*) FROM incidents i WHERE i.room_id = s.room_id AND i.status <> 'resolved') AS open_issues
            FROM schedule s JOIN rooms r ON r.id = s.room_id
            WHERE s.status <> 'cancelled' AND (
                (s.kind = 'weekly' AND s.weekday = :wd AND (s.start_date IS NULL OR s.start_date <= :d1) AND (s.end_date IS NULL OR s.end_date >= :d2))
                OR (s.kind = 'event' AND s.start_date <= :d3 AND COALESCE(s.end_date, s.start_date) >= :d4)
            )
            ORDER BY r.sort_no, s.start_time";
    $st = $db->prepare($sql);
    $st->execute(['wd' => $wd, 'd1' => $date, 'd2' => $date, 'd3' => $date, 'd4' => $date]);
    $rows = $st->fetchAll();

    // Apply one-day exceptions (new place/time / cancelled)
    $overrides = get_schedule_overrides_for_date($db, $date);
    foreach ($rows as &$r) {
        $r = apply_schedule_override($r, $overrides[(int)$r['id']] ?? null);
        $r['view_date'] = $date;
    }
    unset($r);

    return $rows;
}

/**
 * Fetches upcoming special events and announcements
 */
function upcoming_events(PDO $db, int $limit = 5): array {
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT s.*, r.name AS room FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE s.status <> 'cancelled' AND s.kind = 'event' AND COALESCE(s.end_date, s.start_date) >= :today ORDER BY s.start_date ASC, s.start_time ASC LIMIT :limit");
    $st->bindValue(':today', $today);
    $st->bindValue(':limit', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

// Site icon 20-G: mask + three eighth-note pairs + sparkle. The animation is in style.css (.brand-icon). No ids in the SVG, so two copies on a page do not clash.
function brand_icon_svg(): string {
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><g transform="translate(4.2 8.2) scale(.65)"><path d="M5 4h14v7a7 7 0 0 1-14 0zM9 9h.01M15 9h.01M9 13c1.5 1.5 4.5 1.5 6 0"/></g><g transform="translate(1.4 6.2) rotate(-12) scale(0.5)"><g class="bob" style="animation-delay:-0.0s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc" style="animation-delay:-0.0s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><g transform="translate(9.4 0.8) rotate(0) scale(0.5)"><g class="bob" style="animation-delay:-1.3s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc gr" style="animation-delay:-2.7s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><g transform="translate(17.6 4.4) rotate(10) scale(0.5)"><g class="bob" style="animation-delay:-2.6s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc" style="animation-delay:-5.4s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><circle class="sp" cx="6.6" cy="2.6" r="0.45" fill="#fff" stroke="none" style="animation-delay:-0s"/><circle class="sp" cx="16" cy="1.6" r="0.4" fill="#fff" stroke="none" style="animation-delay:-1.4s"/><circle class="sp" cx="2.4" cy="13.6" r="0.4" fill="#fff" stroke="none" style="animation-delay:-2.2s"/><circle class="sp" cx="21.4" cy="12.6" r="0.45" fill="#fff" stroke="none" style="animation-delay:-0.8s"/><circle class="sp" cx="12.4" cy="7.4" r="0.35" fill="#fff" stroke="none" style="animation-delay:-1.8s"/></g></svg>';
}

/**
 * Shows only the domain in the address bar: once the page loads, the address becomes "/".
 * The real address is kept in the history entry; reload and the back button return to the same page.
 * Relative links and forms resolve against the real address (no <base>, because the CSP sets base-uri 'none').
 */
function clean_url_js(): string {
    return <<<'JS'
<script>
(function () {
    var h = window.history, s = h.state, p = location.pathname;
    if (!h.replaceState) return;
    if (p === '/' && s && typeof s.u === 'string' && s.u.charAt(0) === '/' && s.u.charAt(1) !== '/' && s.u !== '/' && s.u !== '/index.php') {
        location.replace(s.u); return;
    }
    if (p === '/' && !location.search) return;
    var orig = location.href, u = p + location.search + location.hash;
    function abs(x) { try { return new URL(x || orig, orig).href; } catch (_) { return orig; } }
    addEventListener('load', function () {
        document.querySelectorAll('form').forEach(function (f) { f.setAttribute('action', abs(f.getAttribute('action'))); });
        document.querySelectorAll('a[href]').forEach(function (a) { var r = a.getAttribute('href'); if (r.charAt(0) !== '#') a.setAttribute('href', abs(r)); });
        document.addEventListener('submit', function (e) { var f = e.target; f.setAttribute('action', abs(f.getAttribute('action'))); }, true);
        document.addEventListener('click', function (e) { var a = e.target.closest && e.target.closest('a[href]'); if (a && a.getAttribute('href').charAt(0) !== '#') a.setAttribute('href', abs(a.getAttribute('href'))); }, true);
        h.replaceState({u: u}, '', '/');
    });
})();
</script>
JS;
}

function page_head(string $title, string $activeTab = '', int $conflictCount = 0): void {
    $GLOBALS['activeTab'] = $activeTab;
    $in = isset($_SESSION['uid']);
    $role = $_SESSION['role'] ?? '';
    $isAdmin = ($role === 'admin');
    $uname = $_SESSION['username'] ?? ($_SESSION['email'] ?? t('User'));
    $unreadCount = $in ? unread_notifications((int)$_SESSION['uid']) : 0;
    // Without permission a section is not shown at all (no lock or grey item); visitors see only the ticked modules
    $canProg = can('program', 'view');
    $canInc = can('incidents', 'view');
    $canRep = $in && can('reports', 'view');
    $canProgEdit = $in && (can('program', 'add') || can('program', 'edit'));
    // With an unread incident alert the bell goes to the incidents page, otherwise to reports (whichever the user may see)
    $bellHref = ($canInc && $in && unread_notifications((int)$_SESSION['uid'], ['incident_alert']) > 0) ? 'incidents.php' : ($canRep ? 'reports.php' : ($canInc ? 'incidents.php' : ''));
    if ($in && unread_notifications((int)$_SESSION['uid'], ['owner_transfer']) > 0) $bellHref = 'profile.php';
    $openIncidents = ($in && $canInc) ? open_incidents_count() : 0;
    $osTheme = detect_os_theme();

    // WebDAV status dot
    $davEnabled = (get_setting('webdav_enabled') === '1');
    $davLastStatus = get_setting('webdav_last_test_status', 'unknown');
    $cssPath = dirname(__DIR__, 2) . '/style.css';
    $jsPath  = dirname(__DIR__, 2) . '/app.js';
    // Newest of style.css / app.js, so a changed app.js is not served from the phone's cache
    $vParam  = max(@filemtime($cssPath) ?: 0, @filemtime($jsPath) ?: 0) ?: '4.1';
    ?>
<!DOCTYPE html>
<html lang="<?= lang() ?>" data-os="<?= e($osTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <script>
    (function(){
        try {
            var saved = localStorage.getItem('hallkeeper_theme');
            if (!saved) {
                saved = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', saved);
        } catch(e) {}
    })();
    </script>
    <?= clean_url_js() ?>
    <title><?= e(t($title)) ?> — HallKeeper</title>
    <?= i18n_js_tag() ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="icon" type="image/svg+xml" href="favicon.svg?v=20g">
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="apple-touch-icon" href="apple-touch-icon.png">
    <meta name="theme-color" content="#4f46e5">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="HallKeeper">
    <link rel="stylesheet" href="style.css?v=<?= $vParam ?>">
    <script src="app.js?v=<?= $vParam ?>" defer></script>
</head>
<body>

<header class="app-navbar">
    <div class="nav-inner">
        <a class="nav-brand" href="index.php">
            <span class="brand-icon" aria-hidden="true"><?= brand_icon_svg() ?></span>
            <span class="brand-text">HallKeeper</span>
        </a>

        <nav class="nav-links<?= $in ? '' : ' nav-links--guest' ?>">
            <?php if ($canProg): ?>
            <a class="nav-link <?= ($activeTab === 'index' || $activeTab === 'p' || $activeTab === 'b') ? 'active' : '' ?>" href="index.php">
                Program
            </a>
            <a class="nav-link nav-desktop <?= (($_GET['v'] ?? '') === 'rooms') ? 'active' : '' ?>" href="index.php?v=rooms">Halls</a>
            <a class="nav-link nav-desktop <?= (($_GET['t'] ?? '') === 'b') ? 'active' : '' ?>" href="index.php?t=b">Today</a>
            <?php endif ?>
            <?php if ($canInc): ?>
                <a class="nav-link <?= ($activeTab === 'incidents') ? 'active' : '' ?>" href="incidents.php">
                    Faults
                    <?php if ($openIncidents > 0): ?>
                        <span class="badge badge-warn"><?= $openIncidents ?></span>
                    <?php endif ?>
                </a>
            <?php endif ?>
            <?php if (!$in && can('weekly', 'view')): ?>
                <a class="nav-link <?= ($activeTab === 'weekly') ? 'active' : '' ?>" href="weekly_reports.php" title="Weekly Reports">Weekly</a>
            <?php endif ?>

            <?php if ($in): ?>
                <?php if ($canProgEdit && ($conflictCount > 0 || $activeTab === 'c')): ?>
                    <a class="nav-link <?= ($activeTab === 'c') ? 'active' : '' ?>" href="index.php?t=c">
                        Conflicts
                        <?php if ($conflictCount > 0): ?>
                            <span class="badge badge-warn"><?= $conflictCount ?></span>
                        <?php endif ?>
                    </a>
                <?php endif ?>

                <?php if ($canProgEdit): ?>
                <a class="nav-link <?= ($activeTab === 'schedule_edit') ? 'active' : '' ?>" href="schedule_edit.php">
                    Edit Program
                </a>
                <?php endif ?>
                <?php if ($canRep): ?>
                <a class="nav-link <?= ($activeTab === 'reports') ? 'active' : '' ?>" href="reports.php">
                    Reports
                </a>
                <?php endif ?>
                <?php if (can('weekly', 'view')): ?>
                <a class="nav-link <?= ($activeTab === 'weekly') ? 'active' : '' ?>" href="weekly_reports.php" title="Weekly Reports">
                    Weekly
                </a>
                <?php endif ?>
                <?php if (can('notes', 'view') || can('zimmet', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'inventory') ? 'active' : '' ?>" href="inventory.php" title="Classroom notes and handovers">Handovers</a>
                <?php endif ?>
                <?php if (can('users', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'admin') ? 'active' : '' ?>" href="admin.php">
                        Users
                    </a>
                <?php endif ?>
                <?php if (can('webdav', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'webdav') ? 'active' : '' ?>" href="webdav_status.php" title="WebDAV Connection &amp; Status Panel">
                        WebDAV
                        <?php if ($davEnabled && $davLastStatus === 'connected'): ?>
                            <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:#188038; margin-left:3px; vertical-align:middle;" title="Connection Successful"></span>
                        <?php elseif ($davEnabled && ($davLastStatus === 'auth_failed' || $davLastStatus === 'connection_failed')): ?>
                            <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:#d93025; margin-left:3px; vertical-align:middle;" title="Connection Error"></span>
                        <?php endif ?>
                    </a>
                <?php endif ?>
                <?php if (can('audit', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'activity') ? 'active' : '' ?>" href="activity_log.php">
                        Audit Log
                    </a>
                <?php endif ?>
            <?php endif ?>
        </nav>

        <div class="nav-actions">
            <!-- Theme toggle -->
            <button class="theme-toggle-btn" id="themeToggle" type="button" aria-label="Switch to light or dark theme" title="Light / dark theme">
                <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg><svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
            </button>

            <?php if ($in): ?>
                <!-- Notification bell -->
                <?php if ($bellHref !== ''): ?>
                <a class="notif-bell-btn <?= ($unreadCount > 0) ? 'has-unread' : '' ?>" href="<?= $bellHref ?>" title="Notifications">
                    🔔
                    <?php if ($unreadCount > 0): ?>
                        <span class="notif-badge"><?= $unreadCount ?></span>
                    <?php endif ?>
                </a>
                <?php endif ?>

                <!-- User menu -->
                <div class="user-dropdown-wrapper">
                    <button class="avatar-btn" id="avatarBtn" type="button" aria-expanded="false">
                        <span class="avatar-circle"><?= mb_strtoupper(mb_substr($uname, 0, 1)) ?></span>
                        <span class="avatar-name"><?= e($uname) ?></span>
                        <span class="avatar-caret">▼</span>
                    </button>
                    <div class="user-dropdown-menu" id="userMenu">
                        <a class="dropdown-header dropdown-header-link" href="profile.php" title="Profile &amp; Password">
                            <strong><?= e($uname) ?> <span aria-hidden="true">›</span></strong>
                            <span class="chip chip-sm <?= $isAdmin ? 'chip-blue' : 'chip-grey' ?>"><?= $isAdmin ? 'Administrator' : 'Editor' ?></span>
                        </a>
                        <div class="dropdown-divider"></div>
                        <?php if ($canProgEdit): ?><a class="dropdown-item" href="schedule_edit.php">📅 Class &amp; Event Management</a><?php endif ?>
                        <?php if (can_manage_rooms()): ?><a class="dropdown-item" href="rooms.php">🏛️ Hall Management (Add / Delete)</a><?php endif ?>
                        <?php if (is_room_owner()): ?><a class="dropdown-item" href="permissions.php">🔑 Permissions</a><a class="dropdown-item" href="deleted.php">🗑️ Deleted</a><?php endif ?>
                        <?php if (can('versions', 'view')): ?><a class="dropdown-item" href="versions.php">🔄 Versions<?php $nv = versions_pending(); if ($nv): ?> <span class="chip chip-sm chip-blue"><?= $nv ?> new</span><?php endif ?></a><?php endif ?>
                        <?php if (can('notes', 'view') || can('zimmet', 'view')): ?><a class="dropdown-item" href="inventory.php">🗝️ Notes and Handovers</a><?php endif ?>
                        <?php if ($canInc): ?><a class="dropdown-item" href="incidents.php">🛠️ Faults</a><?php endif ?>
                        <?php if ($canRep): ?><a class="dropdown-item" href="reports.php">📊 Reports &amp; Exports</a><?php endif ?>
                        <?php if (can('weekly', 'view')): ?><a class="dropdown-item" href="weekly_reports.php">🗓️ Weekly Reports</a><?php endif ?>
                        <?php if (can('users', 'view') || can('webdav', 'view') || can('audit', 'view')): ?>
                            <div class="dropdown-divider"></div>
                            <?php if (can('users', 'view')): ?><a class="dropdown-item" href="admin.php">👥 User Management</a><?php endif ?>
                            <?php if (can('webdav', 'view')): ?><a class="dropdown-item" href="webdav_status.php">🌐 WebDAV Status</a><?php endif ?>
                            <?php if (can('audit', 'view')): ?><a class="dropdown-item" href="activity_log.php">🛡️ Audit Log</a><?php endif ?>
                        <?php endif ?>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="logout.php" style="margin:0;">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <button type="submit" class="dropdown-item dropdown-logout">🚪 Sign Out</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a class="btn btn-google" href="login.php">Sign In</a>
            <?php endif ?>
        </div>
    </div>
</header>

<main class="main-content">
<div class="container">
<?php if ($in && can('versions', 'apply') && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'versions.php'):
    $vb = versions_busy(); $nv = versions_pending(); if ($vb !== '' || $nv): ?>
<div class="alert alert-info vr-banner">
    <span><?= $vb === 'running' ? 'A version is being applied. No other version can be approved until it finishes.' : ($vb === 'pending' ? 'The approved version is queued. The server will apply it within a few minutes.' : e(t('A new version is waiting (%s).', $nv))) ?></span>
    <a class="btn btn-primary btn-sm" href="versions.php"><?= $vb !== '' ? 'See status' : 'Apply now' ?></a>
</div>
<?php endif; endif ?>
<?php if ($in && empty($_SESSION['must_change_pw'])):
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($page !== 'profile.php' && (int)(owner_transfer()['to'] ?? 0) === (int)$_SESSION['uid']): ?>
<div class="alert alert-info vr-banner">
    <span>You were offered the ownership of this panel.</span>
    <a class="btn btn-primary btn-sm" href="profile.php#owner">See the offer</a>
</div>
<?php endif; if (push_allowed()): if ($page !== 'profile.php'): ?>
<div class="alert alert-info vr-banner" id="pushBar" hidden>
    <span>Get a phone notification when someone requests a report?</span>
    <span class="push-btns"><button type="button" class="btn btn-secondary btn-sm" id="pushBarLater">Not now</button>
    <button type="button" class="btn btn-primary btn-sm" id="pushBarOn">Turn on notifications</button></span>
</div>
<?php endif; echo push_js_tag(); endif; endif ?>
<?php
}

function page_foot(): void {
    $in = isset($_SESSION['uid']);
    $uname = $_SESSION['username'] ?? t('User');
    $userInitial = mb_strtoupper(mb_substr($uname, 0, 1));
    $activeTab = $GLOBALS['activeTab'] ?? '';
    $canProg = can('program', 'view');
    $canProgEdit = $in && can('program', 'edit');

    // Today's total of confirmed classes/events (for the green badge)
    $todayCount = 0;
    if ($canProg) try {
        $todayWd = (int)date('N');
        $todayDate = date('Y-m-d');
        $st = db()->prepare("SELECT COUNT(*) FROM schedule WHERE status <> 'cancelled' AND ((kind = 'weekly' AND weekday = ?) OR (kind = 'event' AND start_date = ?))");
        $st->execute([$todayWd, $todayDate]);
        $todayCount = (int)$st->fetchColumn();
    } catch (\Throwable $t) {}
?>
</div>
</main>

<footer class="app-footer">
    <div class="container">
        <p><?= e(trim((string)@file_get_contents(dirname(__DIR__) . '/site_owner.txt')) ?: 'HallKeeper') ?> — Hall Management and Event Tracking Panel — <a href="https://github.com/kokdk/hallkeeper" target="_blank" rel="noopener">AGPL-3.0, source code</a> <?= lang_switcher() ?></p>
        <!-- Invisible honeypot (only bots click it) -->
        <a href="trap_bot.php" style="display:none !important; opacity:0; pointer-events:none; position:absolute; left:-9999px;" rel="nofollow" aria-hidden="true" tabindex="-1">Sitemap Archive Index</a>
    </div>
</footer>

<!-- ── Floating glass dock (bottom menu) ── -->
<div class="apple-dock-wrapper">
    <nav class="apple-dock" aria-label="Quick Access Menu">
        <?php if ($canProg): ?>
        <!-- 1. Calendar -->
        <a href="index.php" class="dock-btn <?= (!isset($_GET['v']) && !isset($_GET['q']) && ($activeTab === 'index' || $activeTab === 'p')) ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            </div>
            <span class="dock-text">Calendar</span>
        </a>

        <!-- 2. Halls -->
        <a href="index.php?v=rooms" class="dock-btn <?= (($_GET['v'] ?? '') === 'rooms') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18M3 7v14M21 7v14M6 7V3h12v4M10 11v6M14 11v6"></path></svg>
            </div>
            <span class="dock-text">Halls</span>
        </a>

        <!-- 3. Search -->
        <a href="index.php?v=search" class="dock-btn <?= (isset($_GET['q']) || ($_GET['v'] ?? '') === 'search') ? 'active' : '' ?>" id="dockSearchBtn">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            </div>
            <span class="dock-text">Search</span>
        </a>

        <!-- 4. Today (with the green badge) -->
        <a href="index.php?t=b" class="dock-btn <?= (($_GET['t'] ?? '') === 'b') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
                <?php if ($todayCount > 0): ?>
                    <span class="dock-badge" title="<?= $todayCount ?> classes/events today"><?= $todayCount ?></span>
                <?php endif ?>
            </div>
            <span class="dock-text">Today</span>
        </a>
        <?php endif ?>
        <?php if (!$in && can('incidents', 'view')): ?>
        <a href="incidents.php" class="dock-btn <?= ($activeTab === 'incidents') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"></path></svg>
            </div>
            <span class="dock-text">Faults</span>
        </a>
        <?php endif ?>
        <?php if (!$in && can('weekly', 'view')): ?>
        <a href="weekly_reports.php" class="dock-btn <?= ($activeTab === 'weekly') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
            </div>
            <span class="dock-text">Weekly</span>
        </a>
        <?php endif ?>

        <!-- 5. You / My account / Sign in (with the round avatar) -->
        <?php if ($in): ?>
            <a href="profile.php" class="dock-btn <?= ($activeTab === 'profile') ? 'active' : '' ?>">
                <div class="dock-icon-box dock-avatar-box">
                    <span class="dock-avatar-circle"><?= $userInitial ?></span>
                    <span class="dock-dot-online" title="Online"></span>
                </div>
                <span class="dock-text">You</span>
            </a>
        <?php else: ?>
            <a href="login.php" class="dock-btn">
                <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                </div>
                <span class="dock-text">Sign in</span>
            </a>
        <?php endif ?>
    </nav>
</div>

<!-- ── Card detail dialog ── -->
<div class="modal-backdrop" id="cardDetailModal" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true">
        <div class="modal-header">
            <h3 class="modal-title" id="mDetailTitle">Event Details</h3>
            <div style="display:flex; align-items:center; gap:8px;">
                <?php if ($canProgEdit): ?>
                    <a href="#" id="mDetailHeaderEdit" class="modal-pencil-btn" title="Edit this program" aria-label="Edit">✏️</a>
                <?php endif ?>
                <button class="modal-close-btn" type="button" id="closeDetailModal" aria-label="Close">&times;</button>
            </div>
        </div>
        <div class="modal-body" id="mDetailBody">
            <div class="detail-row"><span class="detail-label">Hall / Classroom:</span> <strong id="mDetailRoom">-</strong></div>
            <div class="detail-row"><span class="detail-label">Time:</span> <strong id="mDetailTime">-</strong></div>
            <div class="detail-row"><span class="detail-label">Instructor:</span> <span id="mDetailInstructor">-</span></div>
            <div class="detail-row"><span class="detail-label">Program Type:</span> <span id="mDetailKind">-</span></div>
            <div class="detail-row" id="mDateRangeRow"><span class="detail-label">Validity:</span> <span id="mDetailDates">-</span></div>
            <div class="detail-row"><span class="detail-label">Status:</span> <span id="mDetailStatus">-</span></div>
            <?php if ($in && can('incidents', 'view')): ?>
                <div class="detail-row" id="mDetailIssueRow" style="display:none;">
                    <span class="detail-label">Faults in the Hall:</span>
                    <span class="chip chip-red chip-sm" id="mDetailIssue">-</span>
                </div>
            <?php endif ?>
            <div class="detail-row note-box" id="mDetailNoteRow">
                <span class="detail-label">Description / Note:</span>
                <p id="mDetailNote" class="detail-note">-</p>
            </div>
        </div>
        <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <div>
                <?php if ($canProgEdit): ?>
                    <button type="button" class="btn btn-secondary btn-sm" id="mDetailBtnTemp">🔄 Temporary Change</button>
                <?php endif ?>
            </div>
            <div style="display:flex; gap:8px;">
                <?php if ($canProgEdit): ?>
                    <a href="#" class="btn btn-primary btn-sm" id="mDetailBtnEdit">✏️ Edit</a>
                <?php endif ?>
                <button type="button" class="btn btn-secondary btn-sm" id="btnDetailClose">Close</button>
            </div>
        </div>
    </div>
</div>

<?php if ($canProgEdit):
    $modalRooms = [];
    try {
        $modalRooms = db()->query("SELECT id, name FROM rooms ORDER BY sort_no ASC")->fetchAll();
    } catch (\Throwable $t) {}
?>
<!-- ── One-day place / time change dialog ── -->
<div class="modal-backdrop" id="tempMoveModal" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" style="max-width: 520px;">
        <div class="modal-header">
            <h3 class="modal-title">🔄 Temporary Change (One-Day Exception)</h3>
            <button class="modal-close-btn" type="button" id="closeTempModal" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="schedule_override.php" id="tempMoveForm">
            <?= csrf_field() ?>
            <input type="hidden" name="schedule_id" id="tmpScheduleId" value="">
            <input type="hidden" name="redirect_url" id="tmpRedirectUrl" value="<?= e($_SERVER['REQUEST_URI'] ?? 'index.php') ?>">
            <input type="hidden" name="action" id="tmpFormAction" value="save">
            
            <div class="modal-body" style="padding-top: 10px;">
                <div class="temp-item-preview" style="background: var(--bg-surface); padding: 12px 14px; border-radius: var(--radius-md); border: 1px solid var(--border-color); margin-bottom: 16px;">
                    <div style="font-weight: 700; font-size: 15px; color: var(--text-primary);" id="tmpPreviewTitle">-</div>
                    <div style="font-size: 13px; color: var(--text-secondary); margin-top: 4px;">
                        Current Hall: <strong id="tmpPreviewRoom">-</strong> • Time: <strong id="tmpPreviewTime">-</strong>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label class="form-label" style="font-weight: 600; margin-bottom: 6px; display: block;">Action Type:</label>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                        <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-color); background: var(--bg-card); cursor: pointer;">
                            <input type="radio" name="override_action" value="relocate" id="optRelocate" checked onchange="window.toggleTempActionFields && window.toggleTempActionFields()">
                            <span style="font-size: 13px; font-weight: 600;">🏛️ Move to Hall</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-color); background: var(--bg-card); cursor: pointer;">
                            <input type="radio" name="override_action" value="cancel" id="optCancel" onchange="window.toggleTempActionFields && window.toggleTempActionFields()">
                            <span style="font-size: 13px; font-weight: 600; color: var(--danger, #ef4444);">⚠️ Cancelled Today</span>
                        </label>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label class="form-label" for="tmpDate">Date to Apply:</label>
                    <input type="date" name="override_date" id="tmpDate" class="form-input" value="<?= date('Y-m-d') ?>" required>
                    <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 3px;">This change applies only to the selected day; the main weekly schedule stays as it is.</div>
                </div>

                <div id="tempRelocateFields">
                    <div class="form-group" style="margin-bottom: 14px;">
                        <label class="form-label" for="tmpNewRoom">Temporary New Hall:</label>
                        <select name="new_room_id" id="tmpNewRoom" class="form-input">
                            <?php foreach ($modalRooms as $rItem): ?>
                                <option value="<?= (int)$rItem['id'] ?>"><?= e($rItem['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px;">
                        <div class="form-group">
                            <label class="form-label" for="tmpStartTime">Temporary Start:</label>
                            <input type="time" name="new_start_time" id="tmpStartTime" class="form-input">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="tmpEndTime">Temporary End:</label>
                            <input type="time" name="new_end_time" id="tmpEndTime" class="form-input">
                        </div>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 6px;">
                    <label class="form-label" for="tmpReason">Reason / Note (Optional):</label>
                    <input type="text" name="reason" id="tmpReason" class="form-input" placeholder="E.g. Ventilation fault, urgent rehearsal, free slot, etc.">
                </div>
            </div>

            <div class="modal-footer" style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                <button type="button" class="btn btn-danger btn-sm" id="btnDeleteOverride" style="display: none;" onclick="window.deleteActiveOverride && window.deleteActiveOverride()">Back to Normal</button>
                <div style="display: flex; gap: 8px; margin-left: auto;">
                    <button type="button" class="btn btn-secondary" id="closeTempModalBtn">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnSaveOverride">Save Change</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif ?>

</body>
</html>
<?php
}

function card(array $r): string {
    $in = isset($_SESSION['uid']);
    $timeStr = $r['start_time'] ? substr($r['start_time'], 0, 5) . ' – ' . ($r['end_time'] ? substr($r['end_time'], 0, 5) : '…') : t('Time not specified');
    $isReview = ($r['status'] === 'review');
    $isCancelled = ($r['status'] === 'cancelled');
    $isTempMoved = !empty($r['is_relocated_today']);
    $isTempCancelled = !empty($r['is_cancelled_today']);
    // Privacy rule: a hall's incidents are NEVER shown to people who are not signed in
    $hasIssues = $in && can('incidents', 'view') && !empty($r['open_issues']) && (int)$r['open_issues'] > 0;
    
    $statusClass = ($isCancelled || $isTempCancelled) ? 'card-cancelled' : ($isReview ? 'card-review' : '');
    $statusText = $isTempCancelled ? t('Cancelled Today: %s', (string)($r['override_reason'] ?? '')) : t($isCancelled ? 'Cancelled' : ($isReview ? 'Awaiting Confirmation' : ($isTempMoved ? 'Temporarily Moved' : 'Approved')));
    
    $kindText = t(($r['kind'] === 'weekly') ? 'Regular Weekly Program' : 'Special Event / Booking');
    $weekdayName = (!empty($r['weekday']) && isset(LONG[$r['weekday']])) ? LONG[$r['weekday']] : '';
    
    $dateRange = '';
    if (!empty($r['start_date']) || !empty($r['end_date'])) {
        $s = !empty($r['start_date']) ? date('d.m.Y', strtotime($r['start_date'])) : t('From the start');
        $e = !empty($r['end_date']) ? date('d.m.Y', strtotime($r['end_date'])) : t('No end date');
        $dateRange = "$s — $e";
    } elseif ($r['kind'] === 'weekly') {
        $dateRange = t('Every %s (Ongoing)', $weekdayName);
    }

    $roomId = (int)($r['room_id'] ?? 1);
    $instructorName = !empty($r['instructor']) ? trim((string)$r['instructor']) : '';
    $sTimeSimple = substr($r['start_time'] ?? '', 0, 5);
    $eTimeSimple = substr($r['end_time'] ?? '', 0, 5);
    $hasOverride = ($isTempMoved || $isTempCancelled) ? '1' : '0';
    $overrideAction = $isTempCancelled ? 'cancel' : ($isTempMoved ? 'relocate' : '');
    $viewDate = $r['view_date'] ?? '';
    $overrideReason = $r['override_reason'] ?? '';

    $out = '<div class="event-card ' . $statusClass . '" tabindex="0" role="button" aria-haspopup="dialog" '
         . 'data-id="' . (int)$r['id'] . '" '
         . 'data-title="' . e($r['title']) . '" '
         . 'data-room-id="' . $roomId . '" '
         . 'data-room="' . e($r['room']) . '" '
         . 'data-time="' . e($timeStr) . '" '
         . 'data-start-time="' . e($sTimeSimple) . '" '
         . 'data-end-time="' . e($eTimeSimple) . '" '
         . 'data-instructor="' . e($instructorName ?: t('Not specified')) . '" '
         . 'data-status="' . e($statusText) . '" '
         . 'data-kind="' . e($kindText) . '" '
         . 'data-dates="' . e($dateRange ?: t('Not specified')) . '" '
         . 'data-issue="' . ($hasIssues ? ((int)$r['open_issues'] . ' active fault reports') : '') . '" '
         . 'data-has-override="' . $hasOverride . '" '
         . 'data-override-action="' . e($overrideAction) . '" '
         . 'data-override-reason="' . e($overrideReason) . '" '
         . 'data-view-date="' . e($viewDate) . '" '
         . 'data-note="' . e($r['note'] ?? '') . '">';
    
    // Top bar: clickable hall badge + exception badges
    $out .= '<div class="card-top">';
    $out .= '  <a href="index.php?v=rooms&amp;room=' . $roomId . '" class="room-pill" title="See the free/busy hours of this hall" onclick="event.stopPropagation();">' . e($r['room']) . '</a>';
    $out .= '  <div class="card-status-chips">';
    if ($hasIssues) {
        $out .= '    <span class="chip chip-red chip-sm">Faults (' . (int)$r['open_issues'] . ')</span>';
    }
    if ($isTempMoved) {
        $out .= '    <span class="chip chip-purple chip-sm" title="Previous hall: ' . e($r['original_room_name'] ?? '') . '">🔄 Moved</span>';
    } elseif ($isTempCancelled) {
        $out .= '    <span class="chip chip-yellow chip-sm" title="' . e($r['override_reason'] ?? '') . '">⚠️ Cancelled Today</span>';
    } elseif ($isReview) {
        $out .= '    <span class="chip chip-yellow chip-sm">Awaiting Confirmation</span>';
    } elseif ($isCancelled) {
        $out .= '    <span class="chip chip-red chip-sm">Cancelled</span>';
    }
    $out .= '  </div>';
    $out .= '</div>';

    // Class / event title
    $out .= '<h3 class="card-title">' . e($r['title']) . '</h3>';
    // Teacher's name in a muted tone under the title; a tap opens all of the teacher's classes
    if ($instructorName !== '') {
        $out .= '<a href="index.php?q=' . urlencode($instructorName) . '" class="card-instructor-sub" title="List all of this instructor&#039;s classes" onclick="event.stopPropagation();">' . e($instructorName) . '</a>';
    }
    $out .= '<div class="card-meta-row"><span class="card-time-pill">' . e($timeStr) . '</span></div>';

    if ($isTempMoved) {
        $out .= '<div style="font-size: 12px; color: var(--purple-accent, #8b5cf6); margin-top: 4px; font-weight: 500;">'
              . (!empty($r['original_room_name']) ? ('🔄 Temporary Place: ' . e($r['original_room_name']) . ' → ' . e($r['room'])) : '🔄 Time change for today') 
              . (!empty($r['override_reason']) ? (' (' . e($r['override_reason']) . ')') : '')
              . '</div>';
    }

    // Thin bottom line (type and detail arrow + one-day change + edit)
    $out .= '<div class="card-footer-mini">';
    $out .= '  <span class="card-kind-badge">' . ($r['kind'] === 'weekly' ? 'Weekly Schedule' : 'Special Event') . '</span>';
    $out .= '  <div style="display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;">';
    if ($in && can('program', 'edit')) {
        $out .= '    <button type="button" class="card-temp-btn" onclick="event.stopPropagation(); openTempModal(' . (int)$r['id'] . ', ' . htmlspecialchars(json_encode($r['title']), ENT_QUOTES) . ', ' . $roomId . ', ' . htmlspecialchars(json_encode($r['room']), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($sTimeSimple), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($eTimeSimple), ENT_QUOTES) . ', ' . ($hasOverride === '1' ? 'true' : 'false') . ', ' . htmlspecialchars(json_encode($overrideReason), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($overrideAction), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($viewDate), ENT_QUOTES) . ');" title="Change the place or time for one day">🔄 Temporary Change</button>';
        $out .= '    <a href="schedule_edit.php?edit=' . (int)$r['id'] . '" class="card-edit-btn" onclick="event.stopPropagation();" title="Edit or delete this record">✏️ Edit</a>';
    }
    $out .= '    <span class="card-arrow">View →</span>';
    $out .= '  </div>';
    $out .= '</div>';

    $out .= '</div>';

    return $out;
}
