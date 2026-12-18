<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Istanbul');

// Gün ve ay adları seçili dile göre (çerez istek boyunca değişmez)
define('SHORT', lang() === 'en'
    ? [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']
    : [1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Paz']);
define('LONG', lang() === 'en'
    ? [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday']
    : [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar']);
define('MONTHS_TR', lang() === 'en'
    ? [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
       7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December']
    : [1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
       7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık']);

function format_date_tr(string $dateStr): string {
    $t = strtotime($dateStr);
    $d = date('j', $t);
    $m = MONTHS_TR[(int)date('n', $t)] ?? '';
    $y = date('Y', $t);
    $w = LONG[(int)date('N', $t)] ?? '';
    return lang() === 'en' ? "$w, $d $m $y" : "$d $m $y $w";
}

function rows_for_day(PDO $db, int $wd, ?string $date): array {
    // Tarih verilmezse bu haftanın ilgili günü kullanılır; bitmiş/başlamamış dersler ve o günün etkinlikleri doğru süzülsün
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

    // Günübirlik geçici istisnaları (yer/saat değişikliği / iptal) entegre et
    $overrides = get_schedule_overrides_for_date($db, $date);
    foreach ($rows as &$r) {
        $r = apply_schedule_override($r, $overrides[(int)$r['id']] ?? null);
        $r['view_date'] = $date;
    }
    unset($r);

    return $rows;
}

/**
 * Yaklaşan özel etkinlikleri ve duyuruları çeker
 */
function upcoming_events(PDO $db, int $limit = 5): array {
    $today = date('Y-m-d');
    $st = $db->prepare("SELECT s.*, r.name AS room FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE s.status <> 'cancelled' AND s.kind = 'event' AND COALESCE(s.end_date, s.start_date) >= :today ORDER BY s.start_date ASC, s.start_time ASC LIMIT :limit");
    $st->bindValue(':today', $today);
    $st->bindValue(':limit', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

// Site simgesi 20-G: maske + üç çift nota + parıltı. Animasyon style.css'te (.brand-icon). SVG'de id yok, sayfada iki kopya çakışmaz.
function brand_icon_svg(): string {
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><g transform="translate(4.2 8.2) scale(.65)"><path d="M5 4h14v7a7 7 0 0 1-14 0zM9 9h.01M15 9h.01M9 13c1.5 1.5 4.5 1.5 6 0"/></g><g transform="translate(1.4 6.2) rotate(-12) scale(0.5)"><g class="bob" style="animation-delay:-0.0s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc" style="animation-delay:-0.0s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><g transform="translate(9.4 0.8) rotate(0) scale(0.5)"><g class="bob" style="animation-delay:-1.3s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc gr" style="animation-delay:-2.7s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><g transform="translate(17.6 4.4) rotate(10) scale(0.5)"><g class="bob" style="animation-delay:-2.6s"><g stroke="#fff" fill="#fff" stroke-width="3.2"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g><g class="nc" style="animation-delay:-5.4s" fill="currentColor" stroke="currentColor"><path fill="none" d="M1.9 5.4V1.2l5-1.2v4.3"/><circle cx=".9" cy="5.5" r=".9"/><circle cx="5.9" cy="4.4" r=".9"/></g></g></g><circle class="sp" cx="6.6" cy="2.6" r="0.45" fill="#fff" stroke="none" style="animation-delay:-0s"/><circle class="sp" cx="16" cy="1.6" r="0.4" fill="#fff" stroke="none" style="animation-delay:-1.4s"/><circle class="sp" cx="2.4" cy="13.6" r="0.4" fill="#fff" stroke="none" style="animation-delay:-2.2s"/><circle class="sp" cx="21.4" cy="12.6" r="0.45" fill="#fff" stroke="none" style="animation-delay:-0.8s"/><circle class="sp" cx="12.4" cy="7.4" r="0.35" fill="#fff" stroke="none" style="animation-delay:-1.8s"/></g></svg>';
}

/**
 * Adres çubuğunda yalnız alan adı görünsün: sayfa yüklenince adres "/" yapılır.
 * Gerçek adres geçmiş kaydında saklanır; yenileme ve geri tuşu aynı sayfaya döner.
 * Göreli bağlantı ve formlar gerçek adrese göre çözülür (CSP base-uri 'none' olduğu için <base> kullanılmaz).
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
    $uname = $_SESSION['username'] ?? ($_SESSION['email'] ?? t('Kullanıcı'));
    $unreadCount = $in ? unread_notifications((int)$_SESSION['uid']) : 0;
    // Yetki yoksa bölüm hiç görünmez (kilit/gri yok); ziyaretçi yalnız işaretli modülleri görür
    $canProg = can('program', 'view');
    $canInc = can('incidents', 'view');
    $canRep = $in && can('reports', 'view');
    $canProgEdit = $in && (can('program', 'add') || can('program', 'edit'));
    // Okunmamış arıza uyarısı varsa zil arıza sayfasına, yoksa raporlara gider (görebildiği sayfaya)
    $bellHref = ($canInc && $in && unread_notifications((int)$_SESSION['uid'], ['incident_alert']) > 0) ? 'incidents.php' : ($canRep ? 'reports.php' : ($canInc ? 'incidents.php' : ''));
    $openIncidents = ($in && $canInc) ? open_incidents_count() : 0;
    $osTheme = detect_os_theme();

    // WebDAV durum noktası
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
            var saved = localStorage.getItem('salon_panel_theme');
            if (!saved) {
                saved = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', saved);
        } catch(e) {}
    })();
    </script>
    <?= clean_url_js() ?>
    <title><?= e(t($title)) ?> — Salon Yönetim Sistemi</title>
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
    <meta name="apple-mobile-web-app-title" content="Salon">
    <link rel="stylesheet" href="style.css?v=<?= $vParam ?>">
    <script src="app.js?v=<?= $vParam ?>" defer></script>
</head>
<body>

<header class="app-navbar">
    <div class="nav-inner">
        <a class="nav-brand" href="index.php">
            <span class="brand-icon" aria-hidden="true"><?= brand_icon_svg() ?></span>
            <span class="brand-text">Salon Programı</span>
        </a>

        <nav class="nav-links<?= $in ? '' : ' nav-links--guest' ?>">
            <?php if ($canProg): ?>
            <a class="nav-link <?= ($activeTab === 'index' || $activeTab === 'p' || $activeTab === 'b') ? 'active' : '' ?>" href="index.php">
                Program
            </a>
            <a class="nav-link nav-desktop <?= (($_GET['v'] ?? '') === 'rooms') ? 'active' : '' ?>" href="index.php?v=rooms">Salonlar</a>
            <a class="nav-link nav-desktop <?= (($_GET['t'] ?? '') === 'b') ? 'active' : '' ?>" href="index.php?t=b">Bugün</a>
            <?php endif ?>
            <?php if ($canInc): ?>
                <a class="nav-link <?= ($activeTab === 'incidents') ? 'active' : '' ?>" href="incidents.php">
                    Arızalar
                    <?php if ($openIncidents > 0): ?>
                        <span class="badge badge-warn"><?= $openIncidents ?></span>
                    <?php endif ?>
                </a>
            <?php endif ?>
            <?php if (!$in && can('weekly', 'view')): ?>
                <a class="nav-link <?= ($activeTab === 'weekly') ? 'active' : '' ?>" href="weekly_reports.php" title="Haftalık Raporlar">Haftalık</a>
            <?php endif ?>

            <?php if ($in): ?>
                <?php if ($canProgEdit && ($conflictCount > 0 || $activeTab === 'c')): ?>
                    <a class="nav-link <?= ($activeTab === 'c') ? 'active' : '' ?>" href="index.php?t=c">
                        Çakışmalar
                        <?php if ($conflictCount > 0): ?>
                            <span class="badge badge-warn"><?= $conflictCount ?></span>
                        <?php endif ?>
                    </a>
                <?php endif ?>

                <?php if ($canProgEdit): ?>
                <a class="nav-link <?= ($activeTab === 'schedule_edit') ? 'active' : '' ?>" href="schedule_edit.php">
                    Program Düzenle
                </a>
                <?php endif ?>
                <?php if ($canRep): ?>
                <a class="nav-link <?= ($activeTab === 'reports') ? 'active' : '' ?>" href="reports.php">
                    Raporlar
                </a>
                <?php endif ?>
                <?php if (can('weekly', 'view')): ?>
                <a class="nav-link <?= ($activeTab === 'weekly') ? 'active' : '' ?>" href="weekly_reports.php" title="Haftalık Raporlar">
                    Haftalık
                </a>
                <?php endif ?>
                <?php if (can('notes', 'view') || can('zimmet', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'zimmet') ? 'active' : '' ?>" href="zimmet.php" title="Derslik notları ve zimmet">Zimmet</a>
                <?php endif ?>
                <?php if (can('users', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'admin') ? 'active' : '' ?>" href="admin.php">
                        Kullanıcılar
                    </a>
                <?php endif ?>
                <?php if (can('webdav', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'webdav') ? 'active' : '' ?>" href="webdav_status.php" title="WebDAV Bağlantı &amp; Durum Paneli">
                        WebDAV
                        <?php if ($davEnabled && $davLastStatus === 'connected'): ?>
                            <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:#188038; margin-left:3px; vertical-align:middle;" title="Bağlantı Başarılı"></span>
                        <?php elseif ($davEnabled && ($davLastStatus === 'auth_failed' || $davLastStatus === 'connection_failed')): ?>
                            <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:#d93025; margin-left:3px; vertical-align:middle;" title="Bağlantı Hatası"></span>
                        <?php endif ?>
                    </a>
                <?php endif ?>
                <?php if (can('audit', 'view')): ?>
                    <a class="nav-link <?= ($activeTab === 'activity') ? 'active' : '' ?>" href="activity_log.php">
                        Denetim Günlüğü
                    </a>
                <?php endif ?>
            <?php endif ?>
        </nav>

        <div class="nav-actions">
            <!-- Tema Değiştirici -->
            <button class="theme-toggle-btn" id="themeToggle" type="button" aria-label="Açık veya koyu temaya geç" title="Açık / koyu tema">
                <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg><svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
            </button>

            <?php if ($in): ?>
                <!-- Bildirim Çanı -->
                <?php if ($bellHref !== ''): ?>
                <a class="notif-bell-btn <?= ($unreadCount > 0) ? 'has-unread' : '' ?>" href="<?= $bellHref ?>" title="Bildirimler">
                    🔔
                    <?php if ($unreadCount > 0): ?>
                        <span class="notif-badge"><?= $unreadCount ?></span>
                    <?php endif ?>
                </a>
                <?php endif ?>

                <!-- Kullanıcı Menüsü -->
                <div class="user-dropdown-wrapper">
                    <button class="avatar-btn" id="avatarBtn" type="button" aria-expanded="false">
                        <span class="avatar-circle"><?= mb_strtoupper(mb_substr($uname, 0, 1)) ?></span>
                        <span class="avatar-name"><?= e($uname) ?></span>
                        <span class="avatar-caret">▼</span>
                    </button>
                    <div class="user-dropdown-menu" id="userMenu">
                        <a class="dropdown-header dropdown-header-link" href="profile.php" title="Profil &amp; Şifre">
                            <strong><?= e($uname) ?> <span aria-hidden="true">›</span></strong>
                            <span class="chip chip-sm <?= $isAdmin ? 'chip-blue' : 'chip-grey' ?>"><?= $isAdmin ? 'Yönetici' : 'Editör' ?></span>
                        </a>
                        <div class="dropdown-divider"></div>
                        <?php if ($canProgEdit): ?><a class="dropdown-item" href="schedule_edit.php">📅 Ders &amp; Etkinlik Yönetimi</a><?php endif ?>
                        <?php if (can_manage_rooms()): ?><a class="dropdown-item" href="rooms.php">🏛️ Salon Yönetimi (Ekle / Sil)</a><?php endif ?>
                        <?php if (is_room_owner()): ?><a class="dropdown-item" href="yetkiler.php">🔑 Yetkiler</a><a class="dropdown-item" href="silinenler.php">🗑️ Silinenler</a><a class="dropdown-item" href="surumler.php">🔄 Sürümler<?php $nv = versions_pending(); if ($nv): ?> <span class="chip chip-sm chip-blue"><?= $nv ?> yeni</span><?php endif ?></a><?php endif ?>
                        <?php if (can('notes', 'view') || can('zimmet', 'view')): ?><a class="dropdown-item" href="zimmet.php">🗝️ Notlar ve Zimmet</a><?php endif ?>
                        <?php if ($canInc): ?><a class="dropdown-item" href="incidents.php">🛠️ Arızalar</a><?php endif ?>
                        <?php if ($canRep): ?><a class="dropdown-item" href="reports.php">📊 Raporlar &amp; Çıktılar</a><?php endif ?>
                        <?php if (can('weekly', 'view')): ?><a class="dropdown-item" href="weekly_reports.php">🗓️ Haftalık Raporlar</a><?php endif ?>
                        <?php if (can('users', 'view') || can('webdav', 'view') || can('audit', 'view')): ?>
                            <div class="dropdown-divider"></div>
                            <?php if (can('users', 'view')): ?><a class="dropdown-item" href="admin.php">👥 Kullanıcı Yönetimi</a><?php endif ?>
                            <?php if (can('webdav', 'view')): ?><a class="dropdown-item" href="webdav_status.php">🌐 WebDAV Durumu</a><?php endif ?>
                            <?php if (can('audit', 'view')): ?><a class="dropdown-item" href="activity_log.php">🛡️ Denetim Günlüğü</a><?php endif ?>
                        <?php endif ?>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="logout.php" style="margin:0;">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <button type="submit" class="dropdown-item dropdown-logout">🚪 Çıkış Yap</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a class="btn btn-google" href="login.php">Giriş Yap</a>
            <?php endif ?>
        </div>
    </div>
</header>

<main class="main-content">
<div class="container">
<?php if (is_room_owner() && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'surumler.php'):
    $vb = versions_busy(); $nv = versions_pending(); if ($vb !== '' || $nv): ?>
<div class="alert alert-info vr-banner">
    <span><?= $vb === 'running' ? 'Sürüm yükleniyor. Bitene kadar başka sürüm onaylanamaz.' : ($vb === 'pending' ? 'Onaylanan sürüm sırada, sunucu birkaç dakika içinde yükleyecek.' : e(t('Bekleyen sürüm var (%s).', $nv))) ?></span>
    <a class="btn btn-primary btn-sm" href="surumler.php"><?= $vb !== '' ? 'Durumu gör' : 'Şimdi yükle' ?></a>
</div>
<?php endif; endif ?>
<?php
}

function page_foot(): void {
    $in = isset($_SESSION['uid']);
    $uname = $_SESSION['username'] ?? t('Kullanıcı');
    $userInitial = mb_strtoupper(mb_substr($uname, 0, 1));
    $activeTab = $GLOBALS['activeTab'] ?? '';
    $canProg = can('program', 'view');
    $canProgEdit = $in && can('program', 'edit');

    // Bugünün toplam onaylı ders/etkinlik sayısı (Yeşil bildirim rozeti için)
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
        <p><?= e(trim((string)@file_get_contents(dirname(__DIR__) . '/site_owner.txt')) ?: 'Salon Panel') ?> — Salon Yönetim ve Etkinlik Takip Paneli — <a href="https://github.com/kokdk/salon-takvim" target="_blank" rel="noopener">AGPL-3.0, source code</a> <?= lang_switcher() ?></p>
        <!-- Görünmez Honeypot Tuzağı (Yalnızca botlar tıklar) -->
        <a href="trap_bot.php" style="display:none !important; opacity:0; pointer-events:none; position:absolute; left:-9999px;" rel="nofollow" aria-hidden="true" tabindex="-1">Sitemap Archive Index</a>
    </div>
</footer>

<!-- ── Apple Liquid Glass Yüzen Alt Menü (Floating Glass Dock) ── -->
<div class="apple-dock-wrapper">
    <nav class="apple-dock" aria-label="Hızlı Erişim Menüsü">
        <?php if ($canProg): ?>
        <!-- 1. Takvim -->
        <a href="index.php" class="dock-btn <?= (!isset($_GET['v']) && !isset($_GET['q']) && ($activeTab === 'index' || $activeTab === 'p')) ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            </div>
            <span class="dock-text">Takvim</span>
        </a>

        <!-- 2. Salonlar -->
        <a href="index.php?v=rooms" class="dock-btn <?= (($_GET['v'] ?? '') === 'rooms') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18M3 7v14M21 7v14M6 7V3h12v4M10 11v6M14 11v6"></path></svg>
            </div>
            <span class="dock-text">Salonlar</span>
        </a>

        <!-- 3. Arama -->
        <a href="index.php?v=search" class="dock-btn <?= (isset($_GET['q']) || ($_GET['v'] ?? '') === 'search') ? 'active' : '' ?>" id="dockSearchBtn">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            </div>
            <span class="dock-text">Arama</span>
        </a>

        <!-- 4. Bugün (Yeşil Bildirim Rozeti ile) -->
        <a href="index.php?t=b" class="dock-btn <?= (($_GET['t'] ?? '') === 'b') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
                <?php if ($todayCount > 0): ?>
                    <span class="dock-badge" title="Bugün <?= $todayCount ?> ders/etkinlik var"><?= $todayCount ?></span>
                <?php endif ?>
            </div>
            <span class="dock-text">Bugün</span>
        </a>
        <?php endif ?>
        <?php if (!$in && can('incidents', 'view')): ?>
        <a href="incidents.php" class="dock-btn <?= ($activeTab === 'incidents') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"></path></svg>
            </div>
            <span class="dock-text">Arızalar</span>
        </a>
        <?php endif ?>
        <?php if (!$in && can('weekly', 'view')): ?>
        <a href="weekly_reports.php" class="dock-btn <?= ($activeTab === 'weekly') ? 'active' : '' ?>">
            <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
            </div>
            <span class="dock-text">Haftalık</span>
        </a>
        <?php endif ?>

        <!-- 5. Siz / Hesabım / Giriş (Dairesel Avatar ile) -->
        <?php if ($in): ?>
            <a href="profile.php" class="dock-btn <?= ($activeTab === 'profile') ? 'active' : '' ?>">
                <div class="dock-icon-box dock-avatar-box">
                    <span class="dock-avatar-circle"><?= $userInitial ?></span>
                    <span class="dock-dot-online" title="Çevrimiçi"></span>
                </div>
                <span class="dock-text">Siz</span>
            </a>
        <?php else: ?>
            <a href="login.php" class="dock-btn">
                <div class="dock-icon-box">
                <svg class="dock-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                </div>
                <span class="dock-text">Giriş</span>
            </a>
        <?php endif ?>
    </nav>
</div>

<!-- ── Kart Detay Modalı ── -->
<div class="modal-backdrop" id="cardDetailModal" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true">
        <div class="modal-header">
            <h3 class="modal-title" id="mDetailTitle">Etkinlik Detayı</h3>
            <div style="display:flex; align-items:center; gap:8px;">
                <?php if ($canProgEdit): ?>
                    <a href="#" id="mDetailHeaderEdit" class="modal-pencil-btn" title="Bu programı düzenle" aria-label="Düzenle">✏️</a>
                <?php endif ?>
                <button class="modal-close-btn" type="button" id="closeDetailModal" aria-label="Kapat">&times;</button>
            </div>
        </div>
        <div class="modal-body" id="mDetailBody">
            <div class="detail-row"><span class="detail-label">Salon / Derslik:</span> <strong id="mDetailRoom">-</strong></div>
            <div class="detail-row"><span class="detail-label">Saat:</span> <strong id="mDetailTime">-</strong></div>
            <div class="detail-row"><span class="detail-label">Eğitmen:</span> <span id="mDetailInstructor">-</span></div>
            <div class="detail-row"><span class="detail-label">Program Türü:</span> <span id="mDetailKind">-</span></div>
            <div class="detail-row" id="mDateRangeRow"><span class="detail-label">Geçerlilik:</span> <span id="mDetailDates">-</span></div>
            <div class="detail-row"><span class="detail-label">Durum:</span> <span id="mDetailStatus">-</span></div>
            <?php if ($in && can('incidents', 'view')): ?>
                <div class="detail-row" id="mDetailIssueRow" style="display:none;">
                    <span class="detail-label">Salondaki Arızalar:</span>
                    <span class="chip chip-red chip-sm" id="mDetailIssue">-</span>
                </div>
            <?php endif ?>
            <div class="detail-row note-box" id="mDetailNoteRow">
                <span class="detail-label">Açıklama / Not:</span>
                <p id="mDetailNote" class="detail-note">-</p>
            </div>
        </div>
        <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <div>
                <?php if ($canProgEdit): ?>
                    <button type="button" class="btn btn-secondary btn-sm" id="mDetailBtnTemp">🔄 Geçici Değişiklik</button>
                <?php endif ?>
            </div>
            <div style="display:flex; gap:8px;">
                <?php if ($canProgEdit): ?>
                    <a href="#" class="btn btn-primary btn-sm" id="mDetailBtnEdit">✏️ Düzenle</a>
                <?php endif ?>
                <button type="button" class="btn btn-secondary btn-sm" id="btnDetailClose">Kapat</button>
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
<!-- ── Geçici Yer / Saat Değişikliği Modalı ── -->
<div class="modal-backdrop" id="tempMoveModal" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" style="max-width: 520px;">
        <div class="modal-header">
            <h3 class="modal-title">🔄 Geçici Değişiklik (Günübirlik İstisna)</h3>
            <button class="modal-close-btn" type="button" id="closeTempModal" aria-label="Kapat">&times;</button>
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
                        Mevcut Salonu: <strong id="tmpPreviewRoom">-</strong> &bull; Saat: <strong id="tmpPreviewTime">-</strong>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label class="form-label" style="font-weight: 600; margin-bottom: 6px; display: block;">İşlem Türü:</label>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                        <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-color); background: var(--bg-card); cursor: pointer;">
                            <input type="radio" name="override_action" value="relocate" id="optRelocate" checked onchange="window.toggleTempActionFields && window.toggleTempActionFields()">
                            <span style="font-size: 13px; font-weight: 600;">🏛️ Salona Taşı</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-radius: var(--radius-sm); border: 1px solid var(--border-color); background: var(--bg-card); cursor: pointer;">
                            <input type="radio" name="override_action" value="cancel" id="optCancel" onchange="window.toggleTempActionFields && window.toggleTempActionFields()">
                            <span style="font-size: 13px; font-weight: 600; color: var(--danger, #ef4444);">⚠️ Bugünlük İptal</span>
                        </label>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label class="form-label" for="tmpDate">Uygulanacak Tarih:</label>
                    <input type="date" name="override_date" id="tmpDate" class="form-input" value="<?= date('Y-m-d') ?>" required>
                    <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 3px;">Bu değişiklik yalnızca seçilen günde geçerli olur, ana haftalık takvim bozulmaz.</div>
                </div>

                <div id="tempRelocateFields">
                    <div class="form-group" style="margin-bottom: 14px;">
                        <label class="form-label" for="tmpNewRoom">Geçici Taşınacak Yeni Salon:</label>
                        <select name="new_room_id" id="tmpNewRoom" class="form-input">
                            <?php foreach ($modalRooms as $rItem): ?>
                                <option value="<?= (int)$rItem['id'] ?>"><?= e($rItem['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px;">
                        <div class="form-group">
                            <label class="form-label" for="tmpStartTime">Geçici Başlangıç:</label>
                            <input type="time" name="new_start_time" id="tmpStartTime" class="form-input">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="tmpEndTime">Geçici Bitiş:</label>
                            <input type="time" name="new_end_time" id="tmpEndTime" class="form-input">
                        </div>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 6px;">
                    <label class="form-label" for="tmpReason">Sebep / Not (İsteğe Bağlı):</label>
                    <input type="text" name="reason" id="tmpReason" class="form-input" placeholder="Örn: Havalandırma arızası, acil prova, boşluk vb.">
                </div>
            </div>

            <div class="modal-footer" style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                <button type="button" class="btn btn-danger btn-sm" id="btnDeleteOverride" style="display: none;" onclick="window.deleteActiveOverride && window.deleteActiveOverride()">Normale Döndür</button>
                <div style="display: flex; gap: 8px; margin-left: auto;">
                    <button type="button" class="btn btn-secondary" id="closeTempModalBtn">Vazgeç</button>
                    <button type="submit" class="btn btn-primary" id="btnSaveOverride">Değişikliği Kaydet</button>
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
    $timeStr = $r['start_time'] ? substr($r['start_time'], 0, 5) . ' – ' . ($r['end_time'] ? substr($r['end_time'], 0, 5) : '…') : t('Saat belirtilmemiş');
    $isReview = ($r['status'] === 'review');
    $isCancelled = ($r['status'] === 'cancelled');
    $isTempMoved = !empty($r['is_relocated_today']);
    $isTempCancelled = !empty($r['is_cancelled_today']);
    // Gizlilik kuralı: Giriş yapmayanlara salondaki arızalar ASLA gösterilmez
    $hasIssues = $in && can('incidents', 'view') && !empty($r['open_issues']) && (int)$r['open_issues'] > 0;
    
    $statusClass = ($isCancelled || $isTempCancelled) ? 'card-cancelled' : ($isReview ? 'card-review' : '');
    $statusText = $isTempCancelled ? t('Bugünlük İptal: %s', (string)($r['override_reason'] ?? '')) : t($isCancelled ? 'İptal Edildi' : ($isReview ? 'Teyit Bekliyor' : ($isTempMoved ? 'Geçici Taşındı' : 'Onaylandı')));
    
    $kindText = t(($r['kind'] === 'weekly') ? 'Haftalık Düzenli Program' : 'Özel Etkinlik / Tahsis');
    $weekdayName = (!empty($r['weekday']) && isset(LONG[$r['weekday']])) ? LONG[$r['weekday']] : '';
    
    $dateRange = '';
    if (!empty($r['start_date']) || !empty($r['end_date'])) {
        $s = !empty($r['start_date']) ? date('d.m.Y', strtotime($r['start_date'])) : t('Başlangıçtan');
        $e = !empty($r['end_date']) ? date('d.m.Y', strtotime($r['end_date'])) : t('Süresiz');
        $dateRange = "$s — $e";
    } elseif ($r['kind'] === 'weekly') {
        $dateRange = t('Her %s (Sürekli)', $weekdayName);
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
         . 'data-instructor="' . e($instructorName ?: t('Belirtilmedi')) . '" '
         . 'data-status="' . e($statusText) . '" '
         . 'data-kind="' . e($kindText) . '" '
         . 'data-dates="' . e($dateRange ?: t('Belirtilmedi')) . '" '
         . 'data-issue="' . ($hasIssues ? ((int)$r['open_issues'] . ' aktif arıza bildirimi') : '') . '" '
         . 'data-has-override="' . $hasOverride . '" '
         . 'data-override-action="' . e($overrideAction) . '" '
         . 'data-override-reason="' . e($overrideReason) . '" '
         . 'data-view-date="' . e($viewDate) . '" '
         . 'data-note="' . e($r['note'] ?? '') . '">';
    
    // Üst Bar: Tıklanabilir Salon Rozeti + İstisnai Durum Rozetleri
    $out .= '<div class="card-top">';
    $out .= '  <a href="index.php?v=rooms&amp;room=' . $roomId . '" class="room-pill" title="Bu salonun boş/dolu saatlerini incele" onclick="event.stopPropagation();">' . e($r['room']) . '</a>';
    $out .= '  <div class="card-status-chips">';
    if ($hasIssues) {
        $out .= '    <span class="chip chip-red chip-sm">Arıza (' . (int)$r['open_issues'] . ')</span>';
    }
    if ($isTempMoved) {
        $out .= '    <span class="chip chip-purple chip-sm" title="Eski Salon: ' . e($r['original_room_name'] ?? '') . '">🔄 Taşındı</span>';
    } elseif ($isTempCancelled) {
        $out .= '    <span class="chip chip-yellow chip-sm" title="' . e($r['override_reason'] ?? '') . '">⚠️ Bugünlük İptal</span>';
    } elseif ($isReview) {
        $out .= '    <span class="chip chip-yellow chip-sm">Teyit Bekliyor</span>';
    } elseif ($isCancelled) {
        $out .= '    <span class="chip chip-red chip-sm">İptal</span>';
    }
    $out .= '  </div>';
    $out .= '</div>';

    // Ders / Etkinlik Başlığı
    $out .= '<h3 class="card-title">' . e($r['title']) . '</h3>';
    // Hoca adı başlığın altında soluk; tıklanınca hocanın tüm dersleri
    if ($instructorName !== '') {
        $out .= '<a href="index.php?q=' . urlencode($instructorName) . '" class="card-instructor-sub" title="Bu hocanın tüm ders saatlerini listele" onclick="event.stopPropagation();">' . e($instructorName) . '</a>';
    }
    $out .= '<div class="card-meta-row"><span class="card-time-pill">' . e($timeStr) . '</span></div>';

    if ($isTempMoved) {
        $out .= '<div style="font-size: 12px; color: var(--purple-accent, #8b5cf6); margin-top: 4px; font-weight: 500;">'
              . (!empty($r['original_room_name']) ? ('🔄 Geçici Yer: ' . e($r['original_room_name']) . ' → ' . e($r['room'])) : '🔄 Bugünlük saat değişikliği') 
              . (!empty($r['override_reason']) ? (' (' . e($r['override_reason']) . ')') : '')
              . '</div>';
    }

    // Alt Minimal Çizgi (Tür ve İnceleme Oku + Geçici Değişiklik + Düzenle)
    $out .= '<div class="card-footer-mini">';
    $out .= '  <span class="card-kind-badge">' . ($r['kind'] === 'weekly' ? 'Haftalık Program' : 'Özel Etkinlik') . '</span>';
    $out .= '  <div style="display:inline-flex; align-items:center; gap:8px; flex-wrap:wrap;">';
    if ($in && can('program', 'edit')) {
        $out .= '    <button type="button" class="card-temp-btn" onclick="event.stopPropagation(); openTempModal(' . (int)$r['id'] . ', ' . htmlspecialchars(json_encode($r['title']), ENT_QUOTES) . ', ' . $roomId . ', ' . htmlspecialchars(json_encode($r['room']), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($sTimeSimple), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($eTimeSimple), ENT_QUOTES) . ', ' . ($hasOverride === '1' ? 'true' : 'false') . ', ' . htmlspecialchars(json_encode($overrideReason), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($overrideAction), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode($viewDate), ENT_QUOTES) . ');" title="Günübirlik yer veya saat değişikliği yap">🔄 Geçici Değişiklik</button>';
        $out .= '    <a href="schedule_edit.php?edit=' . (int)$r['id'] . '" class="card-edit-btn" onclick="event.stopPropagation();" title="Bu kaydı düzenle veya sil">✏️ Düzenle</a>';
    }
    $out .= '    <span class="card-arrow">İncele →</span>';
    $out .= '  </div>';
    $out .= '</div>';

    $out .= '</div>';

    return $out;
}
