<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
if (!can('program', 'add') && !can('program', 'edit')) not_found();
$canAdd = can('program', 'add');
$canEdit = can('program', 'edit');
$canDel = can('program', 'del');

$errors = [];
$success = '';
$warnings = [];
$action = $_POST['action'] ?? '';

// Odaları listele
$rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();

// ── Form İşlemleri (Ekleme / Güncelleme / Silme) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Silme İşlemi
    if ($action === 'delete') {
        require_can('program', 'del');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $prev = db()->prepare("SELECT * FROM schedule WHERE id=?");
            $prev->execute([$id]);
            $prevData = $prev->fetch();

            trash_delete('schedule', $id);
            audit('schedule_delete', 'schedule', ['id' => $id, 'title' => $prevData['title'] ?? '']);
            $success = 'Program kaydı Silinenler bölümüne taşındı.';
        }
    }

    // 2. Kaydetme İşlemi (Yeni Ekle veya Güncelle)
    if ($action === 'save') {
        $id         = (int)($_POST['id'] ?? 0);
        require_can('program', $id > 0 ? 'edit' : 'add');
        $room_id    = (int)($_POST['room_id'] ?? 0);
        $kind       = (string)($_POST['kind'] ?? 'weekly');
        $weekday    = !empty($_POST['weekday']) ? (int)$_POST['weekday'] : null;
        $start_date = !empty($_POST['start_date']) ? (string)$_POST['start_date'] : null;
        $end_date   = !empty($_POST['end_date']) ? (string)$_POST['end_date'] : null;
        $start_time = !empty($_POST['start_time']) ? substr((string)$_POST['start_time'], 0, 5) . ':00' : null;
        $end_time   = !empty($_POST['end_time']) ? substr((string)$_POST['end_time'], 0, 5) . ':00' : null;
        $title      = trim((string)($_POST['title'] ?? ''));
        $instructor = trim((string)($_POST['instructor'] ?? '')) ?: null;
        $status     = (string)($_POST['status'] ?? 'verified');
        $note       = trim((string)($_POST['note'] ?? '')) ?: null;

        if ($room_id <= 0 || !room_exists($room_id)) $errors[] = 'Lütfen geçerli bir salon / derslik seçiniz.';
        if ($title === '') $errors[] = 'Program başlığı boş bırakılamaz.';
        if (!in_array($kind, ['weekly', 'event'], true)) $errors[] = 'Geçersiz program türü.';
        if (!in_array($status, ['verified', 'review', 'cancelled'], true)) $errors[] = 'Geçersiz durum.';

        if ($kind === 'weekly' && ($weekday === null || $weekday < 1 || $weekday > 7)) {
            $errors[] = 'Haftalık program için lütfen bir gün seçiniz.';
        }
        if ($kind === 'event' && empty($start_date)) {
            $errors[] = 'Özel etkinlik için başlangıç tarihi zorunludur.';
        }
        if (($start_date !== null && !valid_date($start_date)) || ($end_date !== null && !valid_date($end_date))) {
            $errors[] = 'Tarihleri geçerli biçimde giriniz.';
        } elseif ($start_date !== null && $end_date !== null && $end_date < $start_date) {
            $errors[] = 'Bitiş tarihi başlangıç tarihinden önce olamaz.';
        }
        if (($start_time === null) !== ($end_time === null)) {
            $errors[] = 'Başlangıç ve bitiş saatini birlikte giriniz (ya da ikisini de boş bırakınız).';
        } elseif ($start_time !== null && (!valid_time($start_time) || !valid_time($end_time))) {
            $errors[] = 'Saatleri geçerli biçimde giriniz (SS:DD).';
        } elseif ($start_time !== null && $end_time <= $start_time) {
            $errors[] = 'Bitiş saati başlangıç saatinden sonra olmalıdır.';
        }
        if (mb_strlen($title) > 150) $errors[] = 'Program başlığı en fazla 150 karakter olabilir.';
        if ($instructor !== null && mb_strlen($instructor) > 100) $errors[] = 'Eğitmen adı en fazla 100 karakter olabilir.';
        if ($note !== null && mb_strlen($note) > 255) $errors[] = 'Not en fazla 255 karakter olabilir.';

        // Özel etkinlikte gün alanı kullanılmaz; bitiş boşsa tek günlük etkinliktir
        if ($kind === 'event') {
            $weekday = null;
            $end_date = $end_date ?? $start_date;
        }

        if (empty($errors)) {
            if ($id > 0) {
                // Güncelle
                $st = db()->prepare("UPDATE schedule SET room_id=?, kind=?, weekday=?, start_date=?, end_date=?, start_time=?, end_time=?, title=?, instructor=?, status=?, note=? WHERE id=?");
                $st->execute([$room_id, $kind, $weekday, $start_date, $end_date, $start_time, $end_time, $title, $instructor, $status, $note, $id]);
                audit('schedule_edit', 'schedule', ['id' => $id, 'title' => $title, 'room_id' => $room_id]);
                $success = 'Program kaydı başarıyla güncellendi.';
            } else {
                // Yeni Ekle
                $st = db()->prepare("INSERT INTO schedule (room_id, kind, weekday, start_date, end_date, start_time, end_time, title, instructor, status, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([$room_id, $kind, $weekday, $start_date, $end_date, $start_time, $end_time, $title, $instructor, $status, $note, $_SESSION['uid']]);
                $id = (int)db()->lastInsertId();
                audit('schedule_add', 'schedule', ['title' => $title, 'room_id' => $room_id, 'kind' => $kind]);
                $success = 'Yeni program kaydı başarıyla eklendi.';
            }

            // Kayıt engellenmez ama önümüzdeki 1 yıldaki çakışmalar hemen gösterilir
            try {
                foreach (find_conflicts(db(), new DateTimeImmutable('today'), new DateTimeImmutable('today +1 year')) as $c) {
                    if ((int)$c['a']['id'] !== $id && (int)$c['b']['id'] !== $id) continue;
                    $other = ((int)$c['a']['id'] === $id) ? $c['b'] : $c['a'];
                    $warnings[] = t('%s: «%s» ile %s (%s gün, ilki %s)', t(($c['type'] === 'room') ? 'Salon çakışması' : 'Eğitmen çakışması'), $other['title'], $c['time'],
                        count($c['dates']), date('d.m.Y', strtotime($c['dates'][0])));
                }
            } catch (\Throwable $t) {}
        }
    }
}

// ── Filtreleme ──
$filterRoom = !empty($_GET['room']) ? (int)$_GET['room'] : 0;
$filterKind = !empty($_GET['kind']) ? (string)$_GET['kind'] : '';

$query = "SELECT s.*, r.name AS room_name FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE 1=1";
$params = [];
if ($filterRoom > 0) {
    $query .= " AND s.room_id = ?";
    $params[] = $filterRoom;
}
if ($filterKind !== '' && in_array($filterKind, ['weekly', 'event'], true)) {
    $query .= " AND s.kind = ?";
    $params[] = $filterKind;
}
$query .= " ORDER BY r.sort_no ASC, s.weekday ASC, s.start_date ASC, s.start_time ASC";

$stmt = db()->prepare($query);
$stmt->execute($params);
$items = $stmt->fetchAll();

// Kayıtlı tüm eğitmenlerin listesi (Otomatik tamamlama için)
$allInstructors = db()->query("SELECT DISTINCT instructor FROM schedule WHERE instructor IS NOT NULL AND instructor <> '' ORDER BY instructor ASC")->fetchAll(PDO::FETCH_COLUMN);

page_head('Program & Etkinlik Yönetimi', 'schedule_edit');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Program &amp; Etkinlik Yönetimi</h1>
        <div class="page-subtitle">Dersler, haftalık kurslar ve özel salon tahsisleri</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if ($canAdd): ?>
        <button class="btn btn-primary" type="button" id="openAddWeeklyBtn">
            + Haftalık ders ekle
        </button>
        <button class="btn btn-secondary" type="button" id="openAddEventBtn">
            + Tek seferlik etkinlik
        </button>
        <?php endif ?>
        <?php if (can_manage_rooms()): ?>
        <a href="rooms.php" class="btn btn-secondary">
            Salonlar
        </a>
        <?php endif ?>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<?php foreach ($warnings as $w): ?>
    <div class="alert alert-error">⚠️ <?= e(t($w)) ?></div>
<?php endforeach ?>

<!-- Filtre Çubuğu -->
<div class="se-filter">
    <form method="get" class="se-filter-form">
        <div class="se-filter-room">
            <select class="form-select" name="room" aria-label="Salon" onchange="this.form.submit()">
                <option value="0">Tüm Salonlar / Derslikler</option>
                <?php foreach ($rooms as $rm): ?>
                    <option value="<?= (int)$rm['id'] ?>" <?= ($filterRoom === (int)$rm['id']) ? 'selected' : '' ?>>
                        <?= e($rm['name']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="se-filter-kind">
            <select class="form-select" name="kind" aria-label="Program türü" onchange="this.form.submit()">
                <option value="">Tüm Program Türleri</option>
                <option value="weekly" <?= ($filterKind === 'weekly') ? 'selected' : '' ?>>Haftalık Düzenli Kurslar</option>
                <option value="event" <?= ($filterKind === 'event') ? 'selected' : '' ?>>Özel Etkinlik / Tahsis</option>
            </select>
        </div>
        <?php if ($filterRoom > 0 || $filterKind !== ''): ?>
            <a class="btn btn-secondary" href="schedule_edit.php">Filtreyi Temizle</a>
        <?php endif ?>
    </form>
</div>

<!-- Liste Tablosu -->
<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table class="se-table">
            <thead>
                <tr>
                    <th>Salon</th>
                    <th>Tür</th>
                    <th>Zaman / Gün</th>
                    <th>Saat</th>
                    <th>Program Başlığı</th>
                    <th>Eğitmen / Sorumlu</th>
                    <th>Durum</th>
                    <th style="text-align: right;">İşlemler</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 32px; color: var(--text-secondary);">
                            Kayıtlı program bulunamadı.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $it): 
                        $timeStr = $it['start_time'] ? substr($it['start_time'], 0, 5) . ' – ' . ($it['end_time'] ? substr($it['end_time'], 0, 5) : '…') : '-';
                        $datesStr = '';
                        if (!empty($it['start_date']) || !empty($it['end_date'])) {
                            $datesStr = (!empty($it['start_date']) ? date('d.m.Y', strtotime($it['start_date'])) : '') . ' – ' . (!empty($it['end_date']) ? date('d.m.Y', strtotime($it['end_date'])) : '');
                        }
                    ?>
                        <tr>
                            <td data-label="Salon"><strong><?= e($it['room_name']) ?></strong></td>
                            <td data-label="Tür">
                                <?php if ($it['kind'] === 'weekly'): ?>
                                    <span class="chip chip-blue chip-sm">Haftalık</span>
                                <?php else: ?>
                                    <span class="chip chip-green chip-sm">Özel Etkinlik</span>
                                <?php endif ?>
                            </td>
                            <td data-label="Gün / Tarih">
                                <?php if ($it['kind'] === 'weekly'): ?>
                                    <strong><?= !empty($it['weekday']) ? LONG[$it['weekday']] : '-' ?></strong>
                                    <?php if ($datesStr): ?>
                                        <div style="font-size: 11px; color: var(--text-tertiary);"><?= e($datesStr) ?></div>
                                    <?php endif ?>
                                <?php else: ?>
                                    <strong><?= e($datesStr ?: t('Belirtilmedi')) ?></strong>
                                <?php endif ?>
                            </td>
                            <td data-label="Saat"><span style="font-weight: 600; color: var(--primary);"><?= e($timeStr) ?></span></td>
                            <td data-label="Program"><strong><?= e($it['title']) ?></strong></td>
                            <td data-label="Eğitmen"><?= e($it['instructor'] ?? '-') ?></td>
                            <td data-label="Durum">
                                <?php if ($it['status'] === 'verified'): ?>
                                    <span class="chip chip-green chip-sm">Onaylandı</span>
                                <?php elseif ($it['status'] === 'review'): ?>
                                    <span class="chip chip-yellow chip-sm">Teyit Bekliyor</span>
                                <?php else: ?>
                                    <span class="chip chip-red chip-sm">İptal</span>
                                <?php endif ?>
                            </td>
                            <td class="se-actions" style="text-align: right; white-space: nowrap;">
                                <?php if ($canEdit): ?>
                                <button 
                                    type="button" 
                                    class="btn btn-secondary btn-sm edit-record-btn"
                                    data-id="<?= (int)$it['id'] ?>"
                                    data-json="<?= e(json_encode($it)) ?>"
                                >
                                    Düzenle
                                </button>
                                <?php endif ?>
                                <?php if ($canDel): ?>
                                <form method="post" style="display: inline-block; margin-left: 4px;" onsubmit="return confirm('«<?= e($it['title']) ?>» kaydını silmek istediğinize emin misiniz?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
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

<!-- ── Ekleme & Düzenleme Modalı ── -->
<div class="modal-backdrop" id="scheduleModal">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <h3 class="modal-title" id="formModalTitle">Yeni Ders / Etkinlik Ekle</h3>
            <button class="modal-close-btn" type="button" id="closeScheduleModal">&times;</button>
        </div>
        <form method="post" id="scheduleForm">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="field_id" value="0">

            <div class="modal-body">
                <div class="se-seg" role="group" aria-label="Program türü">
                    <button type="button" class="se-seg-btn" data-kind="weekly">Her hafta tekrar eden</button>
                    <button type="button" class="se-seg-btn" data-kind="event">Tek seferlik etkinlik</button>
                </div>
                <select class="se-hidden" id="field_kind" name="kind" required tabindex="-1" aria-hidden="true">
                    <option value="weekly">Haftalık</option>
                    <option value="event">Etkinlik</option>
                </select>

                <div class="form-group">
                    <label class="form-label" for="field_title">Program adı *</label>
                    <input type="text" class="form-control" id="field_title" name="title" placeholder="Örn: Yağlı Boya Atölyesi veya Tiyatro Gösterimi" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_room_id">Salon / Derslik *</label>
                        <select class="form-select" id="field_room_id" name="room_id" required>
                            <?php foreach ($rooms as $rm): ?>
                                <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                </div>

                <div class="se-section-title">Ne zaman?</div>
                <div class="form-group" id="group_weekday">
                    <label class="form-label" for="field_weekday">Haftanın Günü *</label>
                    <select class="form-select" id="field_weekday" name="weekday">
                        <?php foreach (LONG as $num => $dayName): ?>
                            <option value="<?= $num ?>"><?= e($dayName) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_start_date">
                            Başlangıç Tarihi <span id="label_date_opt" style="font-weight: normal; color: var(--text-tertiary);">(İsteğe bağlı)</span>
                        </label>
                        <input type="date" class="form-control" id="field_start_date" name="start_date">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_end_date">
                            Bitiş Tarihi <span id="label_date_opt2" style="font-weight: normal; color: var(--text-tertiary);">(İsteğe bağlı)</span>
                        </label>
                        <input type="date" class="form-control" id="field_end_date" name="end_date">
                    </div>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_start_time">Başlangıç Saati *</label>
                        <input type="time" class="form-control" id="field_start_time" name="start_time" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_end_time">Bitiş Saati *</label>
                        <input type="time" class="form-control" id="field_end_time" name="end_time" required>
                    </div>
                </div>


                <div class="se-section-title">Ayrıntılar</div>
                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_instructor">Hoca adı (isteğe bağlı)</label>
                        <input type="text" class="form-control" id="field_instructor" name="instructor" list="instructorList" placeholder="Örn: Ali Hoca, Fatma Hoca...">
                        <datalist id="instructorList">
                            <?php foreach ($allInstructors as $inst): ?>
                                <option value="<?= e($inst) ?>">
                            <?php endforeach ?>
                        </datalist>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_status">Durum</label>
                        <select class="form-select" id="field_status" name="status">
                            <option value="verified">Onaylandı (Kesinleşmiş)</option>
                            <option value="review">Teyit Bekliyor (Taslak)</option>
                            <option value="cancelled">İptal Edildi</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_note">Açıklama / Özel Not</label>
                    <textarea class="form-control" id="field_note" name="note" rows="2" placeholder="Örn: Sahne hazırlığı için yarım saat önce gelinecek."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelSchedule">İptal</button>
                <button type="submit" class="btn btn-primary" id="btnSaveSchedule">Kaydet</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const sModal = document.getElementById('scheduleModal');
    const openWeeklyBtn = document.getElementById('openAddWeeklyBtn');
    const openEventBtn = document.getElementById('openAddEventBtn');
    const closeBtn = document.getElementById('closeScheduleModal');
    const cancelBtn = document.getElementById('btnCancelSchedule');
    const form = document.getElementById('scheduleForm');
    const modalTitle = document.getElementById('formModalTitle');
    const kindSelect = document.getElementById('field_kind');
    const weekdayGroup = document.getElementById('group_weekday');

    function toggleKindFields() {
        document.querySelectorAll('.se-seg-btn').forEach(function (b) {
            b.classList.toggle('active', b.dataset.kind === kindSelect.value);
            b.setAttribute('aria-pressed', b.dataset.kind === kindSelect.value ? 'true' : 'false');
        });
        if (kindSelect.value === 'event') {
            weekdayGroup.style.display = 'none';
            document.getElementById('label_date_opt').textContent = T('(Zorunlu)');
            document.getElementById('field_start_date').required = true;
        } else {
            weekdayGroup.style.display = 'block';
            document.getElementById('label_date_opt').textContent = T('(İsteğe bağlı)');
            document.getElementById('field_start_date').required = false;
        }
    }
    kindSelect.addEventListener('change', toggleKindFields);
    const segBtns = document.querySelectorAll('.se-seg-btn');
    segBtns.forEach(function (b) {
        b.addEventListener('click', function () { kindSelect.value = b.dataset.kind; toggleKindFields(); });
    });

    function openModal() {
        sModal.classList.add('show');
    }
    function closeModal() {
        sModal.classList.remove('show');
    }

    function openNewWeekly() {
        form.reset();
        document.getElementById('field_id').value = '0';
        kindSelect.value = 'weekly';
        modalTitle.textContent = T('Yeni Haftalık Ders / Kurs Ekle');
        toggleKindFields();
        openModal();
    }

    function openNewEvent() {
        form.reset();
        document.getElementById('field_id').value = '0';
        kindSelect.value = 'event';
        modalTitle.textContent = T('Yeni Özel Etkinlik / Salon Tahsisi Ekle');
        toggleKindFields();
        openModal();
    }

    if (openWeeklyBtn) openWeeklyBtn.addEventListener('click', openNewWeekly);
    if (openEventBtn) openEventBtn.addEventListener('click', openNewEvent);

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

    // Düzenleme Butonları
    document.querySelectorAll('.edit-record-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const data = JSON.parse(btn.dataset.json);
            document.getElementById('field_id').value = data.id;
            document.getElementById('field_room_id').value = data.room_id;
            document.getElementById('field_kind').value = data.kind;
            document.getElementById('field_weekday').value = data.weekday || '1';
            document.getElementById('field_start_date').value = data.start_date || '';
            document.getElementById('field_end_date').value = data.end_date || '';
            document.getElementById('field_start_time').value = data.start_time ? data.start_time.substring(0, 5) : '';
            document.getElementById('field_end_time').value = data.end_time ? data.end_time.substring(0, 5) : '';
            document.getElementById('field_title').value = data.title || '';
            document.getElementById('field_instructor').value = data.instructor || '';
            document.getElementById('field_status').value = data.status || 'verified';
            document.getElementById('field_note').value = data.note || '';

            modalTitle.textContent = T('Programı Düzenle:') + ' ' + data.title;
            toggleKindFields();
            openModal();
        });
    });

    // URL Parametreleri (?add=weekly, ?add=event, ?edit=12)
    const urlParams = new URLSearchParams(window.location.search);
    if (openWeeklyBtn && urlParams.get('add') === 'event') {
        openNewEvent();
    } else if (openWeeklyBtn && urlParams.has('add')) {
        openNewWeekly();
    } else if (urlParams.has('edit')) {
        const editId = urlParams.get('edit');
        const targetBtn = document.querySelector(`.edit-record-btn[data-id="${editId}"]`);
        if (targetBtn) {
            targetBtn.click();
        }
    }
});
</script>

<?php page_foot(); ?>
