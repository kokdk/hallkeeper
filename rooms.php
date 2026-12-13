<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Salon ekleme / düzenleme / silme yalnızca config.php'deki 'room_manager' hesabına açık
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
if (!can_manage_rooms()) not_found();

$errors = [];
$success = '';
$action = (string)($_POST['action'] ?? '');

// ── POST İşlemleri (Salon Ekle / Düzenle / Sil) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Yeni Salon Ekle
    if ($action === 'add_room') {
        require_can('rooms', 'add');
        $name    = trim((string)($_POST['name'] ?? ''));
        $sort_no = (int)($_POST['sort_no'] ?? 0);

        if ($name === '') {
            $errors[] = 'Salon adı boş bırakılamaz.';
        } elseif (mb_strlen($name) > 40) {
            $errors[] = 'Salon adı en fazla 40 karakter olabilir.';
        }

        if ($sort_no > 255) {
            $errors[] = 'Sıra numarası en fazla 255 olabilir.';
        }

        if (empty($errors)) {
            try {
                // Mevcut en büyük ID'yi bularak sonraki ID'yi ata
                $nextId = (int)db()->query("SELECT COALESCE(MAX(id), 0) + 1 FROM rooms")->fetchColumn();
                if ($nextId > 255) {
                    throw new \RuntimeException('Salon sayısı sınırına (255) ulaşıldı.');
                }
                if ($sort_no <= 0) {
                    $sort_no = min($nextId, 255);
                }

                $st = db()->prepare("INSERT INTO rooms (id, name, sort_no) VALUES (?, ?, ?)");
                $st->execute([$nextId, $name, $sort_no]);

                audit('room_add', 'rooms', ['id' => $nextId, 'name' => $name, 'sort_no' => $sort_no]);
                $success = t('«%s» salonu başarıyla oluşturuldu.', $name);
            } catch (\PDOException $ex) { // PDOException de RuntimeException'dır; önce yakalanmalı
                if ($ex->getCode() == 23000) {
                    $errors[] = 'Bu isimde bir salon zaten mevcut. Lütfen farklı bir isim giriniz.';
                } else {
                    error_log('DB hatasi: ' . $ex->getMessage()); $errors[] = 'Kayıt sırasında bir hata oluştu.';
                }
            } catch (\RuntimeException $ex) {
                $errors[] = $ex->getMessage();
            }
        }
    }

    // 2. Salon Düzenle
    if ($action === 'edit_room') {
        require_can('rooms', 'edit');
        $id      = (int)($_POST['id'] ?? 0);
        $name    = trim((string)($_POST['name'] ?? ''));
        $sort_no = (int)($_POST['sort_no'] ?? 0);

        if ($id <= 0) {
            $errors[] = 'Geçersiz salon ID.';
        }
        if ($name === '') {
            $errors[] = 'Salon adı boş bırakılamaz.';
        } elseif (mb_strlen($name) > 40) {
            $errors[] = 'Salon adı en fazla 40 karakter olabilir.';
        }
        if ($sort_no < 0 || $sort_no > 255) {
            $errors[] = 'Sıra numarası 0 ile 255 arasında olmalıdır.';
        }

        if (empty($errors)) {
            try {
                $st = db()->prepare("UPDATE rooms SET name = ?, sort_no = ? WHERE id = ?");
                $st->execute([$name, $sort_no, $id]);

                audit('room_edit', 'rooms', ['id' => $id, 'name' => $name, 'sort_no' => $sort_no]);
                $success = t('«%s» salonu başarıyla güncellendi.', $name);
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'Bu isimde bir salon zaten mevcut.';
                } else {
                    error_log('DB hatasi: ' . $ex->getMessage()); $errors[] = 'Kayıt sırasında bir hata oluştu.';
                }
            }
        }
    }

    // 3. Salon Sil
    if ($action === 'delete_room') {
        require_can('rooms', 'del');
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            $errors[] = 'Geçersiz salon ID.';
        } else {
            // Salona bağlı ders/etkinlik kontrolü
            $cnt = db()->prepare("SELECT (SELECT COUNT(*) FROM schedule WHERE room_id = ?), (SELECT COUNT(*) FROM incidents WHERE room_id = ?), (SELECT COUNT(*) FROM schedule_overrides WHERE new_room_id = ? AND override_date >= CURDATE())");
            $cnt->execute([$id, $id, $id]);
            [$schedCount, $incCount, $ovCount] = array_map('intval', $cnt->fetch(PDO::FETCH_NUM));

            if ($schedCount > 0) {
                $errors[] = "Bu salona ait $schedCount adet aktif ders/etkinlik kaydı bulunmaktadır. Salonu silmeden önce lütfen bu dersleri başka bir salona taşıyın veya silin.";
            } elseif ($ovCount > 0) {
                $errors[] = "Bu salona geçici olarak taşınmış $ovCount adet ileri tarihli ders var. Önce bu geçici değişiklikleri kaldırın.";
            } elseif ($incCount > 0) {
                $errors[] = "Bu salona ait $incCount adet arıza/sorun kaydı bulunmaktadır. Önce arıza kayıtlarını temizlemelisiniz.";
            } else {
                try {
                    $prev = db()->prepare("SELECT name FROM rooms WHERE id = ?");
                    $prev->execute([$id]);
                    $roomName = (string)$prev->fetchColumn();

                    db()->prepare("DELETE FROM rooms WHERE id = ?")->execute([$id]);
                    audit('room_delete', 'rooms', ['id' => $id, 'name' => $roomName]);
                    $success = "«{$roomName}» salonu sistemden silindi.";
                } catch (\PDOException $ex) {
                    error_log('Salon silme hatasi: ' . $ex->getMessage()); $errors[] = 'Salon silinemedi: bu salona bağlı program veya kayıtlar var.';
                }
            }
        }
    }
}

// Salonları ve ders sayılarını listele
$rooms = db()->query("
    SELECT r.*, 
           (SELECT COUNT(*) FROM schedule s WHERE s.room_id = r.id AND s.status <> 'cancelled') AS active_events,
           (SELECT COUNT(*) FROM incidents i WHERE i.room_id = r.id AND i.status <> 'resolved') AS open_issues
    FROM rooms r 
    ORDER BY r.sort_no ASC, r.id ASC
")->fetchAll();

page_head('Salon & Derslik Yönetimi', 'rooms');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Salon &amp; Derslik Yönetimi</h1>
        <div class="page-subtitle">Kültür merkezindeki salonları ekleyin, düzenleyin veya sıralamasını değiştirin</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="schedule_edit.php" class="btn btn-secondary">← Program Yönetimine Dön</a>
        <?php if (can('rooms', 'add')): ?>
        <button class="btn btn-primary" type="button" id="openAddRoomBtn">
            + Yeni Salon Ekle
        </button>
        <?php endif ?>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th style="width: 80px;">Sıra No</th>
                    <th>Salon / Derslik Adı</th>
                    <th>Aktif Ders / Etkinlik Sayısı</th>
                    <th>Arıza Bildirimi</th>
                    <th style="text-align: right; width: 220px;">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rooms)): ?>
                    <tr>
                        <td colspan="5" style="text-align: center; padding: 36px; color: var(--text-secondary);">
                            Kayıtlı salon bulunmuyor. Yeni bir salon ekleyerek başlayabilirsiniz.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rooms as $rm): ?>
                        <tr>
                            <td>
                                <span class="chip chip-grey" style="font-weight: 700;">#<?= (int)$rm['sort_no'] ?></span>
                            </td>
                            <td>
                                <strong style="font-size: 15px; color: var(--text-primary);"><?= e($rm['name']) ?></strong>
                            </td>
                            <td>
                                <?php if ((int)$rm['active_events'] > 0): ?>
                                    <span class="chip chip-blue chip-sm"><?= (int)$rm['active_events'] ?> Aktif Program</span>
                                <?php else: ?>
                                    <span style="font-size: 13px; color: var(--text-tertiary);">Boş (Program Yok)</span>
                                <?php endif ?>
                            </td>
                            <td>
                                <?php if ((int)$rm['open_issues'] > 0): ?>
                                    <span class="chip chip-red chip-sm"><?= (int)$rm['open_issues'] ?> Açık Arıza</span>
                                <?php else: ?>
                                    <span style="font-size: 13px; color: var(--success);">Sorunsuz</span>
                                <?php endif ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <a href="index.php?v=rooms&amp;room=<?= (int)$rm['id'] ?>" class="btn btn-secondary btn-sm" title="Doluluk Çizelgesini İncele">
                                    Çizelge
                                </a>
                                <?php if (can('rooms', 'edit')): ?>
                                <button 
                                    type="button" 
                                    class="btn btn-secondary btn-sm edit-room-btn"
                                    data-id="<?= (int)$rm['id'] ?>"
                                    data-name="<?= e($rm['name']) ?>"
                                    data-sort="<?= (int)$rm['sort_no'] ?>"
                                >
                                    Düzenle
                                </button>
                                <?php endif ?>
                                <?php if (can('rooms', 'del')): ?>
                                <form method="post" style="display: inline-block; margin-left: 4px;" onsubmit="return confirm('«<?= e($rm['name']) ?>» salonunu silmek istediğinize emin misiniz?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_room">
                                    <input type="hidden" name="id" value="<?= (int)$rm['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Sil</button>
                                </form>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                <?php endif ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ── Salon Ekleme / Düzenleme Modalı ── -->
<div class="modal-backdrop" id="roomModal" aria-hidden="true">
    <div class="modal-box" style="max-width: 480px;">
        <div class="modal-header">
            <h3 class="modal-title" id="roomModalTitle">Yeni Salon Ekle</h3>
            <button class="modal-close-btn" type="button" id="closeRoomModal">&times;</button>
        </div>
        <form method="post" id="roomForm">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" id="room_action" value="add_room">
            <input type="hidden" name="id" id="room_id" value="0">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="room_name">Salon / Derslik Adı *</label>
                    <input 
                        type="text" 
                        class="form-control" 
                        id="room_name" 
                        name="name" 
                        placeholder="Örn: Dans Stüdyosu, Büyük Salon..." 
                        required 
                        maxlength="40"
                    >
                </div>

                <div class="form-group">
                    <label class="form-label" for="room_sort_no">Görünüm Sıra Numarası (Sıralama)</label>
                    <input 
                        type="number" 
                        class="form-control" 
                        id="room_sort_no" 
                        name="sort_no" 
                        placeholder="Örn: 1, 2, 3..." 
                        min="1" 
                        max="255"
                        value="1"
                    >
                    <div style="font-size: 11.5px; color: var(--text-tertiary); margin-top: 3px;">
                        Menülerde ve çizelgelerde hangi sırada görüneceğini belirler (1 en üstte).
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancelRoomModal">İptal</button>
                <button type="submit" class="btn btn-primary" id="saveRoomBtn">Salonu Kaydet</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal       = document.getElementById('roomModal');
    const openAddBtn  = document.getElementById('openAddRoomBtn');
    const closeBtn    = document.getElementById('closeRoomModal');
    const cancelBtn   = document.getElementById('cancelRoomModal');
    const form        = document.getElementById('roomForm');
    const modalTitle  = document.getElementById('roomModalTitle');
    const actionInput = document.getElementById('room_action');
    const idInput     = document.getElementById('room_id');
    const nameInput   = document.getElementById('room_name');
    const sortInput   = document.getElementById('room_sort_no');

    function openModal() {
        modal.classList.add('show');
    }
    function closeModal() {
        modal.classList.remove('show');
    }

    if (openAddBtn) {
        openAddBtn.addEventListener('click', function () {
            form.reset();
            actionInput.value = 'add_room';
            idInput.value = '0';
            modalTitle.textContent = T('Yeni Salon Ekle');
            openModal();
            setTimeout(() => nameInput.focus(), 100);
        });
    }

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

    document.querySelectorAll('.edit-room-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            actionInput.value = 'edit_room';
            idInput.value = btn.dataset.id;
            nameInput.value = btn.dataset.name;
            sortInput.value = btn.dataset.sort;
            modalTitle.textContent = T('Salonu Düzenle:') + ' ' + btn.dataset.name;
            openModal();
            setTimeout(() => nameInput.focus(), 100);
        });
    });
});
</script>

<?php page_foot(); ?>
