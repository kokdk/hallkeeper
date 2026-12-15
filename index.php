<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/conflicts.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();

$in = isset($_SESSION['uid']);
// Programı göremeyen (ör. yalnız Arızalar/Haftalık işaretli ziyaretçi) ilk görebildiği sayfaya gider
if (!can('program', 'view')) {
    foreach (['incidents' => 'incidents.php', 'weekly' => 'weekly_reports.php'] as $m => $page) {
        if (can($m, 'view')) { header('Location: ' . $page); exit; }
    }
    not_found();
}
$canAdd = can('program', 'add');
$canEdit = can('program', 'edit');
$canInc = $in && can('incidents', 'view');

// Parametreler
$searchQuery = trim((string)($_GET['q'] ?? ''));
$view = $_GET['v'] ?? ($searchQuery !== '' ? 'search' : 'schedule');
$tab  = $_GET['t'] ?? 'p';
if (!in_array($tab, ['p', 'b', 'c'], true) || ($tab === 'c' && !$canAdd && !$canEdit)) {
    $tab = 'p';
}

$todayWd = (int)date('N');
$day = (int)($_GET['g'] ?? $todayWd);
if ($day < 1 || $day > 7) {
    $day = $todayWd;
}

$roomParam = $_GET['room'] ?? '';
$isAllRooms = ($roomParam === 'all');
$selectedDay = (int)($_GET['day'] ?? $day);
if ($selectedDay < 1 || $selectedDay > 7) {
    $selectedDay = $todayWd;
}
$selectedDate = date('Y-m-d', strtotime('this week Monday +' . ($selectedDay - 1) . ' days'));

// Salon Listesi
$rooms = [];
try {
    $rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();
} catch (\Throwable $t) {}

$selectedRoomId = $isAllRooms ? 'all' : (int)($roomParam ?: ($rooms[0]['id'] ?? 1));

// Eğitmen listesi (Hızlı tahsis otomatik tamamlama)
$allInstructors = [];
if ($canAdd) {
    try {
        $allInstructors = db()->query("SELECT DISTINCT instructor FROM schedule WHERE instructor IS NOT NULL AND instructor <> '' ORDER BY instructor ASC")->fetchAll(PDO::FETCH_COLUMN);
    } catch (\Throwable $t) {}
}

// Çakışmalar (Sadece yetkili kullanıcılar için)
$conf = [];
if ($canAdd || $canEdit) {
    try {
        $conf = find_conflicts(db(), new DateTimeImmutable('today'), new DateTimeImmutable('today +1 year'));
    } catch (\Throwable $t) {}
}

// Yaklaşan Özel Etkinlikler
$upcoming = [];
try {
    $upcoming = upcoming_events(db(), 4);
} catch (\Throwable $t) {}

// Aktif acil/yüksek arızalar (SADECE GİRİŞ YAPAN YETKİLİLERE GÖRÜNÜR)
$criticalIssues = [];
if ($canInc) {
    try {
        $criticalIssues = db()->query("SELECT i.*, r.name AS room_name FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id WHERE i.status <> 'resolved' AND i.severity IN ('high', 'critical') ORDER BY i.created_at DESC LIMIT 3")->fetchAll();
    } catch (\Throwable $t) {}
}

// ── 1. ARAMA İŞLEMİ ──
$searchResults = [];
if ($searchQuery !== '') {
    $view = 'search';
    try {
        $param = '%' . $searchQuery . '%';
        $st = db()->prepare("
            SELECT s.*, r.name AS room, r.sort_no 
            FROM schedule s 
            JOIN rooms r ON r.id = s.room_id 
            WHERE s.status <> 'cancelled' 
              AND COALESCE(s.end_date, IF(s.kind = 'event', s.start_date, NULL), '9999-12-31') >= :today
              AND (s.title LIKE :q1 OR s.instructor LIKE :q2 OR r.name LIKE :q3 OR s.note LIKE :q4)
            ORDER BY 
              CASE WHEN s.kind = 'weekly' THEN s.weekday ELSE 8 END ASC,
              s.start_time ASC
        ");
        $st->execute(['today' => date('Y-m-d'), 'q1' => $param, 'q2' => $param, 'q3' => $param, 'q4' => $param]);
        $searchResults = $st->fetchAll();
    } catch (\Throwable $t) {}
}

// ── 2. SALON DOLULUK / BOŞLUK ÇİZELGESİ ──
function calc_room_schedule(int $roomId, int $day, string $targetDate, PDO $db): array {
    $timeline = [];
    $totalBusyMin = 0;
    $dayStart = '08:30';
    $dayEnd   = '22:00';

    try {
        $st = $db->prepare("
            SELECT * FROM schedule 
            WHERE status <> 'cancelled' 
              AND (
                (kind = 'weekly' AND weekday = ? 
                 AND (start_date IS NULL OR start_date <= ?) 
                 AND (end_date IS NULL OR end_date >= ?))
                OR (kind = 'event' AND start_date <= ? AND COALESCE(end_date, start_date) >= ?)
              )
              AND start_time IS NOT NULL AND end_time IS NOT NULL
            ORDER BY start_time ASC
        ");
        $st->execute([$day, $targetDate, $targetDate, $targetDate, $targetDate]);
        $allEvents = $st->fetchAll();

        $overrides = get_schedule_overrides_for_date($db, $targetDate);

        $roomEvents = [];
        foreach ($allEvents as $ev) {
            $ov = $overrides[(int)$ev['id']] ?? null;
            $ev = apply_schedule_override($ev, $ov);
            if (!empty($ev['is_cancelled_today']) || (int)$ev['room_id'] !== $roomId) {
                continue;
            }
            if (!empty($ev['original_room_id'])) {
                $ev['note'] = ($ev['note'] ? $ev['note'] . ' | ' : '') . t('🔄 Geçici Taşındı: %s', (string)($ov['reason'] ?: ''));
            }
            $roomEvents[] = $ev;
        }

        usort($roomEvents, fn($a, $b) => strcmp($a['start_time'] ?? '', $b['start_time'] ?? ''));

        // Erken başlayan veya geç biten etkinlik varsa gün sınırlarını esnet
        if (!empty($roomEvents)) {
            $earliestStart = substr($roomEvents[0]['start_time'], 0, 5);
            if ($earliestStart < $dayStart) {
                $dayStart = $earliestStart;
            }
            foreach ($roomEvents as $rev) {
                $revEnd = substr($rev['end_time'], 0, 5);
                if ($revEnd > $dayEnd) {
                    $dayEnd = $revEnd;
                }
            }
        }

        $current = $dayStart;
        foreach ($roomEvents as $ev) {
            $sTime = substr($ev['start_time'], 0, 5);
            $eTime = substr($ev['end_time'], 0, 5);

            if ($sTime > $current) {
                $min = (int)((strtotime("1970-01-01 $sTime:00") - strtotime("1970-01-01 $current:00")) / 60);
                $timeline[] = [
                    'status'   => 'free',
                    'start'    => $current,
                    'end'      => $sTime,
                    'minutes'  => max(0, $min),
                    'title'    => t('Salon Müsait & Boş'),
                    'desc'     => t('Bu saat diliminde planlanmış bir etkinlik bulunmuyor.')
                ];
            }

            $busyMin = (int)((strtotime("1970-01-01 $eTime:00") - strtotime("1970-01-01 $sTime:00")) / 60);
            // Üst üste binen kayıtlar dolu süreyi iki kez saymasın
            $countFrom = max($sTime, $current);
            if ($eTime > $countFrom) {
                $totalBusyMin += (int)((strtotime("1970-01-01 $eTime:00") - strtotime("1970-01-01 $countFrom:00")) / 60);
            }
            $timeline[] = [
                'id'         => (int)$ev['id'],
                'kind'       => $ev['kind'],
                'status'     => 'busy',
                'start'      => $sTime,
                'end'        => $eTime,
                'minutes'    => max(0, $busyMin),
                'title'      => $ev['title'],
                'instructor' => $ev['instructor'] ?? '',
                'note'       => $ev['note'] ?? '',
                'has_override'    => !empty($ev['is_relocated_today']),
                'override_reason' => $ev['override_reason'] ?? '',
            ];

            if ($eTime > $current) {
                $current = $eTime;
            }
        }

        if ($current < $dayEnd) {
            $min = (int)((strtotime("1970-01-01 $dayEnd:00") - strtotime("1970-01-01 $current:00")) / 60);
            $timeline[] = [
                'status'   => 'free',
                'start'    => $current,
                'end'      => $dayEnd,
                'minutes'  => max(0, $min),
                'title'    => t('Salon Müsait & Boş'),
                'desc'     => t('Günün bu saatinde salon tamamen serbesttir.')
            ];
        }
    } catch (\Throwable $t) {}

    return [
        'timeline'     => $timeline,
        'busy_minutes' => $totalBusyMin
    ];
}

$roomTimeline = [];
$selectedRoomName = '';
$roomTotalBusyMin = 0;
$totalDayMin = 13.5 * 60; // 08:30 - 22:00 arası 810 dakika
$allRoomsData = [];

if ($view === 'rooms') {
    if ($isAllRooms) {
        $selectedRoomName = t('Tüm Salonlar');
        foreach ($rooms as $rm) {
            $sched = calc_room_schedule((int)$rm['id'], $selectedDay, $selectedDate, db());
            $allRoomsData[] = [
                'id'           => (int)$rm['id'],
                'name'         => $rm['name'],
                'busy_minutes' => $sched['busy_minutes'],
                'timeline'     => $sched['timeline']
            ];
        }
    } else {
        foreach ($rooms as $rm) {
            if ((int)$rm['id'] === (int)$selectedRoomId) {
                $selectedRoomName = $rm['name'];
                break;
            }
        }
        if ($selectedRoomName === '' && !empty($rooms)) {
            $selectedRoomId = (int)$rooms[0]['id'];
            $selectedRoomName = $rooms[0]['name'];
        }
        $sched = calc_room_schedule((int)$selectedRoomId, $selectedDay, $selectedDate, db());
        $roomTimeline = $sched['timeline'];
        $roomTotalBusyMin = $sched['busy_minutes'];
    }
}

// Ana sayfa görünümü (Kartlar | Liste); çerez çıktıdan önce yazılmalı
$homeList = (($_GET['gorunum'] ?? $_COOKIE['home_view'] ?? 'kart') === 'liste');
if (isset($_GET['gorunum'])) {
    setcookie('home_view', $homeList ? 'liste' : 'kart', ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true, 'secure' => !empty($_SERVER['HTTPS'])]);
}
$homeUrl = fn(string $v) => 'index.php?' . http_build_query(['gorunum' => $v] + $_GET);
page_head('Kültür Merkezi Programı', $view === 'rooms' ? 'rooms' : ($tab ?: 'p'), count($conf));
?>

<?php if (!empty($_SESSION['flash_success'])): ?>
<div class="alert alert-success" style="border-radius: var(--radius-lg); margin-bottom: 20px;">
    <strong>✓ Başarılı:</strong> <?= e(t($_SESSION['flash_success'])) ?>
</div>
<?php unset($_SESSION['flash_success']); endif ?>

<?php if (!empty($_SESSION['flash_error'])): ?>
<div class="alert alert-error" style="border-radius: var(--radius-lg); margin-bottom: 20px;">
    <strong>⚠️ Dikkat:</strong> <?= e(t($_SESSION['flash_error'])) ?>
</div>
<?php unset($_SESSION['flash_error']); endif ?>

<!-- ── SADECE YÖNETİCİ/EDİTÖR GİRİŞİNDE GÖRÜNEN ARIZA UYARISI ── -->
<?php if ($canInc && !empty($criticalIssues)): ?>
<div class="alert alert-error" style="border-radius: var(--radius-lg); margin-bottom: 20px;">
    <div style="flex: 1;">
        <strong>Bakım / Arıza Uyarısı (Yetkili Görünümü):</strong>
        <ul style="margin: 4px 0 0 18px; font-size: 13px;">
            <?php foreach ($criticalIssues as $ci): ?>
                <li>
                    <strong><?= !empty($ci['room_name']) ? e($ci['room_name']) : 'Genel Alan' ?>:</strong> 
                    <?= e($ci['title']) ?> 
                    <a href="incidents.php" style="text-decoration: underline; font-weight: 500; margin-left: 4px;">Arızaları Yönet →</a>
                </li>
            <?php endforeach ?>
        </ul>
    </div>
</div>
<?php endif ?>

<!-- ── APPLE LIQUID GLASS CANLI ARAMA ÇUBUĞU ── -->
<div class="apple-search-card">
    <form method="get" action="index.php" class="apple-search-bar">
        <input type="hidden" name="v" value="search">
        <div class="search-icon-box">
            <svg class="search-svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        </div>
        <input 
            type="search" 
            name="q" 
            class="apple-search-input" 
            placeholder="Eğitmen adı (Ali Hoca, Fatma), ders (Halk Oyunları) veya salon arayın..." 
            value="<?= e($searchQuery) ?>"
            id="mainSearchInput"
            autocomplete="off"
        >
        <?php if ($searchQuery !== ''): ?>
            <a href="index.php" class="search-clear-btn" title="Aramayı Temizle">✕</a>
        <?php else: ?>
            <button type="submit" class="search-submit-btn">Ara</button>
        <?php endif ?>
    </form>

    <!-- Son aramalar yalnız bu cihazda (localStorage) tutulur, sunucuya gitmez -->
    <div class="quick-tags-container" id="recentSearches" hidden>
        <span class="quick-label">Son aramalar:</span>
        <span id="recentList" style="display:contents"></span>
        <button type="button" class="recent-clear" id="recentClear" title="Son aramaları temizle">✕ Temizle</button>
    </div>
    <div class="quick-tags-container" id="exampleSearches">
        <span class="quick-label">Örnek Aramalar:</span>
        <a href="index.php?v=search&amp;q=Ali+Hoca" class="quick-pill">Ali Hoca</a>
        <a href="index.php?v=search&amp;q=Fatma+Hoca" class="quick-pill">Fatma Hoca</a>
        <a href="index.php?v=search&amp;q=Halk+Oyunları" class="quick-pill"><?= e('Halk Oyunları') ?></a>
        <a href="index.php?v=search&amp;q=Tiyatro" class="quick-pill">Tiyatro</a>
        <a href="index.php?v=search&amp;q=Büyük+Salon" class="quick-pill"><?= e('Büyük Salon') ?></a>
        <a href="index.php?v=search&amp;q=Aynalı+Salon" class="quick-pill"><?= e('Aynalı Salon') ?></a>
    </div>
</div>

<script>
(() => {
    const KEY = 'salon_recent_searches', box = document.getElementById('recentSearches');
    let list = [];
    try { list = JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) {}
    const q = <?= json_encode($view === 'search' ? $searchQuery : '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>.trim();
    if (q) {
        list = [q, ...list.filter(x => x.toLocaleLowerCase('tr') !== q.toLocaleLowerCase('tr'))].slice(0, 6);
        try { localStorage.setItem(KEY, JSON.stringify(list)); } catch (e) {}
    }
    const render = () => {
        const wrap = document.getElementById('recentList');
        wrap.replaceChildren(...list.map(t => {
            const a = document.createElement('a');
            a.className = 'quick-pill';
            a.href = 'index.php?v=search&q=' + encodeURIComponent(t);
            a.textContent = t; // textContent: aranan metin HTML olarak işlenmez
            return a;
        }));
        box.hidden = !list.length;
        document.getElementById('exampleSearches').hidden = !!list.length;
    };
    document.getElementById('recentClear').addEventListener('click', () => {
        list = [];
        try { localStorage.removeItem(KEY); } catch (e) {}
        render();
    });
    render();
})();
</script>

<?php if ($view === 'search'): ?>
    <!-- ═════════════════════════════════════════════════════
         GÖRÜNÜM 1: ARAMA SONUÇLARI
         ═════════════════════════════════════════════════════ -->
    <div class="page-heading" style="margin-top: 10px;">
        <div>
            <h1 class="page-title">
                «<?= e($searchQuery) ?>» Arama Sonuçları
            </h1>
            <div class="page-subtitle">Tüm hafta boyunca arama kriterinizle eşleşen ders ve etkinlikler</div>
        </div>
        <a href="index.php" class="btn btn-secondary">← Tüm Takvime Dön</a>
    </div>

    <?php if (empty($searchResults)): ?>
        <div class="card" style="text-align: center; padding: 48px 16px;">
            <p style="font-size: 16px; color: var(--text-secondary); margin-bottom: 12px;">
                «<strong><?= e($searchQuery) ?></strong>» kriterine uygun herhangi bir program kaydı bulunamadı.
            </p>
            <a href="index.php" class="btn btn-primary">Haftalık Takvimi Görüntüle</a>
        </div>
    <?php else: ?>
        <div style="font-size: 14px; color: var(--text-secondary); margin-bottom: 16px;">
            Toplam <strong><?= count($searchResults) ?></strong> adet eşleşen ders/etkinlik listeleniyor:
        </div>
        <div class="schedule-grid">
            <?php foreach ($searchResults as $r): ?>
                <?= card($r) ?>
            <?php endforeach ?>
        </div>
    <?php endif ?>

<?php elseif ($view === 'rooms'): ?>
<div id="roomsView"><!-- app.js swaps this block on hall/day change without a reload -->
    <!-- ═════════════════════════════════════════════════════
         GÖRÜNÜM 2: SALON DOLULUK & BOŞLUK ÇİZELGESİ (TIMELINE)
         ═════════════════════════════════════════════════════ -->
    <div class="page-heading">
        <div>
            <h1 class="page-title">
                <?= $isAllRooms ? 'Tüm Salonlar — Genel Doluluk &amp; Müsaitlik' : e($selectedRoomName) . ' — Doluluk Çizelgesi' ?>
            </h1>
            <div class="page-subtitle">Ders saatleri, boş zaman pencereleri ve hızlı tahsis planı</div>
        </div>
        <?php if ($canAdd || can_manage_rooms()): ?>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php if ($canAdd): ?><a href="schedule_edit.php?add=event" class="btn btn-primary btn-sm">+ Özel Etkinlik / Tahsis</a><?php endif ?>
                <?php if (can_manage_rooms()): ?><a href="rooms.php" class="btn btn-secondary btn-sm">🏛️ Salon Yönetimi</a><?php endif ?>
            </div>
        <?php endif ?>
    </div>

    <!-- Salon Seçim Butonları (Tümü + Tüm Salonlar) -->
    <div class="room-selector-scroll">
        <a 
            href="index.php?v=rooms&amp;room=all&amp;day=<?= $selectedDay ?>" 
            class="room-select-btn <?= $isAllRooms ? 'active' : '' ?>"
        >
            🏛️ Tüm Salonlar
        </a>
        <?php foreach ($rooms as $rm): 
            $isActive = (!$isAllRooms && (int)$rm['id'] === (int)$selectedRoomId);
        ?>
            <a 
                href="index.php?v=rooms&amp;room=<?= (int)$rm['id'] ?>&amp;day=<?= $selectedDay ?>" 
                class="room-select-btn <?= $isActive ? 'active' : '' ?>"
            >
                <?= e($rm['name']) ?>
            </a>
        <?php endforeach ?>
    </div>

    <!-- Gün Seçim Butonları -->
    <div class="filter-tabs-wrapper" style="margin-top: 14px; margin-bottom: 18px;">
        <div class="weekday-tabs">
            <?php foreach (SHORT as $n => $d): 
                $isActiveDay = ($n === $selectedDay);
                $targetRoomParam = $isAllRooms ? 'all' : $selectedRoomId;
            ?>
                <a 
                    class="tab-btn <?= $isActiveDay ? 'active' : '' ?>" 
                    href="index.php?v=rooms&amp;room=<?= $targetRoomParam ?>&amp;day=<?= $n ?>"
                >
                    <span class="tab-pill-short"><?= e($d) ?></span>
                    <span class="tab-pill-long"><?= LONG[$n] ?></span>
                </a>
            <?php endforeach ?>
        </div>
    </div>

    <?php if ($isAllRooms): ?>
        <!-- ── TÜM SALONLAR GENEL BAKIŞ GÖRÜNÜMÜ ── -->
        <div class="all-rooms-overview-header" style="margin-bottom: 20px;">
            <div style="font-size: 15px; color: var(--text-secondary);">
                <?= e(LONG[$selectedDay]) ?> (<?= e(format_date_tr($selectedDate)) ?>) günü için toplam <strong><?= count($allRoomsData) ?></strong> salonun müsaitlik ve doluluk durumu:
            </div>
        </div>

        <div class="all-rooms-grid">
            <?php foreach ($allRoomsData as $rd): 
                $bHours = round($rd['busy_minutes'] / 60, 1);
                $fHours = max(0, round(($totalDayMin - $rd['busy_minutes']) / 60, 1));
                $bPct = min(100, max(0, round(($rd['busy_minutes'] / $totalDayMin) * 100)));
            ?>
                <div class="card room-overview-card">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:10px;">
                        <div>
                            <h3 style="font-size:18px; font-weight:700; margin:0; color:var(--text-primary);">
                                <a href="index.php?v=rooms&amp;room=<?= $rd['id'] ?>&amp;day=<?= $selectedDay ?>" style="color:inherit; text-decoration:none;">
                                    <?= e($rd['name']) ?>
                                </a>
                            </h3>
                            <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">
                                Dolu: <?= $bHours ?>s (%<?= $bPct ?>) &bull; Müsait: <?= $fHours ?>s
                            </div>
                        </div>
                        <a href="index.php?v=rooms&amp;room=<?= $rd['id'] ?>&amp;day=<?= $selectedDay ?>" class="btn btn-secondary btn-sm" style="font-size:12px; padding:4px 10px;">
                            Çizelge →
                        </a>
                    </div>

                    <!-- Mini İlerleme Çubuğu -->
                    <div class="occupancy-bar-bg" style="height:6px; margin-bottom:12px;">
                        <div class="occupancy-bar-fill" style="width: <?= $bPct ?>%;"></div>
                    </div>

                    <!-- Günün Akış Özeti -->
                    <div class="room-mini-slots" style="display:flex; flex-direction:column; gap:6px;">
                        <?php foreach ($rd['timeline'] as $slot): ?>
                            <?php if ($slot['status'] === 'busy'): ?>
                                <div style="display:flex; justify-content:space-between; align-items:center; background:var(--bg-surface); padding:6px 10px; border-radius:var(--radius-sm); font-size:13px; border-left:3px solid var(--accent-color, #2563eb);">
                                    <div style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; margin-right:8px;">
                                        <strong style="color:var(--text-primary);"><?= e($slot['start']) ?> – <?= e($slot['end']) ?>:</strong>
                                        <span><?= e($slot['title']) ?></span>
                                        <?php if (!empty($slot['instructor'])): ?>
                                            <span style="color:var(--text-secondary); font-size:12px;">(<?= e($slot['instructor']) ?>)</span>
                                        <?php endif ?>
                                    </div>
                                    <?php if ($canEdit && !empty($slot['id'])): ?>
                                        <div style="display:inline-flex; gap:6px; flex-shrink:0;">
                                            <button type="button" class="card-temp-btn" style="padding:2px 6px; font-size:11px;" onclick="openTempModal(<?= (int)$slot['id'] ?>, <?= htmlspecialchars(json_encode($slot['title']), ENT_QUOTES) ?>, <?= (int)$rd['id'] ?>, <?= htmlspecialchars(json_encode($rd['name']), ENT_QUOTES) ?>, '<?= e($slot['start']) ?>', '<?= e($slot['end']) ?>', <?= $slot['has_override'] ? 'true' : 'false' ?>, <?= htmlspecialchars(json_encode($slot['override_reason']), ENT_QUOTES) ?>, 'relocate', '<?= e($selectedDate) ?>');">🔄</button>
                                            <a href="schedule_edit.php?edit=<?= (int)$slot['id'] ?>" class="card-edit-btn" style="padding:2px 6px; font-size:11px;">✏️</a>
                                        </div>
                                    <?php endif ?>
                                </div>
                            <?php else: ?>
                                <div style="display:flex; justify-content:space-between; align-items:center; background:rgba(34,197,94,0.06); padding:4px 10px; border-radius:var(--radius-sm); font-size:12px; color:var(--success, #16a34a); border-left:3px solid var(--success, #16a34a);">
                                    <span><?= e($slot['start']) ?> – <?= e($slot['end']) ?> &bull; <strong>Müsait (<?= round($slot['minutes']/60, 1) ?>s)</strong></span>
                                    <?php if ($canAdd): ?>
                                        <button type="button" class="btn btn-secondary btn-sm" style="padding:2px 8px; font-size:11px; height:auto;" onclick="quickFillAllocation(<?= (int)$rd['id'] ?>, '<?= e($selectedDate) ?>', '<?= e($slot['start']) ?>', '<?= e($slot['end']) ?>')">Ayır</button>
                                    <?php endif ?>
                                </div>
                            <?php endif ?>
                        <?php endforeach ?>
                    </div>
                </div>
            <?php endforeach ?>
        </div>

    <?php else: ?>
        <!-- ── TEK SALON DETAYLI TIMELINE GÖRÜNÜMÜ ── -->
        <?php if (can('notes', 'view') || can('zimmet', 'view')):
            $rn = db()->prepare('SELECT note FROM room_notes WHERE room_id=? ORDER BY updated_at DESC');
            $rn->execute([(int)$selectedRoomId]);
            $roomNotes = can('notes', 'view') ? $rn->fetchAll(PDO::FETCH_COLUMN) : [];
            $rh = db()->prepare('SELECT teacher, item, given_on FROM handovers WHERE room_id=? AND returned_on IS NULL ORDER BY given_on DESC');
            $rh->execute([(int)$selectedRoomId]);
            $roomOpen = can('zimmet', 'view') ? $rh->fetchAll() : [];
        ?>
            <div class="card room-info-panel">
                <div class="z-head">
                    <strong>Derslik notları ve zimmet</strong>
                    <a href="zimmet.php?room=<?= (int)$selectedRoomId ?>" class="btn btn-secondary btn-sm">Düzenle</a>
                </div>
                <?php if (!$roomNotes && !$roomOpen): ?>
                    <span style="color:var(--text-secondary); font-size:14px;">Bu derslik için not veya açık zimmet yok.</span>
                <?php endif ?>
                <?php if ($roomNotes): ?><ul><?php foreach ($roomNotes as $nt): ?><li><?= e($nt) ?></li><?php endforeach ?></ul><?php endif ?>
                <?php foreach ($roomOpen as $ho): ?>
                    <div><span class="chip chip-yellow chip-sm">Hocada</span> <?= e($ho['item']) ?> — <?= e($ho['teacher']) ?> <span class="z-meta">(<?= e(date('d.m.Y', strtotime($ho['given_on']))) ?>)</span></div>
                <?php endforeach ?>
            </div>
        <?php endif ?>
        <?php
        $busyHours = round($roomTotalBusyMin / 60, 1);
        $freeHours = max(0, round(($totalDayMin - $roomTotalBusyMin) / 60, 1));
        $busyPercent = min(100, max(0, round(($roomTotalBusyMin / $totalDayMin) * 100)));
        ?>
        <div class="card room-summary-card">
            <div class="room-summary-header">
                <div>
                    <h2 style="font-size: 22px; font-weight: 700; color: var(--text-primary); margin: 0;">
                        <?= e($selectedRoomName) ?> — <?= e(LONG[$selectedDay]) ?>
                    </h2>
                    <div style="font-size: 14px; color: var(--text-secondary); margin-top: 4px;">
                        Tarih: <?= e(format_date_tr($selectedDate)) ?> &bull; Çalışma Saati: 08:30 – 22:00 (13.5 Saat)
                    </div>
                </div>
                <div class="room-stats-chips">
                    <span class="chip chip-blue" style="font-size: 13px; font-weight: 600; padding: 6px 14px;">
                        Dolu: <?= $busyHours ?> Saat (%<?= $busyPercent ?>)
                    </span>
                    <span class="chip chip-green" style="font-size: 13px; font-weight: 600; padding: 6px 14px;">
                        Müsait: <?= $freeHours ?> Saat
                    </span>
                </div>
            </div>

            <!-- İlerleme Çubuğu -->
            <div class="occupancy-bar-bg">
                <div class="occupancy-bar-fill" style="width: <?= $busyPercent ?>%;"></div>
            </div>
        </div>

        <!-- HIZLI SALON & SAAT TAHSİSİ KARTI (Aynı gün içinde birden fazla saat ayırabilme) -->
        <?php if ($canAdd): ?>
        <div class="card quick-alloc-card" id="quickAllocCard" style="margin-bottom: 22px; border: 1px solid var(--border-color); background: var(--bg-card);">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <div>
                    <h3 style="font-size:16px; font-weight:700; color:var(--text-primary); margin:0;">
                        ⚡ Hızlı Salon &amp; Saat Tahsisi
                    </h3>
                    <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">
                        Bu salonda istediğiniz saat aralığını ayırın (Aynı gün içine birden fazla tahsis yapabilirsiniz)
                    </div>
                </div>
                <span class="chip chip-blue chip-sm"><?= e($selectedRoomName) ?></span>
            </div>

            <form method="post" action="schedule_quick_book.php" id="quickAllocForm">
                <?= csrf_field() ?>
                <input type="hidden" name="room_id" id="qaRoomId" value="<?= (int)$selectedRoomId ?>">
                <input type="hidden" name="redirect_url" value="index.php?v=rooms&amp;room=<?= (int)$selectedRoomId ?>&amp;day=<?= $selectedDay ?>">

                <div class="quick-alloc-grid">
                    <div>
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Tarih:</label>
                        <input type="date" name="start_date" id="qaDate" class="form-input" value="<?= e($selectedDate) ?>" required>
                    </div>
                    <div>
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Başlangıç Saati:</label>
                        <input type="time" name="start_time" id="qaStartTime" class="form-input" required>
                    </div>
                    <div>
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Bitiş Saati:</label>
                        <input type="time" name="end_time" id="qaEndTime" class="form-input" required>
                    </div>
                    <div class="qa-span-full">
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Etkinlik / Tahsis Adı:</label>
                        <input type="text" name="title" id="qaTitle" class="form-input" placeholder="Örn: Seminer, Prova, Toplantı, Özel Gösteri" required>
                    </div>
                    <div>
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Eğitmen / Sorumlu:</label>
                        <input type="text" name="instructor" id="qaInstructor" class="form-input" list="quickInstructorList" placeholder="Kişi veya Grup adı">
                        <datalist id="quickInstructorList">
                            <?php foreach ($allInstructors as $ins): ?>
                                <option value="<?= e($ins) ?>"></option>
                            <?php endforeach ?>
                        </datalist>
                    </div>
                    <div>
                        <label class="form-label" style="font-size:12px; margin-bottom:4px; display:block;">Açıklama / Not:</label>
                        <input type="text" name="note" id="qaNote" class="form-input" placeholder="İsteğe bağlı not">
                    </div>
                </div>

                <div style="margin-top: 12px; display:flex; justify-content:flex-end;">
                    <button type="submit" class="btn btn-primary">Salonu Ayır / Kaydet</button>
                </div>
            </form>
        </div>
        <?php endif ?>

        <!-- Zaman Çizelgesi Akışı -->
        <div class="timeline-list">
            <?php foreach ($roomTimeline as $slot): ?>
                <?php if ($slot['status'] === 'free'): ?>
                    <!-- Boş & Müsait Zaman Dilimi -->
                    <div class="timeline-slot timeline-slot-free">
                        <div class="slot-time">
                            <span class="slot-time-range"><?= e($slot['start']) ?> – <?= e($slot['end']) ?></span>
                            <span class="slot-duration-badge"><?= round($slot['minutes'] / 60, 1) ?> Saat</span>
                        </div>
                        <div class="slot-content">
                            <div class="slot-free-tag">MÜSAİT &amp; BOŞ</div>
                            <div class="slot-desc"><?= e($slot['desc']) ?></div>
                            <?php if ($canAdd): ?>
                                <div style="margin-top: 8px;">
                                    <button 
                                        type="button" 
                                        class="btn btn-secondary btn-sm" 
                                        onclick="quickFillAllocation(<?= (int)$selectedRoomId ?>, '<?= e($selectedDate) ?>', '<?= e($slot['start']) ?>', '<?= e($slot['end']) ?>')"
                                    >
                                        📅 Bu Saati Ayır / Tahsis Et
                                    </button>
                                </div>
                            <?php endif ?>
                        </div>
                    </div>
                <?php else: ?>
                    <!-- Dolu Zaman Dilimi (Ders / Etkinlik) -->
                    <div class="timeline-slot timeline-slot-busy">
                        <div class="slot-time">
                            <span class="slot-time-range"><?= e($slot['start']) ?> – <?= e($slot['end']) ?></span>
                            <span class="slot-duration-badge"><?= round($slot['minutes'] / 60, 1) ?> Saat</span>
                        </div>
                        <div class="slot-content">
                            <div class="slot-title"><?= e($slot['title']) ?></div>
                            <?php if (!empty($slot['instructor'])): ?>
                                <div class="slot-instructor">
                                    Eğitmen: <a href="index.php?v=search&amp;q=<?= urlencode($slot['instructor']) ?>" class="instructor-link-subtle"><?= e($slot['instructor']) ?></a>
                                </div>
                            <?php endif ?>
                            <?php if (!empty($slot['note'])): ?>
                                <div class="slot-note"><?= e($slot['note']) ?></div>
                            <?php endif ?>
                            <?php if ($canEdit && !empty($slot['id'])): ?>
                                <div style="display:flex; gap:8px; margin-top:10px; align-items:center; flex-wrap:wrap;">
                                    <button 
                                        type="button" 
                                        class="card-temp-btn" 
                                        onclick="openTempModal(<?= (int)$slot['id'] ?>, <?= htmlspecialchars(json_encode($slot['title']), ENT_QUOTES) ?>, <?= (int)$selectedRoomId ?>, <?= htmlspecialchars(json_encode($selectedRoomName), ENT_QUOTES) ?>, '<?= e($slot['start']) ?>', '<?= e($slot['end']) ?>', <?= $slot['has_override'] ? 'true' : 'false' ?>, <?= htmlspecialchars(json_encode($slot['override_reason']), ENT_QUOTES) ?>, 'relocate', '<?= e($selectedDate) ?>');"
                                    >
                                        🔄 Geçici Değişiklik
                                    </button>
                                    <a href="schedule_edit.php?edit=<?= (int)$slot['id'] ?>" class="card-edit-btn">✏️ Düzenle</a>
                                </div>
                            <?php endif ?>
                        </div>
                    </div>
                <?php endif ?>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</div>

<?php else: ?>
    <!-- ═════════════════════════════════════════════════════
         GÖRÜNÜM 3: HAFTALIK / GÜNLÜK STANDART TAKVİM
         ═════════════════════════════════════════════════════ -->

    <?php if ($tab !== 'c'):
        // Kısa özet şeridi: bugün, yaklaşanlar, (giriş yapana) açık arıza ve hocadaki anahtar sayısı
        $sumToday = $sumNext = [];
        $sumSoon = 0;
        try {
            $sumToday = rows_for_day(db(), $todayWd, date('Y-m-d'));
            $nowHm = date('H:i');
            foreach ($sumToday as $r) {
                if (($r['status'] ?? '') !== 'cancelled' && empty($r['is_cancelled_today']) && substr((string)$r['start_time'], 0, 5) >= $nowHm) { $sumNext = $r; break; }
            }
            for ($i = 1; $i <= 3; $i++) {
                $ts = strtotime("+$i day");
                $sumSoon += count(rows_for_day(db(), (int)date('N', $ts), date('Y-m-d', $ts)));
            }
        } catch (\Throwable $t) {}
        $sumIssues = $canInc ? (int)db()->query("SELECT COUNT(*) FROM incidents WHERE status <> 'resolved'")->fetchColumn() : null;
        $sumKeys = can('zimmet', 'view') ? (int)db()->query('SELECT COUNT(*) FROM handovers WHERE returned_on IS NULL')->fetchColumn() : null;
    ?>
    <div class="sum-strip" aria-label="Kısa özet">
        <a class="sum-card" href="index.php?t=b">
            <span class="sum-label">Bugün</span>
            <strong class="sum-num"><?= count($sumToday) ?> program</strong>
            <span class="sum-sub"><?= $sumNext ? 'Sıradaki: ' . e(substr((string)$sumNext['start_time'], 0, 5) . ' ' . $sumNext['title']) : 'Bugün başka program yok' ?></span>
        </a>
        <div class="sum-card">
            <span class="sum-label">Önümüzdeki 3 gün</span>
            <strong class="sum-num"><?= $sumSoon ?> program</strong>
            <span class="sum-sub"><?= $upcoming ? 'Özel: ' . e(format_date_tr((string)$upcoming[0]['start_date']) . ' ' . $upcoming[0]['title']) : 'Yaklaşan özel etkinlik yok' ?></span>
        </div>
        <?php if ($sumIssues !== null): ?>
        <a class="sum-card" href="incidents.php">
            <span class="sum-label">Açık arıza</span>
            <strong class="sum-num <?= $sumIssues ? 'sum-warn' : '' ?>"><?= $sumIssues ?></strong>
            <span class="sum-sub"><?= $sumIssues ? 'Çözülmeyi bekliyor' : 'Hepsi çözüldü' ?></span>
        </a>
        <?php endif ?>
        <?php if ($sumKeys !== null): ?>
        <a class="sum-card" href="zimmet.php?open=1">
            <span class="sum-label">Hocadaki anahtar</span>
            <strong class="sum-num <?= $sumKeys ? 'sum-warn' : '' ?>"><?= $sumKeys ?></strong>
            <span class="sum-sub"><?= $sumKeys ? 'Geri alınmadı' : 'Hepsi teslim alındı' ?></span>
        </a>
        <?php endif ?>
    </div>
    <?php endif ?>

    <!-- Yaklaşan Özel Etkinlikler Duyuru Alanı (Minimal & Sade) -->
    <?php if (!empty($upcoming) && $tab !== 'c'): ?>
    <div class="announcement-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
            <div class="announcement-title" style="margin-bottom: 0;">Özel Etkinlik &amp; Salon Tahsisleri</div>
            <?php if ($canAdd): ?>
                <a href="schedule_edit.php?add=event" class="btn btn-primary btn-sm">+ Yeni Özel Etkinlik Ekle</a>
            <?php endif ?>
        </div>
        <div class="announcement-grid">
            <?php foreach ($upcoming as $ev): 
                $evDate = !empty($ev['start_date']) ? format_date_tr($ev['start_date']) : t('Belirtilen tarihte');
                $evTime = !empty($ev['start_time']) ? substr($ev['start_time'], 0, 5) : t('saat belirtilmemiş');
            ?>
                <div class="announcement-cell">
                    <div class="announcement-date"><?= e($evDate) ?> &bull; <?= e($evTime) ?></div>
                    <div class="announcement-main">
                        <strong><?= e($ev['room']) ?>:</strong> «<?= e($ev['title']) ?>»
                        <?php if (!empty($ev['instructor'])): ?>
                            <span class="announcement-sub">(<?= e($ev['instructor']) ?>)</span>
                        <?php endif ?>
                    </div>
                </div>
            <?php endforeach ?>
        </div>
    </div>
    <?php elseif ($canAdd && $tab !== 'c'): ?>
    <div class="announcement-card" style="padding: 12px 18px; margin-bottom: 20px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <div>
                <span class="announcement-title" style="margin: 0;">Özel Etkinlik &amp; Salon Tahsisleri</span>
                <span style="font-size: 13px; color: var(--text-secondary); margin-left: 10px;">Yaklaşan özel etkinlik kaydı bulunmuyor.</span>
            </div>
            <a href="schedule_edit.php?add=event" class="btn btn-primary btn-sm">+ Yeni Özel Etkinlik Ekle</a>
        </div>
    </div>
    <?php endif ?>

    <!-- Başlık ve Sekmeler -->
    <div class="page-heading">
        <div>
            <h1 class="page-title">
                <?php if ($tab === 'b'): ?>
                    Bugünkü Etkinlik &amp; Ders Akışı
                <?php elseif ($tab === 'c'): ?>
                    Olası Saat ve Mekân Çakışmaları
                <?php else: ?>
                    <?= e(LONG[$day]) ?> Günü Programı
                <?php endif ?>
            </h1>
            <div class="page-subtitle">
                <?php if ($tab === 'b'): ?>
                    Bugün gerçekleştirilecek tüm salon ve derslik programı
                <?php elseif ($tab === 'c'): ?>
                    Aynı saatte aynı salona veya eğitmene atanmış olası çakışmalar
                <?php else: ?>
                    Salon ve dersliklerin haftalık kullanım takvimi
                <?php endif ?>
            </div>
        </div>
        <?php if ($canAdd || can_manage_rooms()): ?>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <?php if ($canAdd): ?>
                <a href="schedule_edit.php?add=weekly" class="btn btn-primary btn-sm">+ Yeni Ders Ekle</a>
                <a href="schedule_edit.php?add=event" class="btn btn-secondary btn-sm">+ Özel Etkinlik</a>
                <?php endif ?>
                <?php if (can_manage_rooms()): ?><a href="rooms.php" class="btn btn-secondary btn-sm">🏛️ Salonlar</a><?php endif ?>
            </div>
        <?php endif ?>
    </div>

    <div class="filter-tabs-wrapper">
        <div class="weekday-tabs">
            <?php foreach (SHORT as $n => $d): ?>
                <a class="tab-btn <?= ($tab === 'p' && $n === $day) ? 'active' : '' ?>" href="index.php?t=p&amp;g=<?= $n ?>">
                    <span class="tab-pill-short"><?= e($d) ?></span>
                    <span class="tab-pill-long"><?= LONG[$n] ?></span>
                </a>
            <?php endforeach ?>
        </div>

        <div>
            <a class="tab-btn btn-today <?= ($tab === 'b') ? 'active' : '' ?>" href="index.php?t=b">
                ⭐ Bugün
            </a>
        </div>
    </div>

    <!-- Program Listesi -->
    <?php
    $rows = [];
    try {
        if ($tab === 'p') {
            $rows = rows_for_day(db(), $day, null);
        } elseif ($tab === 'b') {
            $rows = rows_for_day(db(), $todayWd, date('Y-m-d'));
        }
    } catch (\Throwable $t) {
        $rows = [];
    }

    if ($tab !== 'c'):
    ?>
        <?php if (empty($rows)): ?>
            <div class="card" style="text-align: center; padding: 48px 16px;">
                <p style="font-size: 16px; color: var(--text-secondary); margin-bottom: 8px;">Bu gün için kayıtlı herhangi bir ders veya etkinlik bulunmamaktadır.</p>
                <?php if ($canAdd): ?>
                    <a class="btn btn-primary" href="schedule_edit.php?add=1" style="margin-top: 10px;">+ Yeni Program Ekle</a>
                <?php endif ?>
            </div>
        <?php else: ?>
            <!-- Görünüm seçici: Kartlar | Liste (Arızalar'daki ile aynı; seçim çerezde) -->
            <nav class="inc-viewbar" aria-label="Görünüm">
                <a href="<?= e($homeUrl('kart')) ?>"<?= $homeList ? '' : ' class="active" aria-current="page"' ?>>Kartlar</a>
                <a href="<?= e($homeUrl('liste')) ?>"<?= $homeList ? ' class="active" aria-current="page"' : '' ?>>Liste</a>
            </nav>
            <div class="schedule-grid<?= $homeList ? ' sched-list' : '' ?>">
                <?php foreach ($rows as $r): ?>
                    <?= card($r) ?>
                <?php endforeach ?>
            </div>
        <?php endif ?>

    <?php else: ?>
        <!-- Çakışmalar Sekmesi -->
        <div class="card">
            <h3 class="card-title-lg" style="margin-bottom: 12px;">Tespit Edilen Çakışmalar</h3>
            <?php if (empty($conf)): ?>
                <p style="color: var(--success); font-weight: 500;">✓ Herhangi bir oda veya eğitmen çakışması tespit edilmedi. Programlar sorunsuz görünüyor.</p>
            <?php else: ?>
                <div class="schedule-grid">
                    <?php foreach ($conf as $c): 
                        $n = count($c['dates']);
                        $ds = array_map(fn($d) => date('d.m', strtotime($d)), array_slice($c['dates'], 0, 6));
                    ?>
                        <div class="event-card card-review" style="cursor: default;">
                            <div class="card-top">
                                <span class="chip chip-yellow chip-sm">
                                    <?= ($c['type'] === 'room') ? 'Aynı Mekân Çakışması' : 'Eğitmen Çakışması' ?>
                                </span>
                                <span class="card-time-pill"><?= e($c['time']) ?></span>
                            </div>
                            <h4 class="card-title"><?= e($c['a']['title']) ?> ↔ <?= e($c['b']['title']) ?></h4>
                            <div style="font-size: 14px; color: var(--text-secondary);">
                                <?= ($c['type'] === 'room') ? e($c['a']['room']) . ' salonunda iki program çakışıyor.' : e($c['a']['instructor']) . ' (' . e($c['a']['room']) . ' ve ' . e($c['b']['room']) . ')' ?>
                            </div>
                            <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 6px;">
                                Etkilenen Tarihler (<?= $n ?> gün): <?= e(implode(', ', $ds)) ?><?= ($n > 6) ? '…' : '' ?>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    <?php endif ?>

<?php endif ?>

<?php page_foot(); ?>
