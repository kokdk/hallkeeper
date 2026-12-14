<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';
require __DIR__ . '/_private/src/xlsx.php';

secure_start();
require_view('incidents');

$in = isset($_SESSION['uid']);
$uid = $in ? (int)$_SESSION['uid'] : 0;
$role = $_SESSION['role'] ?? 'editor';
$isAdmin = ($role === 'admin');

$rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();

// Arıza uyarısı bildirimleri bu sayfada okunmuş sayılır
if ($in) mark_notifications_read($uid, ['incident_alert']);
$success = (string)($_SESSION['inc_flash'] ?? '');   // ariza.php'den gelen işlem sonucu
unset($_SESSION['inc_flash']);
$errors = [];
$action = $_POST['action'] ?? '';

const BULK_HEADERS = ['Salon', 'Konum', 'Başlık', 'Açıklama', 'Öncelik', 'Tarih'];
const BULK_SEVERITY = ['düşük' => 'low', 'orta' => 'medium', 'yüksek' => 'high', 'acil' => 'critical'];
const BULK_SEVERITY_EN = ['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'critical' => 'critical'];

// Excel şablonu: ilk sayfa doldurulur, ikinci sayfada salon adları ve öncelik değerleri
if (isset($_GET['sablon'])) {
    require_can('incidents', 'add');
    $x = new SimpleXlsx();
    $sevWords = array_keys(lang() === 'en' ? BULK_SEVERITY_EN : BULK_SEVERITY);
    $x->addSheet(t('Arızalar'), array_map('t', BULK_HEADERS), [[$rooms[0]['name'] ?? t('Derslik 1'), t('Kapı'), t('Kapı kolu gevşek'), t('Kilit zor kapanıyor'), $sevWords[1], date('d.m.Y')]]);
    $x->addSheet(t('Değerler'), [t('Salon adları'), t('Öncelik')], array_map(fn($r, $i) => [$r['name'], $sevWords[$i] ?? ''], $rooms, array_keys($rooms)));
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="ariza_sablonu.xlsx"');
    exit($x->generate());
}

/** Bir Excel satırını doğrular; [kayıt, hata] döner. */
function bulk_row(array $c, array $roomIds): array {
    [$room, $loc, $title, $desc, $sev, $date] = array_pad($c, 6, '');
    $err = [];
    $roomId = null;
    if ($room !== '') {
        $roomId = $roomIds[mb_strtolower($room)] ?? null;
        if (!$roomId) $err[] = t('salon bulunamadı');
    }
    if ($title === '') $err[] = t('başlık boş');
    if (mb_strlen($title) > 200 || mb_strlen($loc) > 150) $err[] = t('metin çok uzun');
    $sevKey = (BULK_SEVERITY + BULK_SEVERITY_EN)[mb_strtolower($sev)] ?? ($sev === '' ? 'medium' : null);
    if (!$sevKey) $err[] = t('öncelik düşük/orta/yüksek/acil olmalı');
    $iso = null;
    if ($date !== '') {
        if (is_numeric($date)) $iso = gmdate('Y-m-d', ((int)$date - 25569) * 86400); // Excel tarih sayısı
        elseif (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $date, $m)) $iso = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $iso = $date;
        if (!valid_date($iso)) $err[] = t('tarih GG.AA.YYYY olmalı');
        elseif ($iso > date('Y-m-d')) $err[] = t('tarih ileri olamaz');
    }
    return [['room_id' => $roomId, 'room' => $room, 'loc' => $loc, 'title' => $title, 'desc' => $desc, 'sev' => $sevKey ?: 'medium', 'date' => $iso], implode(', ', $err)];
}

$bulkPreview = null;

// ── POST İŞLEMLERİ (Giriş Yapmış Kullanıcılar İçin) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$in) not_found();   // ziyaretçi yalnız görür
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $in) {
    csrf_check();

    // 1. Yeni Arıza / Sorun Bildirimi Ekle (Görsellerle birlikte)
    if ($action === 'add_incident') {
        require_can('incidents', 'add');
        $room_id           = !empty($_POST['room_id']) ? (int)$_POST['room_id'] : null;
        $location_desc     = trim((string)($_POST['location_desc'] ?? ''));
        $title             = trim((string)($_POST['title'] ?? ''));
        $description       = trim((string)($_POST['description'] ?? ''));
        $severity          = (string)($_POST['severity'] ?? 'medium');
        $time_occured_type = (string)($_POST['time_occured_type'] ?? 'today');
        $custom_date       = !empty($_POST['custom_date']) ? (string)$_POST['custom_date'] : null;

        if ($title === '') {
            $errors[] = 'Lütfen arıza veya sorun için bir başlık giriniz.';
        } elseif (mb_strlen($title) > 200) {
            $errors[] = 'Başlık en fazla 200 karakter olabilir.';
        }
        if (mb_strlen($location_desc) > 150) {
            $errors[] = 'Konum açıklaması en fazla 150 karakter olabilir.';
        }
        if ($room_id !== null && !room_exists($room_id)) {
            $errors[] = 'Seçilen salon bulunamadı.';
        }
        if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            $severity = 'medium';
        }
        if (!in_array($time_occured_type, ['today', 'this_week', 'last_week', 'custom'], true)) {
            $time_occured_type = 'today';
        }
        if ($time_occured_type === 'custom') {
            if (!valid_date($custom_date)) {
                $errors[] = 'Arızanın olduğu tarihi seçiniz.';
            } elseif ($custom_date > date('Y-m-d')) {
                $errors[] = 'Arıza tarihi ileri bir tarih olamaz.';
            }
        } else {
            $custom_date = null;
        }

        if (empty($errors)) {
            $st = db()->prepare("INSERT INTO incidents (room_id, location_desc, title, description, severity, status, time_occured_type, custom_date, reported_by) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)");
            $st->execute([$room_id, $location_desc ?: null, $title, $description ?: null, $severity, $time_occured_type, $custom_date, $uid]);
            $newIncId = (int)db()->lastInsertId();

            // Yüklenen görselleri kaydet ve WebDAV'a senkronize et
            $uploadedPhotosCount = 0;
            if (!empty($_FILES['photos'])) {
                $savedImages = save_and_sync_images('incident', $newIncId, $_SESSION['username'] ?? 'Kullanici', $_FILES['photos']);
                $uploadedPhotosCount = count($savedImages);
            }

            audit('incident_add', 'incidents', ['id' => $newIncId, 'title' => $title, 'severity' => $severity, 'photos' => $uploadedPhotosCount]);

            // Yüksek veya acil öncelikli ise yöneticilere bildirim gönder
            if ($severity === 'high' || $severity === 'critical') {
                $where = $location_desc;
                foreach ($rooms as $rm) {
                    if ((int)$rm['id'] === (int)$room_id) { $where = $rm['name'] . ($location_desc !== '' ? " - {$location_desc}" : ''); break; }
                }
                notify_all_admins('incident_alert', $newIncId, "⚠️ Acil Arıza Bildirimi: «{$title}»" . ($where !== '' ? " ({$where})" : ''));
            }

            $success = "Arıza / sorun kaydı başarıyla eklendi." . ($uploadedPhotosCount > 0 ? " ({$uploadedPhotosCount} adet görsel arşivlendi ve WebDAV'a aktarıldı)." : "");
        }
    }

    // 2. Arızayı Çözüldü Olarak İşaretle
    if ($action === 'resolve_incident') {
        require_can('incidents', 'edit');
        $incId = (int)($_POST['incident_id'] ?? 0);
        $resNote = trim((string)($_POST['resolution_note'] ?? ''));

        if ($incId > 0) {
            // Zaten çözülmüş kaydın gideren/tarih bilgisi ezilmesin
            $st = db()->prepare("UPDATE incidents SET status='resolved', resolution_note=?, resolved_by=?, resolved_at=NOW() WHERE id=? AND status <> 'resolved'");
            $st->execute([$resNote ?: 'Sorun giderildi.', $uid, $incId]);
            audit('incident_resolve', 'incidents', ['id' => $incId, 'note' => $resNote]);
            append_general_log('ARIZA_COZULDU', $_SESSION['username'] ?? 'Kullanici', "Arıza Çözüldü: #{$incId}", ['not' => $resNote]);
            $success = 'Arıza kaydı «Çözüldü» olarak işaretlendi.';
        }
    }

    // 3. Arızayı Tekrar Aç
    if ($action === 'reopen_incident') {
        require_can('incidents', 'edit');
        $incId = (int)($_POST['incident_id'] ?? 0);
        if ($incId > 0) {
            db()->prepare("UPDATE incidents SET status='open', resolution_note=NULL, resolved_by=NULL, resolved_at=NULL WHERE id=?")->execute([$incId]);
            audit('incident_reopen', 'incidents', ['id' => $incId]);
            $success = 'Kayıt tekrar açık duruma getirildi.';
        }
    }

    // 4. Arızayı Sil (Sadece Admin)
    if ($action === 'delete_incident' && can('incidents', 'del')) {
        $incId = (int)($_POST['incident_id'] ?? 0);
        if ($incId > 0) {
            trash_delete('incident', $incId);
            audit('incident_delete', 'incidents', ['id' => $incId]);
            $success = 'Arıza kaydı Silinenler bölümüne taşındı.';
        }
    }

    // Excel'den toplu ekleme: 1) önizleme, 2) seçilenleri kaydet
    if ($action === 'bulk_preview') {
        require_can('incidents', 'add');
        $f = $_FILES['xlsx'] ?? null;
        if (!$f || is_array($f['name']) || (int)$f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            $errors[] = 'Lütfen bir Excel (.xlsx) dosyası seçin.';
        } elseif ((int)$f['size'] > 2 * 1024 * 1024 || strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            $errors[] = 'Yalnız 2 MB\'a kadar .xlsx dosyası yüklenebilir.';
        } else {
            try {
                $data = xlsx_read_rows((string)$f['tmp_name'], 500);
                if ($data && in_array(mb_strtolower($data[0][0] ?? ''), ['salon', 'hall'], true)) array_shift($data); // başlık satırı (iki dilde)
                $roomIds = [];
                foreach ($rooms as $r) $roomIds[mb_strtolower($r['name'])] = (int)$r['id'];
                $bulkPreview = array_map(fn($c) => bulk_row($c, $roomIds), $data);
                $_SESSION['inc_bulk'] = array_column($bulkPreview, 0);
                if (!$bulkPreview) $errors[] = 'Dosyada arıza satırı bulunamadı.';
            } catch (\RuntimeException $t) {
                $errors[] = t('Excel okunamadı: %s', $t instanceof \PDOException ? t('beklenmeyen hata.') : t($t->getMessage()));
            } catch (\Throwable $t) {
                $errors[] = 'Excel okunamadı. Dosyayı şablondan yeniden kaydedip deneyin.';
            }
        }
    }
    if ($action === 'bulk_commit') {
        require_can('incidents', 'add');
        $saved = $_SESSION['inc_bulk'] ?? [];
        unset($_SESSION['inc_bulk']);
        $roomIds = [];
        foreach ($rooms as $r) $roomIds[mb_strtolower($r['name'])] = (int)$r['id'];
        $st = db()->prepare("INSERT INTO incidents (room_id, location_desc, title, description, severity, status, time_occured_type, custom_date, reported_by) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)");
        $n = 0;
        foreach (array_map('intval', (array)($_POST['rows'] ?? [])) as $i) {
            if (!isset($saved[$i])) continue;
            $r = $saved[$i];
            // Sunucuda yeniden doğrula: hatalı satır seçilmiş olsa da kaydedilmez
            [$ok, $err] = bulk_row([$r['room'], $r['loc'], $r['title'], $r['desc'], array_search($r['sev'], BULK_SEVERITY, true) ?: '', $r['date'] ?? ''], $roomIds);
            if ($err !== '') continue;
            $st->execute([$ok['room_id'], $ok['loc'] ?: null, $ok['title'], $ok['desc'] ?: null, $ok['sev'], $ok['date'] ? 'custom' : 'today', $ok['date'], $uid]);
            $n++;
        }
        audit('incident_bulk_add', 'incidents', ['count' => $n]);
        $success = "$n arıza kaydı Excel'den eklendi.";
    }
    if ($action === 'bulk_delete') {
        require_can('incidents', 'del');
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
        foreach ($ids as $id) trash_delete('incident', $id);
        audit('incident_bulk_delete', 'incidents', ['ids' => $ids]);
        $success = count($ids) . ' arıza kaydı Silinenler bölümüne taşındı.';
    }
}

// Detay sayfasından gelen işlem: sonucu taşı, geri oraya (silindiyse listeye) dön
if ($success !== '' && ($_POST['from'] ?? '') === 'detail') {
    $_SESSION['inc_flash'] = $success;
    header('Location: ' . ($action === 'delete_incident' ? 'incidents.php' : 'ariza.php?id=' . (int)($_POST['incident_id'] ?? 0)));
    exit;
}

// Görünüm: kartlar (varsayılan) | liste. ?gorunum= kazanır ve çerezde 1 yıl hatırlanır.
$isList = (($_GET['gorunum'] ?? $_COOKIE['inc_view'] ?? 'kart') === 'liste');
if (isset($_GET['gorunum'])) {
    setcookie('inc_view', $isList ? 'liste' : 'kart', ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true, 'secure' => !empty($_SERVER['HTTPS'])]);
}
$viewUrl = fn(string $v) => 'incidents.php?' . http_build_query(['gorunum' => $v] + $_GET);

// ── Filtreleme ──
$filterStatus   = $_GET['status'] ?? 'active';
$filterSeverity = $_GET['severity'] ?? '';
$filterRoom     = !empty($_GET['room_id']) ? (int)$_GET['room_id'] : 0;

$where = "WHERE 1=1";
$params = [];

if ($filterStatus === 'active') {
    $where .= " AND i.status <> 'resolved'";
} elseif ($filterStatus === 'resolved') {
    $where .= " AND i.status = 'resolved'";
}

if ($filterSeverity !== '' && in_array($filterSeverity, ['low', 'medium', 'high', 'critical'], true)) {
    $where .= " AND i.severity = ?";
    $params[] = $filterSeverity;
}

if ($filterRoom > 0) {
    $where .= " AND i.room_id = ?";
    $params[] = $filterRoom;
}

$sql = "SELECT i.*, r.name AS room_name, u.username AS reporter_name, res.username AS resolver_name FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id JOIN users u ON u.id = i.reported_by LEFT JOIN users res ON res.id = i.resolved_by $where ORDER BY CASE WHEN i.status='open' THEN 1 WHEN i.status='in_progress' THEN 2 ELSE 3 END, CASE WHEN i.severity='critical' THEN 1 WHEN i.severity='high' THEN 2 WHEN i.severity='medium' THEN 3 ELSE 4 END, i.created_at DESC";

$stmt = db()->prepare($sql);
$stmt->execute($params);
$incidents = $stmt->fetchAll();

page_head('Arıza & Sorun Takibi', 'incidents');
?>

<?php
$canDel = can('incidents', 'del');
$isOwner = is_room_owner();
$statusLabel = ['open' => t('Açık'), 'in_progress' => t('İnceleniyor'), 'resolved' => t('Çözüldü')];
$filterLabel = ['resolved' => 'Çözülen', 'all' => 'Tümü'][$filterStatus] ?? 'Aktif';
$filtered = ($filterStatus !== 'active' || $filterSeverity !== '' || $filterRoom > 0);
?>
<div class="page-heading<?= $isList ? ' inc-heading' : '' ?>">
    <div>
        <?php if ($isList): ?>
        <h1 class="page-title">Arızalar</h1>
        <div class="page-subtitle"><?= e(t($filterLabel)) ?> · <strong><?= count($incidents) ?></strong> kayıt · <a href="#incFilter" onclick="document.getElementById('incFilter').open = true">Filtrele</a></div>
        <?php else: ?>
        <h1 class="page-title">Arıza &amp; Bakım Takibi</h1>
        <div class="page-subtitle">Salonlardaki teknik durum ve arıza kayıtları</div>
        <?php endif ?>
    </div>
    <?php if (can('incidents', 'add')): ?>
        <button class="btn btn-primary<?= $isList ? ' btn-sm' : '' ?>" type="button" id="openAddIncidentBtn">
            + Yeni Arıza Bildir
        </button>
    <?php endif ?>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<?php if ($bulkPreview): $okCount = count(array_filter($bulkPreview, fn($p) => $p[1] === '')); ?>
<!-- ── Excel önizleme ── -->
<div class="card">
    <h3 style="font-size:16px;margin-bottom:6px;">Excel önizleme</h3>
    <p class="z-meta" style="margin-bottom:10px;"><?= count($bulkPreview) ?> satır okundu, <?= $okCount ?> tanesi eklenebilir. Hatalı satırlar işaretlendi ve eklenmez.</p>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_commit">
        <div style="overflow-x:auto"><table class="se-table bulk-table">
            <thead><tr><th></th><th>Salon</th><th>Konum</th><th>Başlık</th><th>Öncelik</th><th>Tarih</th><th>Durum</th></tr></thead>
            <tbody>
            <?php foreach ($bulkPreview as $i => [$r, $err]): ?>
                <tr class="<?= $err ? 'bulk-bad' : '' ?>">
                    <td><input type="checkbox" name="rows[]" value="<?= $i ?>" <?= $err ? 'disabled' : 'checked' ?> aria-label="Satır <?= $i + 1 ?>"></td>
                    <td><?= e($r['room'] ?: '—') ?></td>
                    <td><?= e($r['loc']) ?></td>
                    <td><?= e($r['title']) ?></td>
                    <td><?= e((string)array_search($r['sev'], BULK_SEVERITY, true)) ?></td>
                    <td><?= $r['date'] ? e(date('d.m.Y', strtotime($r['date']))) : 'Bugün' ?></td>
                    <td><?= $err ? '<span class="chip chip-red chip-sm">' . e($err) . '</span>' : '<span class="chip chip-green chip-sm">Hazır</span>' ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
        <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;">
            <button class="btn btn-primary" type="submit" <?= $okCount ? '' : 'disabled' ?>>Seçilenleri ekle</button>
            <a class="btn btn-secondary" href="incidents.php">Vazgeç</a>
        </div>
    </form>
</div>
<?php endif ?>


<!-- ── Görünüm seçici: Kartlar | Liste (düz bağlantı; seçim çerezde hatırlanır) ── -->
<nav class="inc-viewbar" aria-label="Görünüm">
    <a href="<?= e($viewUrl('kart')) ?>"<?= $isList ? '' : ' class="active" aria-current="page"' ?>>Kartlar</a>
    <a href="<?= e($viewUrl('liste')) ?>"<?= $isList ? ' class="active" aria-current="page"' : '' ?>>Liste</a>
</nav>

<?php ob_start(); // iki görünümde ortak parçalar: filtre alanları, toplu silme, Excel ?>
        <div style="width: 180px;">
            <select class="form-select" name="status" onchange="this.form.submit()">
                <option value="active" <?= ($filterStatus === 'active') ? 'selected' : '' ?>>Aktif Arızalar (Açık)</option>
                <option value="resolved" <?= ($filterStatus === 'resolved') ? 'selected' : '' ?>>Çözülenler (Giderildi)</option>
                <option value="all" <?= ($filterStatus === 'all') ? 'selected' : '' ?>>Tüm Kayıtlar</option>
            </select>
        </div>

        <div style="width: 200px;">
            <select class="form-select" name="room_id" onchange="this.form.submit()">
                <option value="0">Tüm Salonlar / Alanlar</option>
                <?php foreach ($rooms as $rm): ?>
                    <option value="<?= (int)$rm['id'] ?>" <?= ($filterRoom === (int)$rm['id']) ? 'selected' : '' ?>>
                        <?= e($rm['name']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>

        <div style="width: 180px;">
            <select class="form-select" name="severity" onchange="this.form.submit()">
                <option value="">Tüm Öncelikler</option>
                <option value="critical" <?= ($filterSeverity === 'critical') ? 'selected' : '' ?>>🚨 Acil / Kritik</option>
                <option value="high" <?= ($filterSeverity === 'high') ? 'selected' : '' ?>>🔴 Yüksek</option>
                <option value="medium" <?= ($filterSeverity === 'medium') ? 'selected' : '' ?>>🟡 Orta</option>
                <option value="low" <?= ($filterSeverity === 'low') ? 'selected' : '' ?>>🟢 Düşük</option>
            </select>
        </div>

        <?php if ($filtered): ?>
            <a class="btn btn-secondary" href="incidents.php">Filtreyi Temizle</a>
        <?php endif ?>
<?php $filterFields = ob_get_clean(); ob_start(); ?>
<?php if ($incidents && $canDel): ?>
<form method="post" id="bulkDelForm" class="bulk-del-bar" onsubmit="return confirm(T('Seçilen %s arıza Silinenler bölümüne taşınsın mı?').replace('%s', this.querySelectorAll('input[name=\'ids[]\']:checked').length))">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="bulk_delete">
    <label><input type="checkbox" id="bulkAll"> Tümünü seç</label>
    <button class="btn btn-danger btn-sm" type="submit" id="bulkDelBtn" disabled>Seçilenleri sil</button>
</form>
<?php endif ?>
<?php $bulkBar = ob_get_clean(); ob_start(); ?>
<?php if (can('incidents', 'add')): ?>
<!-- ── Excel'den toplu ekleme ── -->
<details class="card bulk-box">
    <summary>📥 Excel'den toplu arıza ekle</summary>
    <p class="z-meta" style="margin:8px 0;">Şablonu indirip doldurun. Sütunlar: Salon, Konum, Başlık, Açıklama, Öncelik (düşük, orta, yüksek, acil), Tarih (GG.AA.YYYY). Yüklediğinizde önce önizleme gösterilir.</p>
    <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_preview">
        <a class="btn btn-secondary btn-sm" href="incidents.php?sablon=1">Şablonu indir</a>
        <input class="form-control" type="file" name="xlsx" accept=".xlsx" required style="max-width:280px;">
        <button class="btn btn-primary btn-sm" type="submit">Önizle</button>
    </form>
</details>
<?php endif ?>
<?php $excelBox = ob_get_clean(); ?>

<?php if ($isList): ?>
<!-- ── Arıza listesi: tek satır, satırın tamamı detay sayfasına gider ── -->
<?php if (empty($incidents)): ?>
    <div class="card" style="text-align: center; padding: 48px 16px;">
        <span style="font-size: 40px; display: block; margin-bottom: 8px;">✨</span>
        <h3 style="font-size: 18px; margin-bottom: 6px;">Harika! Aktif arıza veya sorun kaydı bulunmuyor.</h3>
        <p style="color: var(--text-secondary); font-size: 14px;">Tüm salonlar ve donanımlar sorunsuz şekilde çalışıyor.</p>
    </div>
<?php else: ?>
    <div class="inc-list">
        <?php foreach ($incidents as $inc):
            $incId = (int)$inc['id'];
            $st = $statusLabel[$inc['status']] ?? $inc['status'];
        ?>
            <div class="inc-row inc-<?= e($inc['status']) ?>">
                <?php if ($canDel): ?><label class="inc-pick"><input type="checkbox" class="bulk-pick" name="ids[]" value="<?= $incId ?>" form="bulkDelForm" aria-label="Seç: <?= e($inc['title']) ?>"></label><?php endif ?>
                <a class="inc-link" href="ariza.php?id=<?= $incId ?>">
                    <span class="inc-dot" role="img" aria-label="<?= e(t($st)) ?>" title="<?= e(t($st)) ?>"></span>
                    <?php if ($isOwner): ?><span class="inc-no">#<?= $incId ?></span><?php endif ?>
                    <span class="inc-title"><?= e($inc['title']) ?></span>
                    <span class="inc-room"><?= e($inc['room_name'] ?: 'Genel') ?></span>
                    <span class="inc-date"><?= date('d.m', strtotime($inc['custom_date'] ?: $inc['created_at'])) ?></span>
                </a>
            </div>
        <?php endforeach ?>
    </div>
    <div class="inc-legend"><span class="inc-open"><i class="inc-dot"></i> Açık</span><span class="inc-in_progress"><i class="inc-dot"></i> İnceleniyor</span><span class="inc-resolved"><i class="inc-dot"></i> Çözüldü</span></div>
<?php endif ?>

<!-- ── Filtre: listenin altında ve kapalı; telefonda ekrana daha çok satır sığsın ── -->
<details class="card inc-tools" id="incFilter"<?= $filtered ? ' open' : '' ?>>
    <summary>🔎 Filtrele (durum, salon, öncelik)</summary>
    <form method="get" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-top: 10px;">
        <?= $filterFields ?>
    </form>
</details>

<?= $bulkBar ?>
<?= $excelBox ?>
<?php else: ?>
<?= $excelBox ?>

<!-- ── Filtre Çubuğu ── -->
<div class="card" style="padding: 16px;">
    <form method="get" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
        <?= $filterFields ?>

        <div style="margin-left: auto; font-size: 13px; color: var(--text-secondary);">
            Toplam <strong><?= count($incidents) ?></strong> arıza kaydı
        </div>
    </form>
</div>

<?= $bulkBar ?>

<!-- ── Arıza Kartları Listesi ── -->
<?php if (empty($incidents)): ?>
    <div class="card" style="text-align: center; padding: 48px 16px;">
        <span style="font-size: 40px; display: block; margin-bottom: 8px;">✨</span>
        <h3 style="font-size: 18px; margin-bottom: 6px;">Harika! Aktif arıza veya sorun kaydı bulunmuyor.</h3>
        <p style="color: var(--text-secondary); font-size: 14px;">Tüm salonlar ve donanımlar sorunsuz şekilde çalışıyor.</p>
        <?php if (can('incidents', 'add')): ?>
            <button class="btn btn-primary" type="button" onclick="document.getElementById('openAddIncidentBtn').click();" style="margin-top: 14px;">
                + Yeni Bir Sorun Bildir
            </button>
        <?php endif ?>
    </div>
<?php else: ?>
    <div style="display: grid; grid-template-columns: 1fr; gap: 14px;">
        <?php foreach ($incidents as $inc): 
            $isResolved = ($inc['status'] === 'resolved');
            $incId = (int)$inc['id'];
            
            // Öncelik etiketleri
            $sevClass = 'chip-grey';
            $sevText = 'Orta';
            if ($inc['severity'] === 'critical') {
                $sevClass = 'chip-red';
                $sevText = '🚨 Acil / Kritik';
            } elseif ($inc['severity'] === 'high') {
                $sevClass = 'chip-red';
                $sevText = '🔴 Yüksek Öncelik';
            } elseif ($inc['severity'] === 'medium') {
                $sevClass = 'chip-yellow';
                $sevText = '🟡 Orta Öncelik';
            } else {
                $sevClass = 'chip-green';
                $sevText = '🟢 Düşük Öncelik';
            }

            // Oluşma zamanı metni
            $occuredText = 'Bugün oldu';
            if ($inc['time_occured_type'] === 'this_week') {
                $occuredText = 'Bu hafta içinde oldu';
            } elseif ($inc['time_occured_type'] === 'last_week') {
                $occuredText = 'Geçen hafta oldu';
            } elseif ($inc['time_occured_type'] === 'custom' && !empty($inc['custom_date'])) {
                $occuredText = date('d.m.Y', strtotime($inc['custom_date'])) . ' tarihinde oldu';
            }

            // Ekli fotoğrafları çek
            $photos = get_entity_attachments('incident', $incId);
        ?>
            <div class="card" style="margin-bottom: 0; <?= $isResolved ? 'opacity: 0.75;' : ($inc['severity'] === 'critical' ? 'border-left: 6px solid var(--danger);' : '') ?>">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;">
                    <div style="flex: 1 1 260px; min-width: 0;"><?php /* dar ekranda butonlar alta iner, metin sıkışmaz */ ?>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px; flex-wrap: wrap;">
                            <?php if (can('incidents', 'del')): ?><input type="checkbox" class="bulk-pick" name="ids[]" value="<?= $incId ?>" form="bulkDelForm" aria-label="Seç: <?= e($inc['title']) ?>"><?php endif ?>
                            <span class="chip <?= $sevClass ?>"><?= $sevText ?></span>
                            
                            <?php if ($isResolved): ?>
                                <span class="chip chip-green">✓ Çözüldü &amp; Giderildi</span>
                            <?php else: ?>
                                <span class="chip chip-yellow">⏳ İnceleniyor / Beklemede</span>
                            <?php endif ?>

                            <span style="font-size: 13px; font-weight: 600; color: var(--primary);">
                                🏛️ <?= !empty($inc['room_name']) ? e($inc['room_name']) : 'Genel Alan / Bina' ?>
                                <?= !empty($inc['location_desc']) ? ' (' . e($inc['location_desc']) . ')' : '' ?>
                            </span>
                        </div>

                        <h3 style="font-size: 17px; font-weight: 600; margin-bottom: 6px; color: var(--text-primary);">
                            <?php if ($isOwner): ?><span class="inc-no">#<?= $incId ?></span> <?php endif ?><a class="inc-card-link" href="ariza.php?id=<?= $incId ?>"><?= e($inc['title']) ?></a>
                        </h3>

                        <?php if (!empty($inc['description'])): ?>
                            <p style="font-size: 14px; color: var(--text-secondary); margin-bottom: 8px; white-space: pre-wrap; background: var(--surface-variant); padding: 8px 12px; border-radius: var(--radius);"><?= e($inc['description']) ?></p>
                        <?php endif ?>

                        <!-- ── Ekli Fotoğraflar Galerisi ── -->
                        <?php if ($in && !empty($photos)): // görseller indirme sayılır, yalnız girişli ?>
                            <div style="margin: 10px 0;">
                                <div style="font-size: 12px; font-weight: 600; color: var(--text-secondary); margin-bottom: 6px;">
                                    📷 Ekli Görseller (<?= count($photos) ?> adet - WebDAV arşivinde mevcut):
                                </div>
                                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                    <?php foreach ($photos as $ph): ?>
                                        <a href="image_view.php?id=<?= (int)$ph['id'] ?>" target="_blank" title="Büyütmek için tıklayın" style="display: block; border-radius: var(--radius); overflow: hidden; border: 1px solid var(--border);">
                                            <img src="image_view.php?id=<?= (int)$ph['id'] ?>" alt="<?= e($ph['file_name']) ?>" style="width: 80px; height: 80px; object-fit: cover; display: block; transition: transform 0.15s ease;">
                                        </a>
                                    <?php endforeach ?>
                                </div>
                            </div>
                        <?php endif ?>

                        <div style="font-size: 12px; color: var(--text-tertiary); display: flex; gap: 14px; flex-wrap: wrap;">
                            <span>🕒 <strong>Oluşma Zamanı:</strong> <?= e(t($occuredText)) ?></span>
                            <span>👤 <strong>Bildiren:</strong> <?= e($inc['reporter_name']) ?> (<?= date('d.m.Y H:i', strtotime($inc['created_at'])) ?>)</span>
                            <?php if ($isResolved && !empty($inc['resolver_name'])): ?>
                                <span style="color: var(--success); font-weight: 500;">
                                    ✓ <strong>Gideren:</strong> <?= e($inc['resolver_name']) ?> (<?= date('d.m.Y H:i', strtotime($inc['resolved_at'])) ?>)
                                </span>
                            <?php endif ?>
                        </div>

                        <?php if ($isResolved && !empty($inc['resolution_note'])): ?>
                            <div style="font-size: 13px; color: var(--success); margin-top: 6px; background: var(--success-container); color: var(--on-success-container); padding: 6px 10px; border-radius: 4px;">
                                <strong>Çözüm Notu:</strong> <?= e($inc['resolution_note']) ?>
                            </div>
                        <?php endif ?>
                    </div>

                    <!-- Aksiyon Butonları -->
                    <?php if (can('incidents', 'edit') || can('incidents', 'del')): ?>
                        <div style="display: flex; gap: 6px; align-items: center; margin-left: auto;">
                            <?php if (!can('incidents', 'edit')): ?>
                            <?php elseif (!$isResolved): ?>
                                <button 
                                    type="button" 
                                    class="btn btn-success btn-sm resolve-btn"
                                    data-id="<?= (int)$inc['id'] ?>"
                                    data-title="<?= e($inc['title']) ?>"
                                >
                                    ✓ Çözüldü Olarak İşaretle
                                </button>
                            <?php else: ?>
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="reopen_incident">
                                    <input type="hidden" name="incident_id" value="<?= (int)$inc['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Tekrar Aç</button>
                                </form>
                            <?php endif ?>

                            <?php if (can('incidents', 'del')): ?>
                                <form method="post" style="display:inline;" onsubmit="return confirm('Bu arıza kaydı Silinenler bölümüne taşınsın mı?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_incident">
                                    <input type="hidden" name="incident_id" value="<?= (int)$inc['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Sil</button>
                                </form>
                            <?php endif ?>
                        </div>
                    <?php endif ?>
                </div>
            </div>
        <?php endforeach ?>
    </div>
<?php endif ?>
<?php endif ?>

<!-- ── Modal 1: Yeni Arıza Bildirimi Modalı (Dosya Yükleme Destekli) ── -->
<?php if ($in): ?>
<div class="modal-backdrop" id="addIncidentModal">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <h3 class="modal-title">Yeni Arıza / Sorun Bildirimi</h3>
            <button class="modal-close-btn" type="button" id="closeAddIncModal">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_incident">

            <div class="modal-body">
                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_inc_room">Salon / Derslik</label>
                        <select class="form-select" id="field_inc_room" name="room_id">
                            <option value="">Genel Alan / Bina / Koridor</option>
                            <?php foreach ($rooms as $rm): ?>
                                <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="field_inc_location">Konum / Ekipman Detayı</label>
                        <input type="text" class="form-control" id="field_inc_location" name="location_desc" placeholder="Örn: Giriş Kapısı Kilidi, Klima, Projeksiyon">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_inc_title">Arıza / Sorun Başlığı *</label>
                    <input type="text" class="form-control" id="field_inc_title" name="title" placeholder="Örn: Kapı Kolu Kırık, Kapanmıyor" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_inc_severity">Önem / Aciliyet Derecesi *</label>
                        <select class="form-select" id="field_inc_severity" name="severity">
                            <option value="medium">🟡 Orta (Kullanımı kısmen etkiliyor)</option>
                            <option value="high">🔴 Yüksek (Derse/etkinliğe engel oluyor)</option>
                            <option value="critical">🚨 Acil / Kritik (Acil müdahale gerekli)</option>
                            <option value="low">🟢 Düşük (Küçük estetik / acil olmayan)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="field_inc_time_type">Oluşma Zamanı *</label>
                        <select class="form-select" id="field_inc_time_type" name="time_occured_type">
                            <option value="today">Bugün oldu</option>
                            <option value="this_week">Bu hafta içinde oldu</option>
                            <option value="last_week">Geçen hafta oldu</option>
                            <option value="custom">Belirli bir tarihte oldu</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" id="group_custom_date" style="display: none;">
                    <label class="form-label" for="field_custom_date">Olayın Gerçekleştiği Tarih</label>
                    <input type="date" class="form-control" id="field_custom_date" name="custom_date" value="<?= date('Y-m-d') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_inc_desc">Ayrıntılı Açıklama / Not</label>
                    <textarea class="form-control" id="field_inc_desc" name="description" rows="3" placeholder="Örn: Kapı dili sıkışmış, anahtarla bile açılırken zorlanıyor. Teknik ekibin bakması gerekiyor."></textarea>
                </div>

                <!-- ── Görsel Yükleme Alanı ── -->
                <div class="form-group">
                    <label class="form-label" for="field_photos">
                        📷 Sorun ile İlgili Görseller / Fotoğraflar 
                        <span style="font-weight: normal; color: var(--text-tertiary);">(İsteğe bağlı, çoklu seçim yapabilirsiniz)</span>
                    </label>
                    <input 
                        type="file" 
                        class="form-control" 
                        id="field_photos" 
                        name="photos[]" 
                        multiple 
                        accept="image/jpeg,image/png,image/webp,image/gif"
                    >
                    <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 4px;">
                        Yüklenen görseller otomatik olarak <code>/logs/gorseller/kayit_{id}_{tarih}/</code> klasöründe arşivlenir ve WebDAV uzak sunucusuna aktarılır.
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelAddInc">İptal</button>
                <button type="submit" class="btn btn-primary">Arıza Kaydını &amp; Görselleri Yükle</button>
            </div>
        </form>
    </div>
</div>

<?php if (!$isList): ?>
<!-- ── Modal 2: Çözüldü İşaretleme Modalı ── -->
<div class="modal-backdrop" id="resolveModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Sorunu Çözüldü Olarak İşaretle</h3>
            <button class="modal-close-btn" type="button" id="closeResolveModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="resolve_incident">
            <input type="hidden" name="incident_id" id="resolve_inc_id" value="0">

            <div class="modal-body">
                <p style="margin-bottom: 14px; font-size: 14px; color: var(--text-secondary);">
                    İlgili arıza: <strong id="resolveIncTitle" style="color: var(--text-primary);">-</strong>
                </p>

                <div class="form-group">
                    <label class="form-label" for="resolution_note">Yapılan İşlem / Çözüm Notu</label>
                    <textarea class="form-control" id="resolution_note" name="resolution_note" rows="2" placeholder="Örn: Yeni kapı kolu ve kilit takıldı, kontrol edildi."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelResolve">İptal</button>
                <button type="submit" class="btn btn-success">Giderildi Olarak Kaydet</button>
            </div>
        </form>
    </div>
</div>
<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Ekle Modal
    const addModal = document.getElementById('addIncidentModal');
    // Toplu silme: seçim sayısına göre düğmeyi aç/kapat
    const bulkForm = document.getElementById('bulkDelForm');
    if (bulkForm) {
        const picks = () => document.querySelectorAll('.bulk-pick');
        const sync = () => { const n = [...picks()].filter(c => c.checked).length; const b = document.getElementById('bulkDelBtn'); b.disabled = !n; b.textContent = n ? `${T('Seçilenleri sil')} (${n})` : T('Seçilenleri sil'); };
        document.getElementById('bulkAll').addEventListener('change', e => { picks().forEach(c => c.checked = e.target.checked); sync(); });
        picks().forEach(c => c.addEventListener('change', sync));
    }

    const openAddBtn = document.getElementById('openAddIncidentBtn');
    const closeAddBtn = document.getElementById('closeAddIncModal');
    const cancelAddBtn = document.getElementById('btnCancelAddInc');
    const timeTypeSelect = document.getElementById('field_inc_time_type');
    const customDateGroup = document.getElementById('group_custom_date');

    if (timeTypeSelect) {
        timeTypeSelect.addEventListener('change', function () {
            customDateGroup.style.display = (this.value === 'custom') ? 'block' : 'none';
        });
    }

    if (openAddBtn) openAddBtn.addEventListener('click', function () { addModal.classList.add('show'); });
    if (closeAddBtn) closeAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });
    if (cancelAddBtn) cancelAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });

    // Çözüldü Modal
    const resolveModal = document.getElementById('resolveModal');
    const closeResolveBtn = document.getElementById('closeResolveModal');
    const cancelResolveBtn = document.getElementById('btnCancelResolve');

    document.querySelectorAll('.resolve-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('resolve_inc_id').value = btn.dataset.id;
            document.getElementById('resolveIncTitle').textContent = btn.dataset.title;
            document.getElementById('resolution_note').value = '';
            resolveModal.classList.add('show');
        });
    });

    if (closeResolveBtn) closeResolveBtn.addEventListener('click', function () { resolveModal.classList.remove('show'); });
    if (cancelResolveBtn) cancelResolveBtn.addEventListener('click', function () { resolveModal.classList.remove('show'); });
});
</script>
<?php endif ?>

<?php page_foot(); ?>
