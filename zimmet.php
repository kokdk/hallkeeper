<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
$seeNotes = can('notes', 'view');
$seeZimmet = can('zimmet', 'view');
if (!$seeNotes && !$seeZimmet) not_found();

$uid = (int)$_SESSION['uid'];
$rooms = db()->query('SELECT id, name FROM rooms ORDER BY sort_no, id')->fetchAll();
$roomNames = array_column($rooms, 'name', 'id');
$errors = [];

$validDate = fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $roomId = (int)($_POST['room_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $need = ['add_note' => ['notes', 'add'], 'edit_note' => ['notes', 'edit'], 'del_note' => ['notes', 'del'],
             'add_ho' => ['zimmet', 'add'], 'return_ho' => ['zimmet', 'edit'], 'del_ho' => ['zimmet', 'del']][$action] ?? null;
    if (!$need || !can(...$need)) not_found();

    if ($action === 'add_note' || $action === 'edit_note') {
        if ($note === '' || mb_strlen($note) > 500) $errors[] = 'Not boş olamaz ve en fazla 500 karakter olabilir.';
        if ($action === 'add_note' && !isset($roomNames[$roomId])) $errors[] = 'Geçerli bir derslik seçin.';
        if (!$errors) {
            if ($action === 'add_note') {
                db()->prepare('INSERT INTO room_notes (room_id, note, updated_by) VALUES (?, ?, ?)')->execute([$roomId, $note, $uid]);
            } else {
                db()->prepare('UPDATE room_notes SET note=?, updated_by=? WHERE id=?')->execute([$note, $uid, $id]);
            }
            audit($action === 'add_note' ? 'room_note_add' : 'room_note_edit', 'room_notes', ['id' => $id ?: null, 'room' => $roomId ?: null]);
        }
    } elseif ($action === 'add_ho') {
        $teacher = trim((string)($_POST['teacher'] ?? ''));
        $item = trim((string)($_POST['item'] ?? ''));
        $given = (string)($_POST['given_on'] ?? '');
        if (!isset($roomNames[$roomId])) $errors[] = 'Geçerli bir derslik seçin.';
        if ($teacher === '' || mb_strlen($teacher) > 100) $errors[] = 'Hoca adı gerekli (en fazla 100 karakter).';
        if ($item === '' || mb_strlen($item) > 100) $errors[] = 'Teslim edilen şey gerekli (en fazla 100 karakter).';
        if (!$validDate($given)) $errors[] = 'Teslim tarihi geçersiz.';
        if (mb_strlen($note) > 300) $errors[] = 'Not en fazla 300 karakter olabilir.';
        if (!$errors) {
            db()->prepare('INSERT INTO handovers (room_id, teacher, item, given_on, note, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$roomId, $teacher, $item, $given, $note !== '' ? $note : null, $uid]);
            audit('handover_add', 'handovers', ['room' => $roomId, 'teacher' => $teacher, 'item' => $item]);
        }
    } elseif ($action === 'return_ho') {
        // Geri alma tarihi teslim tarihinden önce olamaz
        db()->prepare('UPDATE handovers SET returned_on = GREATEST(CURDATE(), given_on) WHERE id=? AND returned_on IS NULL')->execute([$id]);
        audit('handover_return', 'handovers', ['id' => $id]);
    } else {
        trash_delete($action === 'del_note' ? 'room_note' : 'handover', $id);
        audit($action === 'del_note' ? 'room_note_delete' : 'handover_delete', $action === 'del_note' ? 'room_notes' : 'handovers', ['id' => $id]);
    }
    if (!$errors) {
        header('Location: zimmet.php?' . preg_replace('/[^A-Za-z0-9=&%+._-]/', '', (string)($_POST['back'] ?? '')));
        exit;
    }
}

// ── Filtreler ──
$fRoom = (int)($_GET['room'] ?? 0);
if (!isset($roomNames[$fRoom])) $fRoom = 0;
$fTeacher = trim((string)($_GET['teacher'] ?? ''));
$fOpen = !empty($_GET['open']);
$back = http_build_query(array_filter(['room' => $fRoom ?: null, 'teacher' => $fTeacher ?: null, 'open' => $fOpen ? 1 : null]));

$sqlNotes = 'SELECT n.id, n.room_id, n.note, n.updated_at, u.username FROM room_notes n LEFT JOIN users u ON u.id = n.updated_by'
          . ($fRoom ? ' WHERE n.room_id = ?' : '') . ' ORDER BY n.room_id, n.updated_at DESC';
$st = db()->prepare($sqlNotes);
$st->execute($fRoom ? [$fRoom] : []);
$notes = $st->fetchAll();

$where = [];
$args = [];
if ($fRoom) { $where[] = 'h.room_id = ?'; $args[] = $fRoom; }
if ($fTeacher !== '') { $where[] = 'h.teacher = ?'; $args[] = $fTeacher; }
if ($fOpen) $where[] = 'h.returned_on IS NULL';
$st = db()->prepare('SELECT h.* FROM handovers h' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY (h.returned_on IS NULL) DESC, h.given_on DESC, h.id DESC LIMIT 300');
$st->execute($args);
$handovers = $st->fetchAll();

// Hoca adları tutarlı kalsın: programdaki ve önceki zimmetlerdeki adlar önerilir
$teachers = db()->query("SELECT instructor AS t FROM schedule WHERE instructor IS NOT NULL AND instructor <> ''
                         UNION SELECT teacher FROM handovers ORDER BY t")->fetchAll(PDO::FETCH_COLUMN);
$items = array_values(array_unique(array_merge(['Anahtar', 'Yedek anahtar', 'Kumanda'],
    db()->query('SELECT DISTINCT item FROM handovers ORDER BY item')->fetchAll(PDO::FETCH_COLUMN))));

page_head('Notlar ve Zimmet', 'zimmet');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title"><?= $fRoom ? e($roomNames[$fRoom]) . ' — Notlar ve Zimmet' : 'Derslik Notları ve Zimmet' ?></h1>
        <div class="page-subtitle">Dersliklerle ilgili kısa notlar ve kime ne teslim edildiği (anahtar, yedek anahtar…)</div>
    </div>
</div>

<?php foreach ($errors as $er): ?>
    <div class="alert alert-error"><?= e(t($er)) ?></div>
<?php endforeach ?>

<form method="get" class="se-filter-form card" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; padding:14px 16px;">
    <div><label class="form-label" for="zRoom">Derslik</label>
        <select id="zRoom" name="room" class="form-control">
            <option value="">Tümü</option>
            <?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $fRoom === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach ?>
        </select></div>
    <div><label class="form-label" for="zTeacher">Hoca</label>
        <input id="zTeacher" name="teacher" class="form-control" list="zTeachers" value="<?= e($fTeacher) ?>" placeholder="Tümü"></div>
    <label style="display:flex; gap:6px; align-items:center; min-height:40px;"><input type="checkbox" name="open" value="1" <?= $fOpen ? 'checked' : '' ?>> Yalnız teslim alınmayanlar</label>
    <button class="btn btn-secondary">Süz</button>
</form>
<datalist id="zTeachers"><?php foreach ($teachers as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist>
<datalist id="zItems"><?php foreach ($items as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist>

<?php if ($seeNotes): ?>
<h2 class="se-section-title" style="margin-top:20px;">Derslik notları</h2>
<div class="card" style="padding:0; overflow:hidden;">
    <?php if (!$notes): ?><p style="padding:16px; color:var(--text-secondary); margin:0;">Henüz not yok.</p><?php endif ?>
    <?php foreach ($notes as $n): ?>
        <form method="post" class="z-note-row">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
            <?php if (!$fRoom): ?><span class="room-pill"><?= e($roomNames[$n['room_id']] ?? '?') ?></span><?php endif ?>
            <input name="note" class="form-control" maxlength="500" value="<?= e($n['note']) ?>" aria-label="Not" <?= can('notes', 'edit') ? '' : 'readonly' ?>>
            <span class="z-meta"><?= e(date('d.m.Y', strtotime($n['updated_at']))) ?><?= $n['username'] ? ' · ' . e($n['username']) : '' ?></span>
            <?php if (can('notes', 'edit')): ?><button name="action" value="edit_note" class="btn btn-secondary btn-sm">Kaydet</button><?php endif ?>
            <?php if (can('notes', 'del')): ?><button name="action" value="del_note" class="btn btn-danger btn-sm" onclick="return confirm('Not silinsin mi?')">Sil</button><?php endif ?>
        </form>
    <?php endforeach ?>
    <?php if (can('notes', 'add')): ?>
    <form method="post" class="z-note-row z-add">
        <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
        <?php if ($fRoom): ?><input type="hidden" name="room_id" value="<?= $fRoom ?>">
        <?php else: ?><select name="room_id" class="form-control" aria-label="Derslik" required><option value="">Derslik…</option><?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['name']) ?></option><?php endforeach ?></select><?php endif ?>
        <input name="note" class="form-control" maxlength="500" placeholder="Yeni not, örn: Sınıfın anahtarı verildi" aria-label="Yeni not" required>
        <button name="action" value="add_note" class="btn btn-primary btn-sm">+ Not ekle</button>
    </form>
    <?php endif ?>
</div>
<?php endif ?>

<?php if ($seeZimmet): ?>
<h2 class="se-section-title" style="margin-top:24px;">Zimmet</h2>
<?php if (can('zimmet', 'add')): ?>
<form method="post" class="card z-ho-form">
    <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
    <div><label class="form-label" for="hRoom">Derslik</label>
        <select id="hRoom" name="room_id" class="form-control" required>
            <option value="">Seçin…</option>
            <?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $fRoom === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach ?>
        </select></div>
    <div><label class="form-label" for="hTeacher">Hoca</label><input id="hTeacher" name="teacher" class="form-control" list="zTeachers" maxlength="100" value="<?= e($fTeacher) ?>" required></div>
    <div><label class="form-label" for="hItem">Teslim edilen</label><input id="hItem" name="item" class="form-control" list="zItems" maxlength="100" placeholder="Anahtar" required></div>
    <div><label class="form-label" for="hDate">Tarih</label><input id="hDate" type="date" name="given_on" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
    <div style="flex:2 1 200px;"><label class="form-label" for="hNote">Not (isteğe bağlı)</label><input id="hNote" name="note" class="form-control" maxlength="300"></div>
    <button name="action" value="add_ho" class="btn btn-primary">+ Zimmet ekle</button>
</form>
<?php endif ?>

<div class="card" style="padding:0; overflow:hidden; margin-top:12px;">
    <table class="se-table">
        <thead><tr><th>Derslik</th><th>Hoca</th><th>Teslim edilen</th><th>Verildi</th><th>Durum</th><th>Not</th><th></th></tr></thead>
        <tbody>
        <?php if (!$handovers): ?><tr><td colspan="7" style="color:var(--text-secondary);">Kayıt yok.</td></tr><?php endif ?>
        <?php foreach ($handovers as $h): $open = $h['returned_on'] === null; ?>
            <tr class="<?= $open ? 'z-open' : 'z-closed' ?>">
                <td data-label="Derslik"><a href="zimmet.php?room=<?= (int)$h['room_id'] ?>"><?= e($roomNames[$h['room_id']] ?? '?') ?></a></td>
                <td data-label="Hoca"><a href="zimmet.php?teacher=<?= urlencode($h['teacher']) ?>"><?= e($h['teacher']) ?></a></td>
                <td data-label="Teslim edilen"><?= e($h['item']) ?></td>
                <td data-label="Verildi"><?= e(date('d.m.Y', strtotime($h['given_on']))) ?></td>
                <td data-label="Durum"><?= $open ? '<span class="chip chip-yellow chip-sm">Hocada</span>' : '<span class="chip chip-green chip-sm">Geri alındı ' . e(date('d.m.Y', strtotime($h['returned_on']))) . '</span>' ?></td>
                <td data-label="Not"><?= e($h['note'] ?? '') ?></td>
                <td class="se-actions">
                    <form method="post" style="display:inline-flex; gap:6px;">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$h['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
                        <?php if ($open && can('zimmet', 'edit')): ?><button name="action" value="return_ho" class="btn btn-secondary btn-sm">Geri alındı</button><?php endif ?>
                        <?php if (can('zimmet', 'del')): ?><button name="action" value="del_ho" class="btn btn-danger btn-sm" onclick="return confirm('Kayıt silinsin mi?')">Sil</button><?php endif ?>
                    </form>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<?php page_foot(); ?>
