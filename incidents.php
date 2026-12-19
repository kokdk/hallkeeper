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

// Incident alerts count as read on this page
if ($in) mark_notifications_read($uid, ['incident_alert']);
$success = (string)($_SESSION['inc_flash'] ?? '');   // action result coming from incident.php
unset($_SESSION['inc_flash']);
$errors = [];
$action = $_POST['action'] ?? '';

const BULK_HEADERS = ['Hall', 'Location', 'Title', 'Description', 'Priority', 'Date'];
const BULK_SEVERITY = ['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'urgent' => 'critical'];

// Excel template: the first sheet is filled in, the second holds hall names and priority values
if (isset($_GET['template'])) {
    require_can('incidents', 'add');
    $x = new SimpleXlsx();
    $sevWords = array_map('t', array_keys(BULK_SEVERITY));
    $x->addSheet(t('Faults'), array_map('t', BULK_HEADERS), [[$rooms[0]['name'] ?? t('Classroom 1'), t('Door'), t('Door handle is loose'), t('Lock is hard to close'), $sevWords[1], date('d.m.Y')]]);
    $x->addSheet(t('Values'), [t('Hall names'), t('Priority')], array_map(fn($r, $i) => [$r['name'], $sevWords[$i] ?? ''], $rooms, array_keys($rooms)));
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="incident_template.xlsx"');
    exit($x->generate());
}

/** Validates one Excel row; returns [record, error]. */
function bulk_row(array $c, array $roomIds): array {
    [$room, $loc, $title, $desc, $sev, $date] = array_pad($c, 6, '');
    $err = [];
    $roomId = null;
    if ($room !== '') {
        $roomId = $roomIds[mb_strtolower($room)] ?? null;
        if (!$roomId) $err[] = t('hall not found');
    }
    if ($title === '') $err[] = t('title is empty');
    if (mb_strlen($title) > 200 || mb_strlen($loc) > 150) $err[] = t('text is too long');
    $sevs = BULK_SEVERITY + ['critical' => 'critical'];   // words of either language are accepted
    foreach (BULK_SEVERITY as $word => $key) $sevs[i18n_tr($word)] = $key;
    $sevKey = $sevs[mb_strtolower($sev)] ?? ($sev === '' ? 'medium' : null);
    if (!$sevKey) $err[] = t('priority must be low/medium/high/urgent');
    $iso = null;
    if ($date !== '') {
        if (is_numeric($date)) $iso = gmdate('Y-m-d', ((int)$date - 25569) * 86400); // Excel date number
        elseif (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $date, $m)) $iso = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $iso = $date;
        if (!valid_date($iso)) $err[] = t('date must be DD.MM.YYYY');
        elseif ($iso > date('Y-m-d')) $err[] = t('date cannot be in the future');
    }
    return [['room_id' => $roomId, 'room' => $room, 'loc' => $loc, 'title' => $title, 'desc' => $desc, 'sev' => $sevKey ?: 'medium', 'date' => $iso], implode(', ', $err)];
}

$bulkPreview = null;

// ── POST ACTIONS (signed-in users) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$in) not_found();   // visitors can only view
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $in) {
    csrf_check();

    // 1. Report a new incident / problem (with photos)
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
            $errors[] = 'Please enter a title for the fault or issue.';
        } elseif (mb_strlen($title) > 200) {
            $errors[] = 'The title can be at most 200 characters.';
        }
        if (mb_strlen($location_desc) > 150) {
            $errors[] = 'The location description can be at most 150 characters.';
        }
        if ($room_id !== null && !room_exists($room_id)) {
            $errors[] = 'The selected hall was not found.';
        }
        if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            $severity = 'medium';
        }
        if (!in_array($time_occured_type, ['today', 'this_week', 'last_week', 'custom'], true)) {
            $time_occured_type = 'today';
        }
        if ($time_occured_type === 'custom') {
            if (!valid_date($custom_date)) {
                $errors[] = 'Select the date of the fault.';
            } elseif ($custom_date > date('Y-m-d')) {
                $errors[] = 'The fault date cannot be in the future.';
            }
        } else {
            $custom_date = null;
        }

        if (empty($errors)) {
            $st = db()->prepare("INSERT INTO incidents (room_id, location_desc, title, description, severity, status, time_occured_type, custom_date, reported_by) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)");
            $st->execute([$room_id, $location_desc ?: null, $title, $description ?: null, $severity, $time_occured_type, $custom_date, $uid]);
            $newIncId = (int)db()->lastInsertId();

            // Save the uploaded photos and sync them to WebDAV
            $uploadedPhotosCount = 0;
            if (!empty($_FILES['photos'])) {
                $savedImages = save_and_sync_images('incident', $newIncId, $_SESSION['username'] ?? 'user', $_FILES['photos']);
                $uploadedPhotosCount = count($savedImages);
            }

            audit('incident_add', 'incidents', ['id' => $newIncId, 'title' => $title, 'severity' => $severity, 'photos' => $uploadedPhotosCount]);

            // Notify the admins if the priority is high or urgent
            if ($severity === 'high' || $severity === 'critical') {
                $where = $location_desc;
                foreach ($rooms as $rm) {
                    if ((int)$rm['id'] === (int)$room_id) { $where = $rm['name'] . ($location_desc !== '' ? " - {$location_desc}" : ''); break; }
                }
                notify_all_admins('incident_alert', $newIncId, "⚠️ Urgent fault report: «{$title}»" . ($where !== '' ? " ({$where})" : ''));
            }

            $success = "Fault / issue record added successfully." . ($uploadedPhotosCount > 0 ? " ({$uploadedPhotosCount} photos archived and sent to WebDAV)." : "");
        }
    }

    // 2. Mark the incident as resolved
    if ($action === 'resolve_incident') {
        require_can('incidents', 'edit');
        $incId = (int)($_POST['incident_id'] ?? 0);
        $resNote = trim((string)($_POST['resolution_note'] ?? ''));

        if ($incId > 0) {
            // Do not overwrite who resolved it and when if it is already resolved
            $st = db()->prepare("UPDATE incidents SET status='resolved', resolution_note=?, resolved_by=?, resolved_at=NOW() WHERE id=? AND status <> 'resolved'");
            $st->execute([$resNote ?: t('The problem was fixed.'), $uid, $incId]);
            audit('incident_resolve', 'incidents', ['id' => $incId, 'note' => $resNote]);
            append_general_log('INCIDENT_RESOLVED', $_SESSION['username'] ?? 'user', "Fault Resolved: #{$incId}", ['note' => $resNote]);
            $success = 'Fault record marked as «Resolved».';
        }
    }

    // 3. Reopen the incident
    if ($action === 'reopen_incident') {
        require_can('incidents', 'edit');
        $incId = (int)($_POST['incident_id'] ?? 0);
        if ($incId > 0) {
            db()->prepare("UPDATE incidents SET status='open', resolution_note=NULL, resolved_by=NULL, resolved_at=NULL WHERE id=?")->execute([$incId]);
            audit('incident_reopen', 'incidents', ['id' => $incId]);
            $success = 'The record was reopened.';
        }
    }

    // 4. Delete the incident (admin only)
    if ($action === 'delete_incident' && can('incidents', 'del')) {
        $incId = (int)($_POST['incident_id'] ?? 0);
        if ($incId > 0) {
            trash_delete('incident', $incId);
            audit('incident_delete', 'incidents', ['id' => $incId]);
            $success = 'Fault record moved to Deleted.';
        }
    }

    // Bulk add from Excel: 1) preview, 2) save the selected rows
    if ($action === 'bulk_preview') {
        require_can('incidents', 'add');
        $f = $_FILES['xlsx'] ?? null;
        if (!$f || is_array($f['name']) || (int)$f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            $errors[] = 'Please select an Excel (.xlsx) file.';
        } elseif ((int)$f['size'] > 2 * 1024 * 1024 || strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            $errors[] = 'Only .xlsx files up to 2 MB can be uploaded.';
        } else {
            try {
                $data = xlsx_read_rows((string)$f['tmp_name'], 500);
                if ($data && in_array(mb_strtolower($data[0][0] ?? ''), ['hall', mb_strtolower(i18n_tr('Hall'))], true)) array_shift($data); // header row (in both languages)
                $roomIds = [];
                foreach ($rooms as $r) $roomIds[mb_strtolower($r['name'])] = (int)$r['id'];
                $bulkPreview = array_map(fn($c) => bulk_row($c, $roomIds), $data);
                $_SESSION['inc_bulk'] = array_column($bulkPreview, 0);
                if (!$bulkPreview) $errors[] = 'No fault rows were found in the file.';
            } catch (\RuntimeException $t) {
                $errors[] = t('The Excel file could not be read: %s', $t instanceof \PDOException ? t('unexpected error.') : t($t->getMessage()));
            } catch (\Throwable $t) {
                $errors[] = 'The Excel file could not be read. Save the file again from the template and try again.';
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
            // Validate again on the server: an invalid row is never saved, even if selected
            [$ok, $err] = bulk_row([$r['room'], $r['loc'], $r['title'], $r['desc'], array_search($r['sev'], BULK_SEVERITY, true) ?: '', $r['date'] ?? ''], $roomIds);
            if ($err !== '') continue;
            $st->execute([$ok['room_id'], $ok['loc'] ?: null, $ok['title'], $ok['desc'] ?: null, $ok['sev'], $ok['date'] ? 'custom' : 'today', $ok['date'], $uid]);
            $n++;
        }
        audit('incident_bulk_add', 'incidents', ['count' => $n]);
        $success = "$n fault records added from Excel.";
    }
    if ($action === 'bulk_delete') {
        require_can('incidents', 'del');
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
        foreach ($ids as $id) trash_delete('incident', $id);
        audit('incident_bulk_delete', 'incidents', ['ids' => $ids]);
        $success = count($ids) . ' fault records moved to Deleted.';
    }
}

// Action from the detail page: carry the result and return there (or to the list if deleted)
if ($success !== '' && ($_POST['from'] ?? '') === 'detail') {
    $_SESSION['inc_flash'] = $success;
    header('Location: ' . ($action === 'delete_incident' ? 'incidents.php' : 'incident.php?id=' . (int)($_POST['incident_id'] ?? 0)));
    exit;
}

// View: cards (default) | list. ?view= wins and is remembered in a cookie for 1 year.
$isList = (($_GET['view'] ?? $_COOKIE['inc_view'] ?? 'cards') === 'list');
if (isset($_GET['view'])) {
    setcookie('inc_view', $isList ? 'list' : 'cards', ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true, 'secure' => !empty($_SERVER['HTTPS'])]);
}
$viewUrl = fn(string $v) => 'incidents.php?' . http_build_query(['view' => $v] + $_GET);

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

page_head('Fault & Issue Tracking', 'incidents');
?>

<?php
$canDel = can('incidents', 'del');
$isOwner = is_room_owner();
$statusLabel = ['open' => t('Open'), 'in_progress' => t('Under review'), 'resolved' => t('Resolved')];
$filterLabel = ['resolved' => 'Resolved', 'all' => 'All'][$filterStatus] ?? 'Active';
$filtered = ($filterStatus !== 'active' || $filterSeverity !== '' || $filterRoom > 0);
?>
<div class="page-heading<?= $isList ? ' inc-heading' : '' ?>">
    <div>
        <?php if ($isList): ?>
        <h1 class="page-title">Faults</h1>
        <div class="page-subtitle"><?= e(t($filterLabel)) ?> · <strong><?= count($incidents) ?></strong> records · <a href="#incFilter" onclick="document.getElementById('incFilter').open = true">Filter</a></div>
        <?php else: ?>
        <h1 class="page-title">Fault &amp; Maintenance Tracking</h1>
        <div class="page-subtitle">Technical status and fault records of the halls</div>
        <?php endif ?>
    </div>
    <?php if (can('incidents', 'add')): ?>
        <button class="btn btn-primary<?= $isList ? ' btn-sm' : '' ?>" type="button" id="openAddIncidentBtn">
            + Report New Fault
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
<!-- ── Excel preview ── -->
<div class="card">
    <h3 style="font-size:16px;margin-bottom:6px;">Excel preview</h3>
    <p class="z-meta" style="margin-bottom:10px;"><?= count($bulkPreview) ?> rows read, <?= $okCount ?> can be added. Rows with errors are marked and will not be added.</p>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_commit">
        <div style="overflow-x:auto"><table class="se-table bulk-table">
            <thead><tr><th></th><th>Hall</th><th>Location</th><th>Title</th><th>Priority</th><th>Date</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($bulkPreview as $i => [$r, $err]): ?>
                <tr class="<?= $err ? 'bulk-bad' : '' ?>">
                    <td><input type="checkbox" name="rows[]" value="<?= $i ?>" <?= $err ? 'disabled' : 'checked' ?> aria-label="Row <?= $i + 1 ?>"></td>
                    <td><?= e($r['room'] ?: '—') ?></td>
                    <td><?= e($r['loc']) ?></td>
                    <td><?= e($r['title']) ?></td>
                    <td><?= e((string)array_search($r['sev'], BULK_SEVERITY, true)) ?></td>
                    <td><?= $r['date'] ? e(date('d.m.Y', strtotime($r['date']))) : 'Today' ?></td>
                    <td><?= $err ? '<span class="chip chip-red chip-sm">' . e($err) . '</span>' : '<span class="chip chip-green chip-sm">Ready</span>' ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
        <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;">
            <button class="btn btn-primary" type="submit" <?= $okCount ? '' : 'disabled' ?>>Add selected</button>
            <a class="btn btn-secondary" href="incidents.php">Cancel</a>
        </div>
    </form>
</div>
<?php endif ?>


<!-- ── View switch: Cards | List (plain links; the choice is kept in a cookie) ── -->
<nav class="inc-viewbar" aria-label="View">
    <a href="<?= e($viewUrl('cards')) ?>"<?= $isList ? '' : ' class="active" aria-current="page"' ?>>Cards</a>
    <a href="<?= e($viewUrl('list')) ?>"<?= $isList ? ' class="active" aria-current="page"' : '' ?>>List</a>
</nav>

<?php ob_start(); // parts shared by both views: filter fields, bulk delete, Excel ?>
        <div style="width: 180px;">
            <select class="form-select" name="status" onchange="this.form.submit()">
                <option value="active" <?= ($filterStatus === 'active') ? 'selected' : '' ?>>Active Faults (Open)</option>
                <option value="resolved" <?= ($filterStatus === 'resolved') ? 'selected' : '' ?>>Resolved (Fixed)</option>
                <option value="all" <?= ($filterStatus === 'all') ? 'selected' : '' ?>>All Records</option>
            </select>
        </div>

        <div style="width: 200px;">
            <select class="form-select" name="room_id" onchange="this.form.submit()">
                <option value="0">All Halls / Areas</option>
                <?php foreach ($rooms as $rm): ?>
                    <option value="<?= (int)$rm['id'] ?>" <?= ($filterRoom === (int)$rm['id']) ? 'selected' : '' ?>>
                        <?= e($rm['name']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>

        <div style="width: 180px;">
            <select class="form-select" name="severity" onchange="this.form.submit()">
                <option value="">All Priorities</option>
                <option value="critical" <?= ($filterSeverity === 'critical') ? 'selected' : '' ?>>🚨 Urgent / Critical</option>
                <option value="high" <?= ($filterSeverity === 'high') ? 'selected' : '' ?>>🔴 High</option>
                <option value="medium" <?= ($filterSeverity === 'medium') ? 'selected' : '' ?>>🟡 Medium</option>
                <option value="low" <?= ($filterSeverity === 'low') ? 'selected' : '' ?>>🟢 Low</option>
            </select>
        </div>

        <?php if ($filtered): ?>
            <a class="btn btn-secondary" href="incidents.php">Clear Filter</a>
        <?php endif ?>
<?php $filterFields = ob_get_clean(); ob_start(); ?>
<?php if ($incidents && $canDel): ?>
<form method="post" id="bulkDelForm" class="bulk-del-bar" onsubmit="return confirm(T('Move the %s selected faults to Deleted?').replace('%s', this.querySelectorAll('input[name=\'ids[]\']:checked').length))">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="bulk_delete">
    <label><input type="checkbox" id="bulkAll"> Select all</label>
    <button class="btn btn-danger btn-sm" type="submit" id="bulkDelBtn" disabled>Delete selected</button>
</form>
<?php endif ?>
<?php $bulkBar = ob_get_clean(); ob_start(); ?>
<?php if (can('incidents', 'add')): ?>
<!-- ── Bulk add from Excel ── -->
<details class="card bulk-box">
    <summary>📥 Bulk add faults from Excel</summary>
    <p class="z-meta" style="margin:8px 0;">Download the template and fill it in. Columns: Hall, Location, Title, Description, Priority (low, medium, high, urgent), Date (DD.MM.YYYY). A preview is shown first when you upload it.</p>
    <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_preview">
        <a class="btn btn-secondary btn-sm" href="incidents.php?template=1">Download template</a>
        <input class="form-control" type="file" name="xlsx" accept=".xlsx" required style="max-width:280px;">
        <button class="btn btn-primary btn-sm" type="submit">Preview</button>
    </form>
</details>
<?php endif ?>
<?php $excelBox = ob_get_clean(); ?>

<?php if ($isList): ?>
<!-- ── Incident list: one line each, the whole row opens the detail page ── -->
<?php if (empty($incidents)): ?>
    <div class="card" style="text-align: center; padding: 48px 16px;">
        <span style="font-size: 40px; display: block; margin-bottom: 8px;">✨</span>
        <h3 style="font-size: 18px; margin-bottom: 6px;">Great! There are no active fault or issue records.</h3>
        <p style="color: var(--text-secondary); font-size: 14px;">All halls and equipment are working without problems.</p>
    </div>
<?php else: ?>
    <div class="inc-list">
        <?php foreach ($incidents as $inc):
            $incId = (int)$inc['id'];
            $st = $statusLabel[$inc['status']] ?? $inc['status'];
        ?>
            <div class="inc-row inc-<?= e($inc['status']) ?>">
                <?php if ($canDel): ?><label class="inc-pick"><input type="checkbox" class="bulk-pick" name="ids[]" value="<?= $incId ?>" form="bulkDelForm" aria-label="Select: <?= e($inc['title']) ?>"></label><?php endif ?>
                <a class="inc-link" href="incident.php?id=<?= $incId ?>">
                    <span class="inc-dot" role="img" aria-label="<?= e(t($st)) ?>" title="<?= e(t($st)) ?>"></span>
                    <?php if ($isOwner): ?><span class="inc-no">#<?= $incId ?></span><?php endif ?>
                    <span class="inc-title"><?= e($inc['title']) ?></span>
                    <span class="inc-room"><?= e($inc['room_name'] ?: 'Common area') ?></span>
                    <span class="inc-date"><?= date('d.m', strtotime($inc['custom_date'] ?: $inc['created_at'])) ?></span>
                </a>
            </div>
        <?php endforeach ?>
    </div>
    <div class="inc-legend"><span class="inc-open"><i class="inc-dot"></i> Open</span><span class="inc-in_progress"><i class="inc-dot"></i> Under review</span><span class="inc-resolved"><i class="inc-dot"></i> Resolved</span></div>
<?php endif ?>

<!-- ── Filter: below the list and closed, so more rows fit on a phone screen ── -->
<details class="card inc-tools" id="incFilter"<?= $filtered ? ' open' : '' ?>>
    <summary>🔎 Filter (status, hall, priority)</summary>
    <form method="get" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-top: 10px;">
        <?= $filterFields ?>
    </form>
</details>

<?= $bulkBar ?>
<?= $excelBox ?>
<?php else: ?>
<?= $excelBox ?>

<!-- ── Filter bar ── -->
<div class="card" style="padding: 16px;">
    <form method="get" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
        <?= $filterFields ?>

        <div style="margin-left: auto; font-size: 13px; color: var(--text-secondary);">
            Total <strong><?= count($incidents) ?></strong> fault records
        </div>
    </form>
</div>

<?= $bulkBar ?>

<!-- ── Incident cards ── -->
<?php if (empty($incidents)): ?>
    <div class="card" style="text-align: center; padding: 48px 16px;">
        <span style="font-size: 40px; display: block; margin-bottom: 8px;">✨</span>
        <h3 style="font-size: 18px; margin-bottom: 6px;">Great! There are no active fault or issue records.</h3>
        <p style="color: var(--text-secondary); font-size: 14px;">All halls and equipment are working without problems.</p>
        <?php if (can('incidents', 'add')): ?>
            <button class="btn btn-primary" type="button" onclick="document.getElementById('openAddIncidentBtn').click();" style="margin-top: 14px;">
                + Report a New Problem
            </button>
        <?php endif ?>
    </div>
<?php else: ?>
    <div style="display: grid; grid-template-columns: 1fr; gap: 14px;">
        <?php foreach ($incidents as $inc): 
            $isResolved = ($inc['status'] === 'resolved');
            $incId = (int)$inc['id'];
            
            // Priority labels
            $sevClass = 'chip-grey';
            $sevText = 'Medium';
            if ($inc['severity'] === 'critical') {
                $sevClass = 'chip-red';
                $sevText = '🚨 Urgent / Critical';
            } elseif ($inc['severity'] === 'high') {
                $sevClass = 'chip-red';
                $sevText = '🔴 High Priority';
            } elseif ($inc['severity'] === 'medium') {
                $sevClass = 'chip-yellow';
                $sevText = '🟡 Medium Priority';
            } else {
                $sevClass = 'chip-green';
                $sevText = '🟢 Low Priority';
            }

            // Text for when it happened
            $occuredText = 'Happened today';
            if ($inc['time_occured_type'] === 'this_week') {
                $occuredText = 'Happened this week';
            } elseif ($inc['time_occured_type'] === 'last_week') {
                $occuredText = 'Happened last week';
            } elseif ($inc['time_occured_type'] === 'custom' && !empty($inc['custom_date'])) {
                $occuredText = 'Happened on ' . date('d.m.Y', strtotime($inc['custom_date']));
            }

            // Fetch the attached photos
            $photos = get_entity_attachments('incident', $incId);
        ?>
            <div class="card" style="margin-bottom: 0; <?= $isResolved ? 'opacity: 0.75;' : ($inc['severity'] === 'critical' ? 'border-left: 6px solid var(--danger);' : '') ?>">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;">
                    <div style="flex: 1 1 260px; min-width: 0;"><?php /* on a narrow screen the buttons move below and the text is not squeezed */ ?>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px; flex-wrap: wrap;">
                            <?php if (can('incidents', 'del')): ?><input type="checkbox" class="bulk-pick" name="ids[]" value="<?= $incId ?>" form="bulkDelForm" aria-label="Select: <?= e($inc['title']) ?>"><?php endif ?>
                            <span class="chip <?= $sevClass ?>"><?= $sevText ?></span>
                            
                            <?php if ($isResolved): ?>
                                <span class="chip chip-green">✓ Resolved &amp; Fixed</span>
                            <?php else: ?>
                                <span class="chip chip-yellow">⏳ Under Review / Pending</span>
                            <?php endif ?>

                            <span style="font-size: 13px; font-weight: 600; color: var(--primary);">
                                🏛️ <?= !empty($inc['room_name']) ? e($inc['room_name']) : 'Common Area / Building' ?>
                                <?= !empty($inc['location_desc']) ? ' (' . e($inc['location_desc']) . ')' : '' ?>
                            </span>
                        </div>

                        <h3 style="font-size: 17px; font-weight: 600; margin-bottom: 6px; color: var(--text-primary);">
                            <?php if ($isOwner): ?><span class="inc-no">#<?= $incId ?></span> <?php endif ?><a class="inc-card-link" href="incident.php?id=<?= $incId ?>"><?= e($inc['title']) ?></a>
                        </h3>

                        <?php if (!empty($inc['description'])): ?>
                            <p style="font-size: 14px; color: var(--text-secondary); margin-bottom: 8px; white-space: pre-wrap; background: var(--surface-variant); padding: 8px 12px; border-radius: var(--radius);"><?= e($inc['description']) ?></p>
                        <?php endif ?>

                        <!-- ── Attached photos gallery ── -->
                        <?php if ($in && !empty($photos)): // photos count as downloads, signed-in users only ?>
                            <div style="margin: 10px 0;">
                                <div style="font-size: 12px; font-weight: 600; color: var(--text-secondary); margin-bottom: 6px;">
                                    📷 Attached Images (<?= count($photos) ?> - in the WebDAV archive):
                                </div>
                                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                    <?php foreach ($photos as $ph): ?>
                                        <a href="image_view.php?id=<?= (int)$ph['id'] ?>" target="_blank" title="Tap to enlarge" style="display: block; border-radius: var(--radius); overflow: hidden; border: 1px solid var(--border);">
                                            <img src="image_view.php?id=<?= (int)$ph['id'] ?>" alt="<?= e($ph['file_name']) ?>" style="width: 80px; height: 80px; object-fit: cover; display: block; transition: transform 0.15s ease;">
                                        </a>
                                    <?php endforeach ?>
                                </div>
                            </div>
                        <?php endif ?>

                        <div style="font-size: 12px; color: var(--text-tertiary); display: flex; gap: 14px; flex-wrap: wrap;">
                            <span>🕒 <strong>When It Happened:</strong> <?= e(t($occuredText)) ?></span>
                            <span>👤 <strong>Reported by:</strong> <?= e($inc['reporter_name']) ?> (<?= date('d.m.Y H:i', strtotime($inc['created_at'])) ?>)</span>
                            <?php if ($isResolved && !empty($inc['resolver_name'])): ?>
                                <span style="color: var(--success); font-weight: 500;">
                                    ✓ <strong>Fixed by:</strong> <?= e($inc['resolver_name']) ?> (<?= date('d.m.Y H:i', strtotime($inc['resolved_at'])) ?>)
                                </span>
                            <?php endif ?>
                        </div>

                        <?php if ($isResolved && !empty($inc['resolution_note'])): ?>
                            <div style="font-size: 13px; color: var(--success); margin-top: 6px; background: var(--success-container); color: var(--on-success-container); padding: 6px 10px; border-radius: 4px;">
                                <strong>Resolution Note:</strong> <?= e($inc['resolution_note']) ?>
                            </div>
                        <?php endif ?>
                    </div>

                    <!-- Action buttons -->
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
                                    ✓ Mark as Resolved
                                </button>
                            <?php else: ?>
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="reopen_incident">
                                    <input type="hidden" name="incident_id" value="<?= (int)$inc['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Reopen</button>
                                </form>
                            <?php endif ?>

                            <?php if (can('incidents', 'del')): ?>
                                <form method="post" style="display:inline;" onsubmit="return confirm('Move this fault record to Deleted?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_incident">
                                    <input type="hidden" name="incident_id" value="<?= (int)$inc['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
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

<!-- ── Dialog 1: New incident report (with file upload) ── -->
<?php if ($in): ?>
<div class="modal-backdrop" id="addIncidentModal">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <h3 class="modal-title">New Fault / Issue Report</h3>
            <button class="modal-close-btn" type="button" id="closeAddIncModal">&times;</button>
        </div>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_incident">

            <div class="modal-body">
                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_inc_room">Hall / Classroom</label>
                        <select class="form-select" id="field_inc_room" name="room_id">
                            <option value="">Common Area / Building / Corridor</option>
                            <?php foreach ($rooms as $rm): ?>
                                <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="field_inc_location">Location / Equipment Detail</label>
                        <input type="text" class="form-control" id="field_inc_location" name="location_desc" placeholder="E.g. Entrance Door Lock, Air Conditioner, Projector">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_inc_title">Fault / Issue Title *</label>
                    <input type="text" class="form-control" id="field_inc_title" name="title" placeholder="E.g. Door Handle Broken, Does Not Close" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_inc_severity">Severity / Urgency *</label>
                        <select class="form-select" id="field_inc_severity" name="severity">
                            <option value="medium">🟡 Medium (Partly affects use)</option>
                            <option value="high">🔴 High (Blocks the class/event)</option>
                            <option value="critical">🚨 Urgent / Critical (Needs urgent action)</option>
                            <option value="low">🟢 Low (Minor cosmetic / not urgent)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="field_inc_time_type">When It Happened *</label>
                        <select class="form-select" id="field_inc_time_type" name="time_occured_type">
                            <option value="today">Happened today</option>
                            <option value="this_week">Happened this week</option>
                            <option value="last_week">Happened last week</option>
                            <option value="custom">Happened on a specific date</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" id="group_custom_date" style="display: none;">
                    <label class="form-label" for="field_custom_date">Date of the Incident</label>
                    <input type="date" class="form-control" id="field_custom_date" name="custom_date" value="<?= date('Y-m-d') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_inc_desc">Detailed Description / Note</label>
                    <textarea class="form-control" id="field_inc_desc" name="description" rows="3" placeholder="E.g. The door latch is stuck and is hard to open even with the key. The technical team needs to check it."></textarea>
                </div>

                <!-- ── Photo upload area ── -->
                <div class="form-group">
                    <label class="form-label" for="field_photos">
                        📷 Images / Photos of the Issue 
                        <span style="font-weight: normal; color: var(--text-tertiary);">(Optional, multiple selection allowed)</span>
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
                        Uploaded images are automatically archived in the <code>/logs/gorseller/kayit_{id}_{date}/</code> folder and sent to the remote WebDAV server.
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelAddInc">Cancel</button>
                <button type="submit" class="btn btn-primary">Upload Fault Record &amp; Images</button>
            </div>
        </form>
    </div>
</div>

<?php if (!$isList): ?>
<!-- ── Dialog 2: Mark as resolved ── -->
<div class="modal-backdrop" id="resolveModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Mark the Issue as Resolved</h3>
            <button class="modal-close-btn" type="button" id="closeResolveModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="resolve_incident">
            <input type="hidden" name="incident_id" id="resolve_inc_id" value="0">

            <div class="modal-body">
                <p style="margin-bottom: 14px; font-size: 14px; color: var(--text-secondary);">
                    Related fault: <strong id="resolveIncTitle" style="color: var(--text-primary);">-</strong>
                </p>

                <div class="form-group">
                    <label class="form-label" for="resolution_note">Action Taken / Resolution Note</label>
                    <textarea class="form-control" id="resolution_note" name="resolution_note" rows="2" placeholder="E.g. A new door handle and lock were fitted and checked."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelResolve">Cancel</button>
                <button type="submit" class="btn btn-success">Save as Fixed</button>
            </div>
        </form>
    </div>
</div>
<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Add dialog
    const addModal = document.getElementById('addIncidentModal');
    // Bulk delete: enable/disable the button by the number of selected rows
    const bulkForm = document.getElementById('bulkDelForm');
    if (bulkForm) {
        const picks = () => document.querySelectorAll('.bulk-pick');
        const sync = () => { const n = [...picks()].filter(c => c.checked).length; const b = document.getElementById('bulkDelBtn'); b.disabled = !n; b.textContent = n ? `${T('Delete selected')} (${n})` : T('Delete selected'); };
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

    // Resolved dialog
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
