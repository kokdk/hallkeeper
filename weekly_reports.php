<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/weekly_report.php';
require __DIR__ . '/_private/src/xlsx.php';

secure_start();
require_view('weekly');
$uid = (int)($_SESSION['uid'] ?? 0);
$canAdd = can('weekly', 'add');
$canEdit = can('weekly', 'edit');
$canDel = can('weekly', 'del');
$success = '';
$errors = [];

// ── POST: uploading and deleting are open to admins only ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$uid) not_found();
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') { if (!$canAdd && !$canEdit) not_found(); }   // a new record needs add, changing an existing one needs edit (below)
    else require_can('weekly', $action === 'delete' ? 'del' : 'add');

    if ($action === 'save') {
        $kind  = ($_POST['kind'] ?? '') === 'plan' ? 'plan' : 'summary';
        $ps    = (string)($_POST['period_start'] ?? '');
        $pe    = (string)($_POST['period_end'] ?? '');
        $title = trim((string)($_POST['title'] ?? ''));
        $sections = [];
        foreach (array_slice((array)($_POST['heading'] ?? []), 0, 8) as $i => $h) {
            $h = mb_substr(trim((string)$h), 0, 120);
            $lines = preg_split('/\R/u', (string)($_POST['items'][$i] ?? ''));
            $items = array_slice(array_values(array_filter(array_map(fn($l) => mb_substr(trim(preg_replace('/^[•\-\*●]\s*/u', '', $l)), 0, 500), $lines), 'strlen')), 0, 40);
            if ($h !== '') $sections[] = ['heading' => $h, 'bucket' => weekly_bucket_for($h), 'items' => $items];
        }
        if (!valid_date($ps) || !valid_date($pe) || $pe < $ps || (strtotime($pe) - strtotime($ps)) > 13 * 86400) $errors[] = 'The report period is invalid (at most two weeks).';
        if ($title === '' || mb_strlen($title) > 200) $errors[] = 'The report title cannot be empty.';
        if (!$sections) $errors[] = 'There must be at least one section heading.';
        if (!$errors) {
            $week = weekly_week_start($ps);
            $ex = db()->prepare('SELECT id FROM weekly_reports WHERE week_start=? AND kind=?');
            $ex->execute([$week, $kind]);
            $oldId = (int)($ex->fetchColumn() ?: 0);
            require_can('weekly', $oldId ? 'edit' : 'add');
            db()->prepare('INSERT INTO weekly_reports (week_start, kind, period_start, period_end, title, content, file_name, uploaded_by)
                           VALUES (?, ?, ?, ?, ?, ?, NULL, ?)
                           ON DUPLICATE KEY UPDATE period_start=VALUES(period_start), period_end=VALUES(period_end), title=VALUES(title),
                               content=VALUES(content), file_name=NULL, uploaded_by=VALUES(uploaded_by), updated_at=NOW()')
                ->execute([$week, $kind, $ps, $pe, mb_substr($title, 0, 200), json_encode($sections, JSON_UNESCAPED_UNICODE), $uid]);
            audit($oldId ? 'weekly_report_edit' : 'weekly_report_write', 'weekly_reports', ['week' => $week, 'kind' => $kind]);
            $success = ($kind === 'plan' ? 'Weekly plan' : 'Week summary') . ' saved. You can download it below as Word, Excel or PDF.';
        }
    }

    if ($action === 'upload') {
        $f = $_FILES['docx'] ?? null;
        $kindSel = (string)($_POST['kind'] ?? '');
        $name = $f ? mb_substr(basename((string)$f['name']), 0, 200) : '';

        if (!$f || is_array($f['name']) || (int)$f['error'] === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Please select a Word (.docx) file.';
        } elseif ((int)$f['error'] !== UPLOAD_ERR_OK) {
            $errors[] = ((int)$f['error'] === UPLOAD_ERR_INI_SIZE || (int)$f['error'] === UPLOAD_ERR_FORM_SIZE)
                ? 'The file is too large (at most 5 MB).' : 'The file could not be uploaded, please try again.';
        } elseif ((int)$f['size'] > WEEKLY_REPORT_MAX_UPLOAD) {
            $errors[] = 'The file is too large (at most 5 MB).';
        } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'docx') {
            $errors[] = 'Only Word files with the .docx extension are accepted (convert the old .doc format in Word with "Save As > .docx").';
        } elseif (!is_uploaded_file((string)$f['tmp_name'])) {
            $errors[] = 'Invalid upload.';
        } else {
            try {
                $rep = weekly_parse_paragraphs(weekly_docx_paragraphs((string)$f['tmp_name']), $kindSel);
                $week = weekly_week_start($rep['period_start']);

                $ex = db()->prepare('SELECT id FROM weekly_reports WHERE week_start=? AND kind=?');
                $ex->execute([$week, $rep['kind']]);
                $oldId = (int)($ex->fetchColumn() ?: 0);

                // Uploading the same kind for the same week again replaces the old one
                db()->prepare('INSERT INTO weekly_reports (week_start, kind, period_start, period_end, title, content, file_name, uploaded_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE period_start=VALUES(period_start), period_end=VALUES(period_end), title=VALUES(title),
                                   content=VALUES(content), file_name=VALUES(file_name), uploaded_by=VALUES(uploaded_by), updated_at=NOW()')
                    ->execute([$week, $rep['kind'], $rep['period_start'], $rep['period_end'], $rep['title'],
                               json_encode($rep['sections'], JSON_UNESCAPED_UNICODE), $name, $uid]);

                $kindName = t($rep['kind'] === 'plan' ? 'Weekly plan' : 'Week summary');
                audit($oldId ? 'weekly_report_replace' : 'weekly_report_upload', 'weekly_reports', [
                    'week' => $week, 'kind' => $rep['kind'], 'file' => $name,
                    'period' => $rep['period_start'] . ' – ' . $rep['period_end'],
                ]);
                $success = t($oldId ? '%s updated: %s – %s' : '%s added: %s – %s', $kindName,
                    date('d.m.Y', strtotime($rep['period_start'])), date('d.m.Y', strtotime($rep['period_end'])));
            } catch (\PDOException $ex) {
                error_log('Weekly report DB error: ' . $ex->getMessage());
                $errors[] = 'An error occurred while saving the file.';
            } catch (RuntimeException $ex) {
                $errors[] = $ex->getMessage();
            } catch (\Throwable $t) {
                error_log('Weekly report upload error: ' . $t->getMessage());
                $errors[] = 'An unexpected error occurred while processing the file.';
            }
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $st = db()->prepare('SELECT week_start, kind, file_name FROM weekly_reports WHERE id=?');
        $st->execute([$id]);
        if ($row = $st->fetch()) {
            db()->prepare('DELETE FROM weekly_reports WHERE id=?')->execute([$id]);
            audit('weekly_report_delete', 'weekly_reports', ['id' => $id, 'week' => $row['week_start'], 'kind' => $row['kind'], 'file' => $row['file_name']]);
            $success = 'Report deleted.';
        }
    }

    // Redirect after success, so a page reload does not send the form again
    if ($success !== '' && !$errors) {
        $_SESSION['wr_flash'] = $success;
        header('Location: weekly_reports.php');
        exit;
    }
}
if (isset($_SESSION['wr_flash'])) {
    $success = (string)$_SESSION['wr_flash'];
    unset($_SESSION['wr_flash']);
}

// ── Export: Word, Excel, PDF (print page) ──
if (isset($_GET['download'])) {
    if (!$uid) not_found();   // every download needs a sign-in and is logged
    $st = db()->prepare('SELECT * FROM weekly_reports WHERE id=?');
    $st->execute([(int)$_GET['download']]);
    $row = $st->fetch();
    if (!$row) not_found();
    $rep = ['title' => $row['title'], 'period_start' => $row['period_start'], 'period_end' => $row['period_end'],
            'sections' => json_decode((string)$row['content'], true) ?: []];
    $base = t($row['kind'] === 'plan' ? 'Weekly_Plan_' : 'Weekly_Summary_') . date('d.m', strtotime($row['period_start'])) . '-' . date('d.m.Y', strtotime($row['period_end']));
    $fmt = in_array($_GET['format'] ?? '', ['xlsx', 'pdf'], true) ? $_GET['format'] : 'docx';
    audit('weekly_report_export', 'weekly_reports', ['id' => (int)$row['id'], 'format' => $fmt]);
    if ($fmt === 'xlsx') {
        $rows = [[t('Report'), $rep['title']], [t('Report Period'), date('d.m.Y', strtotime($rep['period_start'])) . ' – ' . date('d.m.Y', strtotime($rep['period_end']))]];
        foreach ($rep['sections'] as $s) foreach ($s['items'] ?: ['—'] as $it) $rows[] = [$s['heading'], (string)$it];
        $x = new SimpleXlsx();
        $x->addSheet(t('Report'), [t('Section'), t('Item')], $rows);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $base . '.xlsx"');
        exit($x->generate());
    }
    if ($fmt === 'pdf') {
        // PDF: through the browser's "Save as PDF"; the server needs no extra library
        header('Content-Type: text/html; charset=utf-8'); ?>
<!DOCTYPE html><html lang="<?= lang() ?>"><head><meta charset="utf-8"><title><?= e($base) ?></title>
<style>body{font-family:Arial,sans-serif;font-size:12pt;max-width:17cm;margin:2cm auto;color:#000}h1{font-size:14pt;margin:0 0 6pt}h2{font-size:12pt;margin:14pt 0 4pt}ul{margin:0;padding-left:20pt}li{margin:2pt 0}.np{margin-bottom:16pt;font-family:system-ui,sans-serif}@media print{.np{display:none}body{margin:0 auto}}</style></head>
<body><div class="np"><button onclick="print()">Save as PDF / print</button> <a href="weekly_reports.php">Go back</a></div>
<h1><?= e($rep['title']) ?></h1><p>Report Period: <?= date('d.m.Y', strtotime($rep['period_start'])) ?> – <?= date('d.m.Y', strtotime($rep['period_end'])) ?></p>
<?php foreach ($rep['sections'] as $s): ?><h2><?= e($s['heading']) ?></h2><ul><?php foreach ($s['items'] as $it): ?><li><?= e((string)$it) ?></li><?php endforeach ?></ul><?php endforeach ?>
<script>addEventListener('load', () => setTimeout(() => print(), 300));</script></body></html>
<?php exit; }
    $file = weekly_build_docx($rep);
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $base . '.docx"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    unlink($file);
    exit;
}

// ── Form for writing a report in the panel ──
$writeKind = in_array($_GET['write'] ?? '', ['plan', 'summary'], true) ? $_GET['write'] : '';
if ($writeKind !== '' || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save' && $errors)) {
    if ($writeKind === '') {   // save error: show what was entered again
        $writeKind = ($_POST['kind'] ?? '') === 'plan' ? 'plan' : 'summary';
        $wf = ['title' => (string)($_POST['title'] ?? ''), 'period_start' => (string)($_POST['period_start'] ?? ''), 'period_end' => (string)($_POST['period_end'] ?? ''), 'sections' => []];
        foreach ((array)($_POST['heading'] ?? []) as $i => $h) $wf['sections'][] = ['heading' => (string)$h, 'items' => preg_split('/\R/u', trim((string)($_POST['items'][$i] ?? '')))];
        $existing = false;
    } else {
        $week = valid_date($_GET['week'] ?? '') ? (string)$_GET['week'] : date('Y-m-d');
        $mon = weekly_week_start($week);
        $fri = date('Y-m-d', strtotime($mon . ' +4 days'));
        $st = db()->prepare('SELECT * FROM weekly_reports WHERE week_start=? AND kind=?');
        $st->execute([$mon, $writeKind]);
        $existing = $st->fetch();
        require_can('weekly', $existing ? 'edit' : 'add');
        $wf = $existing
            ? ['title' => $existing['title'], 'period_start' => $existing['period_start'], 'period_end' => $existing['period_end'], 'sections' => json_decode((string)$existing['content'], true) ?: []]
            : ['title' => t($writeKind === 'plan' ? 'Weekly Plan' : 'WEEKLY STATUS AND NEEDS REPORT'), 'period_start' => $mon, 'period_end' => $fri,
               'sections' => weekly_draft($writeKind, $mon, $fri)];
    }
    $inc = db()->query("SELECT i.id, i.title, i.status, i.location_desc, r.name AS room FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id ORDER BY i.status = 'resolved', i.id DESC LIMIT 300")->fetchAll();
    $statusWord = ['open' => 'open', 'in_progress' => 'in progress', 'resolved' => 'fixed'];
    $defPhrase = fn(string $h): string => $writeKind === 'plan' ? 'plan' : (weekly_bucket_for($h) ?? 'issues');
    page_head($writeKind === 'plan' ? 'Write Weekly Plan' : 'Write Friday Summary', 'weekly');
    ?>
<div class="page-heading"><div>
    <h1 class="page-title"><?= $writeKind === 'plan' ? (!empty($existing) ? '📋 Edit Monday Plan' : '📋 Write Monday Plan') : (!empty($existing) ? '🗒️ Edit Friday Summary' : '🗒️ Write Friday Summary') ?></h1>
    <div class="page-subtitle">Items were prepared from the faults in the panel. You can add from the list and change them as you like. One item per line.</div>
</div></div>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>
<form method="post" action="weekly_reports.php" class="card wr-write">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save"><input type="hidden" name="kind" value="<?= e($writeKind) ?>">
    <div class="wr-upload">
        <div class="wr-field wr-grow"><label class="form-label" for="wrTitle">Report title</label><input id="wrTitle" name="title" class="form-control" maxlength="200" required value="<?= e($wf['title']) ?>"></div>
        <div class="wr-field"><label class="form-label" for="wrPs">Period start</label><input type="date" id="wrPs" name="period_start" class="form-control" required value="<?= e($wf['period_start']) ?>"></div>
        <div class="wr-field"><label class="form-label" for="wrPe">Period end</label><input type="date" id="wrPe" name="period_end" class="form-control" required value="<?= e($wf['period_end']) ?>"></div>
    </div>
    <?php foreach ($wf['sections'] as $i => $s): ?>
    <fieldset class="wr-sec">
        <input name="heading[]" class="form-control wr-sec-head" maxlength="120" value="<?= e($s['heading']) ?>" aria-label="Section heading">
        <div class="wr-picker">
            <select class="form-select wr-pick-inc" aria-label="Select fault">
                <option value="">Add from a fault…</option>
                <?php foreach ($inc as $r): $nm = $r['title'] . (($r['room'] || $r['location_desc']) ? ' (' . trim(($r['room'] ?? '') . ($r['location_desc'] ? ' – ' . $r['location_desc'] : ''), ' –') . ')' : ''); ?>
                <option value="<?= e($nm) ?>"><?= e($nm) ?> · <?= e(t($statusWord[$r['status']] ?? '')) ?></option>
                <?php endforeach ?>
            </select>
            <select class="form-select wr-pick-phrase" aria-label="Status">
                <?php foreach (WEEKLY_PHRASES as $key => [$phrase, $lbl]): ?><option value="<?= e(t($phrase, '%s')) ?>" <?= $key === $defPhrase($s['heading']) ? 'selected' : '' ?>><?= e(t($lbl)) ?></option><?php endforeach ?>
            </select>
            <input class="form-control wr-pick-free" placeholder="or write your own…" aria-label="Custom item">
            <button type="button" class="btn btn-secondary wr-pick-add">Add</button>
        </div>
        <textarea name="items[]" class="form-control wr-items" rows="<?= max(3, count($s['items']) + 1) ?>" aria-label="Items"><?= e(implode("\n", array_map('strval', $s['items']))) ?></textarea>
    </fieldset>
    <?php endforeach ?>
    <div class="wr-actions"><a class="btn btn-secondary" href="weekly_reports.php">Cancel</a><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<script>
document.querySelectorAll('.wr-sec').forEach(function (sec) {
    var inc = sec.querySelector('.wr-pick-inc'), ph = sec.querySelector('.wr-pick-phrase'), free = sec.querySelector('.wr-pick-free'), ta = sec.querySelector('.wr-items');
    sec.querySelector('.wr-pick-add').addEventListener('click', function () {
        var line = free.value.trim() || (inc.value ? ph.value.replace('%s', function () { return inc.value; }) : '');
        if (!line) return;
        ta.value = ta.value.replace(/\s+$/, '') + (ta.value.trim() ? '\n' : '') + line;
        ta.rows = Math.max(ta.rows, ta.value.split('\n').length + 1);
        free.value = ''; inc.value = '';
    });
});
</script>
<?php page_foot(); exit; }

// ── List (optional date range) ──
$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
$where = [];
$params = [];
if (valid_date($from)) { $where[] = 'w.period_end >= ?';   $params[] = $from; } else { $from = ''; }
if (valid_date($to))   { $where[] = 'w.period_start <= ?'; $params[] = $to; }   else { $to = ''; }
$sql = 'SELECT w.*, u.username FROM weekly_reports w LEFT JOIN users u ON u.id = w.uploaded_by'
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . ' ORDER BY w.week_start DESC'
     . ($where ? '' : ' LIMIT 60');   // without a filter, the last ~30 weeks
$st = db()->prepare($sql);
$st->execute($params);

$weeks = [];
foreach ($st->fetchAll() as $r) {
    $r['sections'] = json_decode((string)$r['content'], true) ?: [];
    $weeks[$r['week_start']][$r['kind']] = $r;
}

function weekly_range(string $a, string $b): string {
    $ta = strtotime($a); $tb = strtotime($b);
    $ma = MONTHS[(int)date('n', $ta)]; $mb = MONTHS[(int)date('n', $tb)];
    if (date('Y-m', $ta) === date('Y-m', $tb)) return date('j', $ta) . ' – ' . date('j', $tb) . " $mb " . date('Y', $tb);
    if (date('Y', $ta) === date('Y', $tb)) return date('j', $ta) . " $ma – " . date('j', $tb) . " $mb " . date('Y', $tb);
    return date('j', $ta) . " $ma " . date('Y', $ta) . ' – ' . date('j', $tb) . " $mb " . date('Y', $tb);
}

function weekly_items(array $items): string {
    if (!$items) return '<p class="wr-empty">No items.</p>';
    $h = '<ul class="wr-list">';
    foreach ($items as $it) $h .= '<li>' . e((string)$it) . '</li>';
    return $h . '</ul>';
}

function weekly_meta(array $r, bool $isAdmin, bool $canEdit = false): string {
    $id = (int)$r['id'];
    $h = '<div class="wr-meta"><span>' . e($r['file_name'] ?: t('Written in the panel')) . ' · ' . e($r['username'] ?? '—') . ' · '
       . e(date('d.m.Y H:i', strtotime((string)$r['updated_at']))) . '</span>';
    if (!isset($_SESSION['uid'])) return $h . '</div>';   // visitors: the download link is never shown
    $h .= '<span class="wr-export"><a href="weekly_reports.php?download=' . $id . '&amp;format=docx">Word</a>'
       . '<a href="weekly_reports.php?download=' . $id . '&amp;format=xlsx">Excel</a>'
       . '<a href="weekly_reports.php?download=' . $id . '&amp;format=pdf" target="_blank" rel="noopener">PDF</a>'
       . ($canEdit ? '<a href="weekly_reports.php?write=' . e($r['kind']) . '&amp;week=' . e($r['week_start']) . '">✏️ Edit</a>' : '') . '</span>';
    if ($isAdmin) {
        $h .= '<form method="post" onsubmit="return confirm(\'Delete this report?\')">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button type="submit" class="wr-del" title="Delete" aria-label="Delete report">🗑️</button></form>';
    }
    return $h . '</div>';
}

page_head('Weekly Reports', 'weekly');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Weekly Reports</h1>
        <div class="page-subtitle">Monday plan and Friday summary, week by week side by side</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<?php if ($canAdd): ?>
<form method="get" class="card wr-upload wr-new">
    <div class="wr-field"><label class="form-label" for="wrWeek">Week</label><input type="date" id="wrWeek" name="week" class="form-control" value="<?= e(date('Y-m-d')) ?>"></div>
    <button type="submit" name="write" value="plan" class="btn btn-primary">📋 Write Monday plan</button>
    <button type="submit" name="write" value="summary" class="btn btn-primary">🗒️ Write Friday summary</button>
    <p class="wr-hint">The panel drafts the report from that week's faults; you edit and save it. A saved report can be downloaded as Word, Excel or PDF.</p>
</form>
<details class="card">
    <summary class="wr-hint">Upload a Word file if you have one</summary>
    <form method="post" enctype="multipart/form-data" class="wr-upload">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= WEEKLY_REPORT_MAX_UPLOAD ?>">
        <div class="wr-field wr-grow">
            <label class="form-label" for="wrFile">Word file (.docx)</label>
            <input type="file" name="docx" id="wrFile" class="form-control" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
        </div>
        <div class="wr-field">
            <label class="form-label" for="wrKind">Type</label>
            <select name="kind" id="wrKind" class="form-select">
                <option value="">Detect automatically</option>
                <option value="plan">Monday plan</option>
                <option value="summary">Friday summary</option>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Upload</button>
    </form>
    <p class="wr-hint">The first line must be “Report Period: 07.12.2026 – 11.12.2026”. Sections are numbered headings such as “1. Positive Developments”, “2. Problems Encountered”, with the content as bullet items. Uploading the same type for the same week again replaces the old one.</p>
</details>
<?php endif ?>

<form method="get" class="card wr-filter">
    <div class="wr-field"><label class="form-label" for="wrFrom">Start</label><input type="date" id="wrFrom" name="from" class="form-control" value="<?= e($from) ?>"></div>
    <div class="wr-field"><label class="form-label" for="wrTo">End</label><input type="date" id="wrTo" name="to" class="form-control" value="<?= e($to) ?>"></div>
    <button type="submit" class="btn btn-secondary">Filter</button>
    <?php if ($from || $to): ?><a class="btn btn-secondary" href="weekly_reports.php">Clear</a><?php endif ?>
</form>

<?php if (!$weeks): ?>
    <div class="card wr-empty-card">No weekly reports in this range.<?= $canAdd ? ' You can write a report or upload a Word file above.' : '' ?></div>
<?php endif ?>

<?php foreach ($weeks as $weekStart => $w):
    $plan = $w['plan'] ?? null;
    $sum  = $w['summary'] ?? null;
    $ref  = $sum ?: $plan;
?>
<section class="card wr-week">
    <header class="wr-week-head">
        <h2 class="wr-week-title"><?= e(weekly_range($ref['period_start'], $ref['period_end'])) ?></h2>
        <div class="wr-chips">
            <span class="chip chip-sm <?= $plan ? 'chip-blue' : 'chip-grey' ?>">Plan <?= $plan ? '✓' : '–' ?></span>
            <span class="chip chip-sm <?= $sum ? 'chip-green' : 'chip-grey' ?>">Summary <?= $sum ? '✓' : '–' ?></span>
        </div>
    </header>
    <div class="wr-cols">
        <div class="wr-col">
            <h3 class="wr-col-title">📋 Monday Plan</h3>
            <?php if ($plan): ?>
                <?php foreach ($plan['sections'] as $s): ?>
                    <div class="wr-block"><h4><?= e($s['heading']) ?></h4><?= weekly_items($s['items']) ?></div>
                <?php endforeach ?>
                <?= weekly_meta($plan, $canDel, $canEdit) ?>
            <?php else: ?>
                <p class="wr-empty">No plan uploaded for this week.</p>
            <?php endif ?>
        </div>
        <div class="wr-col">
            <h3 class="wr-col-title">🗒️ Friday Summary</h3>
            <?php if ($sum):
                $byBucket = []; $other = [];
                foreach ($sum['sections'] as $s) {
                    if (!empty($s['bucket']) && isset(WEEKLY_BUCKETS[$s['bucket']])) {
                        $byBucket[$s['bucket']] = array_merge($byBucket[$s['bucket']] ?? [], $s['items']);
                    } else {
                        $other[] = $s;
                    }
                }
            ?>
                <?php foreach (WEEKLY_BUCKETS as $key => $b): ?>
                    <div class="wr-block wr-<?= $key ?>">
                        <h4><?= $b['icon'] ?> <?= e(t($b['label'])) ?></h4>
                        <?= isset($byBucket[$key]) ? weekly_items($byBucket[$key]) : '<p class="wr-empty">Not specified.</p>' ?>
                    </div>
                <?php endforeach ?>
                <?php foreach ($other as $s): ?>
                    <div class="wr-block"><h4><?= e($s['heading']) ?></h4><?= weekly_items($s['items']) ?></div>
                <?php endforeach ?>
                <?= weekly_meta($sum, $canDel, $canEdit) ?>
            <?php else: ?>
                <p class="wr-empty">No summary uploaded for this week.</p>
            <?php endif ?>
        </div>
    </div>
</section>
<?php endforeach ?>

<?php page_foot(); ?>
