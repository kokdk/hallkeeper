<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/xlsx.php';
require __DIR__ . '/_private/src/sync_service.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
require_login();   // raporlar indirme/dışa aktarma içerir: ziyaretçiye hiç açılmaz
require_view('reports');

$uid = (int)$_SESSION['uid'];
$role = $_SESSION['role'] ?? 'editor';
$isAdmin = ($role === 'admin');
$canApprove = can('reports', 'edit');

// Bildirimleri okundu yap
mark_notifications_read($uid, ['report_request', 'report_ready', 'report_rejected']);

$rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();
$success = '';
$errors = [];
$action = $_POST['action'] ?? '';

// ── POST İŞLEMLERİ ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Yeni Rapor Talep Et (Kullanıcı / Editör)
    if ($action === 'request_report') {
        require_can('reports', 'add');
        $room_id   = !empty($_POST['room_id']) ? (int)$_POST['room_id'] : null;
        $date_from = trim((string)($_POST['date_from'] ?? ''));
        $date_to   = trim((string)($_POST['date_to'] ?? ''));
        $note      = trim((string)($_POST['note'] ?? ''));

        if ($date_from === '' || $date_to === '') {
            $errors[] = 'Lütfen başlangıç ve bitiş tarihlerini eksiksiz giriniz.';
        } elseif (!valid_date($date_from) || !valid_date($date_to)) {
            $errors[] = 'Tarihleri geçerli biçimde giriniz.';
        } elseif ($date_from > $date_to) {
            $errors[] = 'Başlangıç tarihi bitiş tarihinden sonra olamaz.';
        } elseif ((new DateTimeImmutable($date_from))->diff(new DateTimeImmutable($date_to))->days > 366) {
            $errors[] = 'Rapor aralığı en fazla 1 yıl olabilir.';
        } elseif ($room_id !== null && !room_exists($room_id)) {
            $errors[] = 'Seçilen salon bulunamadı.';
        } elseif (mb_strlen($note) > 500) {
            $errors[] = 'Not en fazla 500 karakter olabilir.';
        } else {
            // Çift tıklamada iki istek aynı anda gelir: kullanıcı başına kilitle, aynı bekleyen talebi ikinci kez açma
            db()->query("SELECT GET_LOCK(CONCAT('report_request_', " . $uid . "), 5)");
            $dupSt = db()->prepare("SELECT id FROM reports WHERE requested_by = ? AND status = 'pending' AND room_id <=> ? AND date_from = ? AND date_to = ? LIMIT 1");
            $dupSt->execute([$uid, $room_id, $date_from, $date_to]);
            $dupId = $dupSt->fetchColumn();
        }
        if (!$errors && $dupId !== false) {
            db()->query("SELECT RELEASE_LOCK(CONCAT('report_request_', " . $uid . "))");
            $errors[] = 'Bu salon ve tarih aralığı için bekleyen bir talebiniz zaten var.';
        } elseif (!$errors) {
            $st = db()->prepare("INSERT INTO reports (requested_by, room_id, date_from, date_to, status, note) VALUES (?, ?, ?, ?, 'pending', ?)");
            $st->execute([$uid, $room_id, $date_from, $date_to, $note ?: null]);
            $reportId = (int)db()->lastInsertId();
            db()->query("SELECT RELEASE_LOCK(CONCAT('report_request_', " . $uid . "))");

            $roomName = t('Tüm Salonlar');
            if ($room_id) {
                foreach ($rooms as $rm) {
                    if ((int)$rm['id'] === $room_id) { $roomName = $rm['name']; break; }
                }
            }

            // Yöneticilere bildirim gönder
            $uname = $_SESSION['username'] ?? 'Bir kullanıcı';
            notify_all_admins('report_request', $reportId, "Yeni rapor talebi: {$uname} tarafından «{$roomName}» ({$date_from} — {$date_to}) için talep edildi.");
            audit('report_request', 'reports', ['report_id' => $reportId, 'room' => $roomName, 'from' => $date_from, 'to' => $date_to]);

            // GeneralLog.txt'ye yaz
            append_general_log('RAPOR_TALEP', $uname, "Rapor Talep Edildi: «{$roomName}» ({$date_from} — {$date_to})", ['rapor_id' => $reportId]);

            $success = 'Rapor talebiniz yöneticiye iletildi. Onaylanıp şifrelenene kadar durumu «Üzerinde Çalışılıyor» olarak kalacaktır.';
        }
    }

    // 2. Raporu Onayla, Excel Şifresi Belirle ve WebDAV'a Senkronize Et (Sadece Admin)
    if ($action === 'approve_report' && $canApprove) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $password = trim((string)($_POST['file_password'] ?? ''));

        if ($reportId <= 0) {
            $errors[] = 'Geçersiz rapor ID.';
        } elseif (strlen($password) < 4) {
            $errors[] = 'Excel dosyasını korumak için en az 4 karakterli bir şifre belirlemelisiniz.';
        } elseif (strlen($password) > 40) {
            // Şifrelenmiş hali file_password VARCHAR(100) sütununa sığmalı
            $errors[] = 'Dosya şifresi en fazla 40 karakter olabilir.';
        } else {
            // Rapor detayını çek
            $repSt = db()->prepare("SELECT r.*, u.username, u.email FROM reports r JOIN users u ON u.id = r.requested_by WHERE r.id = ?");
            $repSt->execute([$reportId]);
            $rep = $repSt->fetch();

            if (!$rep) {
                $errors[] = 'Rapor bulunamadı.';
            } elseif ($rep['status'] !== 'pending') {
                $errors[] = 'Bu rapor talebi zaten işlenmiş.';
            } else {
                // 1. Verileri topla: talep edilen tarih aralığındaki her ders/etkinlik günü (geçici değişiklikler dahil)
                $roomSort = [];
                foreach ($rooms as $rm) $roomSort[(int)$rm['id']] = (int)$rm['sort_no'];
                $scheduleRows = [];
                foreach (schedule_occurrences(db(), new DateTimeImmutable($rep['date_from']), new DateTimeImmutable($rep['date_to'])) as $o) {
                    if (!empty($rep['room_id']) && (int)$o['room_id'] !== (int)$rep['room_id']) continue;
                    $scheduleRows[] = $o;
                }
                usort($scheduleRows, fn($a, $b) => [$a['date'], $roomSort[(int)$a['room_id']] ?? 0, (string)$a['start_time']] <=> [$b['date'], $roomSort[(int)$b['room_id']] ?? 0, (string)$b['start_time']]);

                // 2. Excel tablosunu hazırla
                $xlsx = new SimpleXlsx();
                $headers = [
                    'ID',
                    'Salon / Derslik',
                    'Program Türü',
                    'Tarih',
                    'Başlangıç Saati',
                    'Bitiş Saati',
                    'Ders / Etkinlik Başlığı',
                    'Eğitmen / Sorumlu',
                    'Durum',
                    'Açıklama / Not'
                ];
                $headers = array_map('t', $headers);

                $excelRows = [];
                foreach ($scheduleRows as $row) {
                    $kindText = t(($row['kind'] === 'weekly') ? 'Haftalık Düzenli' : 'Özel Etkinlik');
                    $dayOrDate = date('d.m.Y', strtotime($row['date'])) . ' ' . (LONG[(int)date('N', strtotime($row['date']))] ?? '');

                    $statusText = t(($row['status'] === 'verified') ? 'Onaylandı' : (($row['status'] === 'review') ? 'Teyit Bekliyor' : 'İptal'));
                    if (!empty($row['is_cancelled_today'])) {
                        $statusText = t('Bu gün iptal (%s)', (string)$row['override_reason']);
                    } elseif (!empty($row['is_relocated_today'])) {
                        $statusText .= ' / ' . t('Geçici değişiklik') . (!empty($row['original_room_name']) ? ' ' . t('(asıl salon: %s)', $row['original_room_name']) : '');
                    }

                    $excelRows[] = [
                        $row['id'],
                        $row['room'],
                        $kindText,
                        $dayOrDate,
                        $row['start_time'] ? substr($row['start_time'], 0, 5) : '',
                        $row['end_time'] ? substr($row['end_time'], 0, 5) : '',
                        $row['title'],
                        $row['instructor'] ?? '',
                        $statusText,
                        $row['note'] ?? ''
                    ];
                }

                $sheetTitle = t('Salon Etkinlik Raporu');
                $xlsx->addSheet($sheetTitle, $headers, $excelRows);
                $xlsxBinary = $xlsx->generate();

                // 3. Şifreli ZIP Arşivi Oluştur
                $token = bin2hex(random_bytes(24));
                $safeRoom = !empty($rep['room_id']) ? 'salon_' . $rep['room_id'] : 'tum_salonlar';
                $innerExcelName = "etkinlik_raporu_{$safeRoom}_{$rep['date_from']}_{$rep['date_to']}.xlsx";
                $zipFilename = "rapor_{$token}.zip";
                
                $storageDir = __DIR__ . '/_private/storage/reports/';
                $destPath = $storageDir . $zipFilename;

                if (create_protected_report_file($xlsxBinary, $innerExcelName, $password, $destPath, $zipError)) {
                    // Rapor tablosunu güncelle
                    // Aynı anda iki onay gelirse yalnızca ilki geçerli olur
                    $upSt = db()->prepare("UPDATE reports SET status='ready', file_password=?, file_token=?, file_name=?, processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'");
                    $upSt->execute([encrypt_secret($password), $token, $zipFilename, $uid, $reportId]);
                    if ($upSt->rowCount() === 0) {
                        @unlink($destPath);
                        $errors[] = 'Bu rapor talebi zaten işlenmiş.';
                    } else {

                    // 4. Klasörleme & WebDAV Senkronizasyonu
                    $roomLabel = t('Tüm Salonlar');
                    if (!empty($rep['room_id'])) {
                        foreach ($rooms as $rm) {
                            if ((int)$rm['id'] === (int)$rep['room_id']) { $roomLabel = $rm['name']; break; }
                        }
                    }
                    $adminUname = $_SESSION['username'] ?? 'admin';
                    bundle_and_sync_report(
                        $reportId,
                        $rep['username'] ?? 'Kullanici',
                        $rep['date_from'],
                        $rep['date_to'],
                        $roomLabel,
                        $xlsxBinary,
                        $destPath,
                        $password,
                        $adminUname
                    );

                    // Talep eden kullanıcıya bildirim gönder
                    add_notification((int)$rep['requested_by'], 'report_ready', $reportId, "«{$innerExcelName}» raporunuz onaylandı ve hazırlandı. Dosya şifresini Raporlar sayfasında görebilirsiniz.");
                    audit('report_approved', 'reports', ['report_id' => $reportId, 'file' => $zipFilename]);

                    $success = "Rapor başarıyla oluşturuldu, şifrelendi, klasörlendi ve WebDAV servisine aktarıldı.";
                    }
                } else {
                    error_log('report #' . $reportId . ' file not saved: ' . $zipError);
                    append_general_log('RAPOR_HATA', $_SESSION['username'] ?? 'admin', "Rapor dosyası kaydedilemedi (#{$reportId})", ['neden' => (string)$zipError]);
                    $errors[] = 'Rapor dosyası kaydedilirken bir hata oluştu.';
                }
            }
        }
    }

    // 3. Raporu Reddet (Sadece Admin)
    if ($action === 'reject_report' && $canApprove) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $reason = trim((string)($_POST['admin_note'] ?? ''));

        if ($reportId > 0) {
            $repSt = db()->prepare("SELECT requested_by FROM reports WHERE id=?");
            $repSt->execute([$reportId]);
            $rep = $repSt->fetch();

            // Yalnızca bekleyen talep reddedilebilir (hazır raporun durumu bozulmasın)
            $rejSt = db()->prepare("UPDATE reports SET status='rejected', admin_note=?, processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'");
            $rejSt->execute([$reason !== '' ? mb_substr($reason, 0, 500) : null, $uid, $reportId]);

            if ($rejSt->rowCount() === 0) {
                $errors[] = 'Bu rapor talebi zaten işlenmiş veya bulunamadı.';
            } else {
                if ($rep) {
                    add_notification((int)$rep['requested_by'], 'report_rejected', $reportId, "Rapor talebiniz reddedildi." . ($reason ? " Açıklama: {$reason}" : ''));
                }
                audit('report_rejected', 'reports', ['report_id' => $reportId, 'reason' => $reason]);
                append_general_log('RAPOR_RED', $_SESSION['username'] ?? 'admin', "Rapor Talebi Reddedildi (#{$reportId})", ['neden' => $reason]);
                $success = 'Rapor talebi reddedildi.';
            }
        }
    }
}

// ── Raporları Listele ──
if ($isAdmin || $canApprove) {
    $reports = db()->query("SELECT r.*, u.username AS req_user, rm.name AS room_name, p.username AS proc_user FROM reports r JOIN users u ON u.id = r.requested_by LEFT JOIN rooms rm ON rm.id = r.room_id LEFT JOIN users p ON p.id = r.processed_by ORDER BY r.id DESC")->fetchAll();
} else {
    $st = db()->prepare("SELECT r.*, u.username AS req_user, rm.name AS room_name, p.username AS proc_user FROM reports r JOIN users u ON u.id = r.requested_by LEFT JOIN rooms rm ON rm.id = r.room_id LEFT JOIN users p ON p.id = r.processed_by WHERE r.requested_by = ? ORDER BY r.id DESC");
    $st->execute([$uid]);
    $reports = $st->fetchAll();
}

$dav = new WebDavClient();
$davStatus = $dav->isEnabled();

page_head('Raporlar', 'reports');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Raporlar &amp; Çıktılar</h1>
        <div class="page-subtitle">Aylık program dökümleri ve Excel arşivi</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if (can('logs', 'view')): ?>
            <a class="btn btn-secondary" href="view_logs.php">
                📜 Günlüğü İncele
            </a>
        <?php endif ?>
        <?php if (can('reports', 'add')): ?>
        <button class="btn btn-primary" type="button" id="openReqModalBtn">
            + Yeni Rapor Talebi
        </button>
        <?php endif ?>
    </div>
</div>

<?php if (can('webdav', 'view')): ?>
    <div class="card" style="padding: 12px 16px; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--surface-variant);">
        <div style="display: flex; align-items: center; gap: 8px; font-size: 13px;">
            <span>🌐 <strong>WebDAV Senkronizasyon Durumu:</strong></span>
            <?php if ($davStatus): ?>
                <span class="chip chip-green chip-sm">Aktif (Otomatik Senkronizasyon Açık)</span>
            <?php else: ?>
                <span class="chip chip-yellow chip-sm">Pasif (Dosyalar yerel /logs/ dizininde saklanıyor)</span>
            <?php endif ?>
        </div>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Yapılandırma: <code>_private/config.php</code>
        </span>
    </div>
<?php endif ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<!-- ── Rapor Listesi ── -->
<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Talep Eden</th>
                    <th>Salon</th>
                    <th>Tarih Aralığı</th>
                    <th>Durum</th>
                    <th>Dosya Şifresi</th>
                    <th>Talep Zamanı</th>
                    <th style="text-align: right;">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($reports)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 36px; color: var(--text-secondary);">
                            Henüz herhangi bir rapor talebi bulunmamaktadır.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($reports as $rp): ?>
                        <tr>
                            <td>#<?= (int)$rp['id'] ?></td>
                            <td><strong><?= e($rp['req_user']) ?></strong></td>
                            <td><?= !empty($rp['room_name']) ? e($rp['room_name']) : '<em>Tüm Salonlar</em>' ?></td>
                            <td><?= date('d.m.Y', strtotime($rp['date_from'])) ?> — <?= date('d.m.Y', strtotime($rp['date_to'])) ?></td>
                            <td>
                                <?php if ($rp['status'] === 'pending'): ?>
                                    <span class="chip chip-yellow">⏳ Üzerinde Çalışılıyor</span>
                                <?php elseif ($rp['status'] === 'ready'): ?>
                                    <span class="chip chip-green">✓ İndirilebilir &amp; Arşivlendi</span>
                                <?php elseif ($rp['status'] === 'rejected'): ?>
                                    <span class="chip chip-red">✕ Reddedildi</span>
                                <?php else: ?>
                                    <span class="chip chip-grey"><?= e($rp['status']) ?></span>
                                <?php endif ?>
                            </td>
                            <td>
                                <?php $filePw = ($rp['status'] === 'ready') ? decrypt_secret($rp['file_password'] ?? null) : ''; ?>
                                <?php if ($filePw !== ''): ?>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <code style="background: var(--surface-variant); padding: 2px 6px; border-radius: 4px; font-weight: bold; color: var(--primary);">
                                            <?= e($filePw) ?>
                                        </code>
                                    </div>
                                <?php else: ?>
                                    <span style="color: var(--text-tertiary);">-</span>
                                <?php endif ?>
                            </td>
                            <td style="font-size: 13px; color: var(--text-secondary);">
                                <?= date('d.m.Y H:i', strtotime($rp['requested_at'])) ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <?php if ($rp['status'] === 'ready' && !empty($rp['file_token']) && ($isAdmin || (int)$rp['requested_by'] === $uid)): ?>
                                    <a class="btn btn-success btn-sm" href="report_download.php?id=<?= (int)$rp['id'] ?>&amp;token=<?= e($rp['file_token']) ?>">
                                        📥 Excel İndir (.zip)
                                    </a>
                                <?php elseif ($rp['status'] === 'pending' && $canApprove): ?>
                                    <button 
                                        type="button" 
                                        class="btn btn-primary btn-sm approve-btn"
                                        data-id="<?= (int)$rp['id'] ?>"
                                        data-title="<?= e((!empty($rp['room_name']) ? $rp['room_name'] : t('Tüm Salonlar')) . ' (' . $rp['date_from'] . ' - ' . $rp['date_to'] . ')') ?>"
                                    >
                                        ✓ Onayla &amp; Şifre Belirle
                                    </button>
                                    <button 
                                        type="button" 
                                        class="btn btn-danger btn-sm reject-btn"
                                        data-id="<?= (int)$rp['id'] ?>"
                                    >
                                        Reddet
                                    </button>
                                <?php elseif ($rp['status'] === 'pending'): ?>
                                    <span style="font-size: 12px; color: var(--text-secondary); font-style: italic;">
                                        Yönetici Onayı Bekleniyor
                                    </span>
                                <?php elseif ($rp['status'] === 'rejected' && !empty($rp['admin_note'])): ?>
                                    <span style="font-size: 12px; color: var(--danger);" title="<?= e($rp['admin_note']) ?>">
                                        Neden: <?= e(mb_strimwidth($rp['admin_note'], 0, 20, '...')) ?>
                                    </span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                <?php endif ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (can('reports', 'add')): ?>
<!-- ── Modal 1: Rapor Talep Formu (Kullanıcı) ── -->
<div class="modal-backdrop" id="reqModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Yeni Excel Raporu Talep Et</h3>
            <button class="modal-close-btn" type="button" id="closeReqModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="request_report">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="req_room">Salon / Derslik Seçimi *</label>
                    <select class="form-select" id="req_room" name="room_id">
                        <option value="">Tüm Salonlar ve Derslikler</option>
                        <?php foreach ($rooms as $rm): ?>
                            <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="req_date_from">Başlangıç Tarihi *</label>
                        <input type="date" class="form-control" id="req_date_from" name="date_from" value="<?= date('Y-m-01') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="req_date_to">Bitiş Tarihi *</label>
                        <input type="date" class="form-control" id="req_date_to" name="date_to" value="<?= date('Y-m-t') ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="req_note">Talep Notu / Gerekçe (İsteğe Bağlı)</label>
                    <textarea class="form-control" id="req_note" name="note" rows="2" placeholder="Örn: Ay sonu kültür sanat komisyonu toplantısı için döküm."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelReq">İptal</button>
                <button type="submit" class="btn btn-primary">Talebi Gönder</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<?php if ($canApprove): ?>
<!-- ── Modal 2: Admin Şifre Belirleme & Onay Modalı ── -->
<div class="modal-backdrop" id="approveModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Raporu Onayla, Şifrele &amp; WebDAV'a Aktar</h3>
            <button class="modal-close-btn" type="button" id="closeApproveModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="approve_report">
            <input type="hidden" name="report_id" id="approve_report_id" value="0">

            <div class="modal-body">
                <p style="margin-bottom: 16px; color: var(--text-secondary); font-size: 14px;">
                    Seçilen rapor: <strong id="approveReportInfo" style="color: var(--text-primary);">-</strong>
                </p>
                <div class="alert alert-info" style="font-size: 13px;">
                    ℹ️ Belirleyeceğiniz bu şifre doğrudan Excel dosyasının arşivine uygulanır. Rapor ayrıca <code>/logs/raporlar/{kullanici}_{tarih}_{id}/</code> klasörüne log dosyasıyla birlikte kaydedilir ve WebDAV sunucusuna aktarılır.
                </div>

                <div class="form-group">
                    <label class="form-label" for="file_password">Excel Dosyası İçin Şifre * (En az 4 karakter)</label>
                    <input 
                        type="text" 
                        class="form-control" 
                        id="file_password" 
                        name="file_password" 
                        placeholder="Örn: Salon2026! veya 1234" 
                        minlength="4" 
                        maxlength="40" 
                        required
                    >
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelApprove">İptal</button>
                <button type="submit" class="btn btn-primary">Şifreyi Kaydet, Raporu Üret &amp; Arşivle</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Modal 3: Admin Reddetme Modalı ── -->
<div class="modal-backdrop" id="rejectModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Rapor Talebini Reddet</h3>
            <button class="modal-close-btn" type="button" id="closeRejectModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="reject_report">
            <input type="hidden" name="report_id" id="reject_report_id" value="0">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="reject_note">Reddedilme Nedeni / Açıklama</label>
                    <textarea class="form-control" id="reject_note" name="admin_note" rows="3" placeholder="Örn: İstenen tarih aralığı uygun değil." required></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelReject">İptal</button>
                <button type="submit" class="btn btn-danger">Talebi Reddet</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // 1. Talep Modalı
    const reqModal = document.getElementById('reqModal');
    const openReqBtn = document.getElementById('openReqModalBtn');
    const closeReqBtn = document.getElementById('closeReqModal');
    const cancelReqBtn = document.getElementById('btnCancelReq');

    if (openReqBtn) openReqBtn.addEventListener('click', function () { reqModal.classList.add('show'); });
    if (closeReqBtn) closeReqBtn.addEventListener('click', function () { reqModal.classList.remove('show'); });
    if (cancelReqBtn) cancelReqBtn.addEventListener('click', function () { reqModal.classList.remove('show'); });

    // 2. Onay Modalı
    const approveModal = document.getElementById('approveModal');
    const closeApproveBtn = document.getElementById('closeApproveModal');
    const cancelApproveBtn = document.getElementById('btnCancelApprove');

    document.querySelectorAll('.approve-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('approve_report_id').value = btn.dataset.id;
            document.getElementById('approveReportInfo').textContent = btn.dataset.title;
            document.getElementById('file_password').value = '';
            approveModal.classList.add('show');
        });
    });

    if (closeApproveBtn) closeApproveBtn.addEventListener('click', function () { approveModal.classList.remove('show'); });
    if (cancelApproveBtn) cancelApproveBtn.addEventListener('click', function () { approveModal.classList.remove('show'); });

    // 3. Reddet Modalı
    const rejectModal = document.getElementById('rejectModal');
    const closeRejectBtn = document.getElementById('closeRejectModal');
    const cancelRejectBtn = document.getElementById('btnCancelReject');

    document.querySelectorAll('.reject-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('reject_report_id').value = btn.dataset.id;
            rejectModal.classList.add('show');
        });
    });

    if (closeRejectBtn) closeRejectBtn.addEventListener('click', function () { rejectModal.classList.remove('show'); });
    if (cancelRejectBtn) cancelRejectBtn.addEventListener('click', function () { rejectModal.classList.remove('show'); });
});
</script>

<?php page_foot(); ?>
