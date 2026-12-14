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

// ── POST: yükleme ve silme yalnızca yöneticiye açık ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$uid) not_found();
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') { if (!$canAdd && !$canEdit) not_found(); }   // yeni kayıt add, var olanı değiştirmek edit ister (aşağıda)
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
        if (!valid_date($ps) || !valid_date($pe) || $pe < $ps || (strtotime($pe) - strtotime($ps)) > 13 * 86400) $errors[] = 'Rapor dönemi geçersiz (en fazla iki hafta).';
        if ($title === '' || mb_strlen($title) > 200) $errors[] = 'Rapor başlığı boş olamaz.';
        if (!$sections) $errors[] = 'En az bir bölüm başlığı olmalı.';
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
            $success = ($kind === 'plan' ? 'Haftalık plan' : 'Hafta özeti') . ' kaydedildi. Aşağıdan Word, Excel veya PDF olarak indirebilirsiniz.';
        }
    }

    if ($action === 'upload') {
        $f = $_FILES['docx'] ?? null;
        $kindSel = (string)($_POST['kind'] ?? '');
        $name = $f ? mb_substr(basename((string)$f['name']), 0, 200) : '';

        if (!$f || is_array($f['name']) || (int)$f['error'] === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Lütfen bir Word (.docx) dosyası seçin.';
        } elseif ((int)$f['error'] !== UPLOAD_ERR_OK) {
            $errors[] = ((int)$f['error'] === UPLOAD_ERR_INI_SIZE || (int)$f['error'] === UPLOAD_ERR_FORM_SIZE)
                ? 'Dosya çok büyük (en fazla 5 MB).' : 'Dosya yüklenemedi, lütfen tekrar deneyin.';
        } elseif ((int)$f['size'] > WEEKLY_REPORT_MAX_UPLOAD) {
            $errors[] = 'Dosya çok büyük (en fazla 5 MB).';
        } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'docx') {
            $errors[] = 'Yalnızca .docx uzantılı Word dosyaları kabul edilir (eski .doc biçimini Word\'de "Farklı Kaydet > .docx" ile çevirin).';
        } elseif (!is_uploaded_file((string)$f['tmp_name'])) {
            $errors[] = 'Geçersiz yükleme.';
        } else {
            try {
                $rep = weekly_parse_paragraphs(weekly_docx_paragraphs((string)$f['tmp_name']), $kindSel);
                $week = weekly_week_start($rep['period_start']);

                $ex = db()->prepare('SELECT id FROM weekly_reports WHERE week_start=? AND kind=?');
                $ex->execute([$week, $rep['kind']]);
                $oldId = (int)($ex->fetchColumn() ?: 0);

                // Aynı haftanın aynı türü tekrar yüklenirse eskisinin yerine geçer
                db()->prepare('INSERT INTO weekly_reports (week_start, kind, period_start, period_end, title, content, file_name, uploaded_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE period_start=VALUES(period_start), period_end=VALUES(period_end), title=VALUES(title),
                                   content=VALUES(content), file_name=VALUES(file_name), uploaded_by=VALUES(uploaded_by), updated_at=NOW()')
                    ->execute([$week, $rep['kind'], $rep['period_start'], $rep['period_end'], $rep['title'],
                               json_encode($rep['sections'], JSON_UNESCAPED_UNICODE), $name, $uid]);

                $kindTr = t($rep['kind'] === 'plan' ? 'Haftalık plan' : 'Hafta özeti');
                audit($oldId ? 'weekly_report_replace' : 'weekly_report_upload', 'weekly_reports', [
                    'week' => $week, 'kind' => $rep['kind'], 'file' => $name,
                    'period' => $rep['period_start'] . ' – ' . $rep['period_end'],
                ]);
                $success = t($oldId ? '%s güncellendi: %s – %s' : '%s eklendi: %s – %s', $kindTr,
                    date('d.m.Y', strtotime($rep['period_start'])), date('d.m.Y', strtotime($rep['period_end'])));
            } catch (\PDOException $ex) {
                error_log('Haftalik rapor DB hatasi: ' . $ex->getMessage());
                $errors[] = 'Dosya kaydedilirken bir hata oluştu.';
            } catch (RuntimeException $ex) {
                $errors[] = $ex->getMessage();
            } catch (\Throwable $t) {
                error_log('Haftalik rapor yukleme hatasi: ' . $t->getMessage());
                $errors[] = 'Dosya işlenirken beklenmeyen bir hata oluştu.';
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
            $success = 'Rapor silindi.';
        }
    }

    // Başarılı işlemden sonra yönlendir: sayfa yenilenince form tekrar gönderilmesin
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

// ── Dışa aktarma: Word, Excel, PDF (yazdırma sayfası) ──
if (isset($_GET['indir'])) {
    if (!$uid) not_found();   // her indirme giriş ister ve kayda geçer
    $st = db()->prepare('SELECT * FROM weekly_reports WHERE id=?');
    $st->execute([(int)$_GET['indir']]);
    $row = $st->fetch();
    if (!$row) not_found();
    $rep = ['title' => $row['title'], 'period_start' => $row['period_start'], 'period_end' => $row['period_end'],
            'sections' => json_decode((string)$row['content'], true) ?: []];
    $base = t($row['kind'] === 'plan' ? 'Haftalik_Plan_' : 'Haftalik_Ozet_') . date('d.m', strtotime($row['period_start'])) . '-' . date('d.m.Y', strtotime($row['period_end']));
    $fmt = in_array($_GET['bicim'] ?? '', ['xlsx', 'pdf'], true) ? $_GET['bicim'] : 'docx';
    audit('weekly_report_export', 'weekly_reports', ['id' => (int)$row['id'], 'format' => $fmt]);
    if ($fmt === 'xlsx') {
        $rows = [[t('Rapor'), $rep['title']], [t('Rapor Dönemi'), date('d.m.Y', strtotime($rep['period_start'])) . ' – ' . date('d.m.Y', strtotime($rep['period_end']))]];
        foreach ($rep['sections'] as $s) foreach ($s['items'] ?: ['—'] as $it) $rows[] = [$s['heading'], (string)$it];
        $x = new SimpleXlsx();
        $x->addSheet(t('Rapor'), [t('Bölüm'), t('Madde')], $rows);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $base . '.xlsx"');
        exit($x->generate());
    }
    if ($fmt === 'pdf') {
        // PDF: tarayıcının "PDF olarak kaydet" özelliğiyle; sunucuya ek kütüphane gerekmez
        header('Content-Type: text/html; charset=utf-8'); ?>
<!DOCTYPE html><html lang="<?= lang() ?>"><head><meta charset="utf-8"><title><?= e($base) ?></title>
<style>body{font-family:Arial,sans-serif;font-size:12pt;max-width:17cm;margin:2cm auto;color:#000}h1{font-size:14pt;margin:0 0 6pt}h2{font-size:12pt;margin:14pt 0 4pt}ul{margin:0;padding-left:20pt}li{margin:2pt 0}.np{margin-bottom:16pt;font-family:system-ui,sans-serif}@media print{.np{display:none}body{margin:0 auto}}</style></head>
<body><div class="np"><button onclick="print()">PDF olarak kaydet / yazdır</button> <a href="weekly_reports.php">Geri dön</a></div>
<h1><?= e($rep['title']) ?></h1><p>Rapor Dönemi: <?= date('d.m.Y', strtotime($rep['period_start'])) ?> – <?= date('d.m.Y', strtotime($rep['period_end'])) ?></p>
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

// ── Panelde rapor yazma formu ──
$writeKind = in_array($_GET['yaz'] ?? '', ['plan', 'summary'], true) ? $_GET['yaz'] : '';
if ($writeKind !== '' || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save' && $errors)) {
    if ($writeKind === '') {   // kaydetme hatası: girilenleri geri göster
        $writeKind = ($_POST['kind'] ?? '') === 'plan' ? 'plan' : 'summary';
        $wf = ['title' => (string)($_POST['title'] ?? ''), 'period_start' => (string)($_POST['period_start'] ?? ''), 'period_end' => (string)($_POST['period_end'] ?? ''), 'sections' => []];
        foreach ((array)($_POST['heading'] ?? []) as $i => $h) $wf['sections'][] = ['heading' => (string)$h, 'items' => preg_split('/\R/u', trim((string)($_POST['items'][$i] ?? '')))];
        $existing = false;
    } else {
        $hafta = valid_date($_GET['hafta'] ?? '') ? (string)$_GET['hafta'] : date('Y-m-d');
        $mon = weekly_week_start($hafta);
        $fri = date('Y-m-d', strtotime($mon . ' +4 days'));
        $st = db()->prepare('SELECT * FROM weekly_reports WHERE week_start=? AND kind=?');
        $st->execute([$mon, $writeKind]);
        $existing = $st->fetch();
        require_can('weekly', $existing ? 'edit' : 'add');
        $wf = $existing
            ? ['title' => $existing['title'], 'period_start' => $existing['period_start'], 'period_end' => $existing['period_end'], 'sections' => json_decode((string)$existing['content'], true) ?: []]
            : ['title' => $writeKind === 'plan' ? 'Haftalık Plan' : 'HAFTALIK DURUM VE İHTİYAÇ RAPORU', 'period_start' => $mon, 'period_end' => $fri,
               'sections' => weekly_draft($writeKind, $mon, $fri)];
    }
    $inc = db()->query("SELECT i.id, i.title, i.status, i.location_desc, r.name AS room FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id ORDER BY i.status = 'resolved', i.id DESC LIMIT 300")->fetchAll();
    $statusTr = ['open' => 'açık', 'in_progress' => 'sürüyor', 'resolved' => 'giderildi'];
    $phrases = ['giderilecektir.' => 'yapılacak (plan)', 'giderilmiştir.' => 'yapıldı', 'bildirilmiştir.' => 'yeni bildirildi', 'için çalışma devam etmektedir.' => 'devam ediyor', 'henüz giderilememiştir.' => 'yapılamadı'];
    $defPhrase = fn(string $h): string => $writeKind === 'plan' ? 'giderilecektir.' : (['done' => 'giderilmiştir.', 'issues' => 'bildirilmiştir.', 'partial' => 'için çalışma devam etmektedir.', 'notdone' => 'henüz giderilememiştir.'][weekly_bucket_for($h) ?? ''] ?? 'bildirilmiştir.');
    page_head($writeKind === 'plan' ? 'Haftalık Plan Yaz' : 'Cuma Özeti Yaz', 'weekly');
    ?>
<div class="page-heading"><div>
    <h1 class="page-title"><?= $writeKind === 'plan' ? '📋 Pazartesi Planı' : '🗒️ Cuma Özeti' ?> <?= !empty($existing) ? 'Düzenle' : 'Yaz' ?></h1>
    <div class="page-subtitle">Maddeler paneldeki arızalardan hazırlandı. Listeden ekleyebilir, istediğiniz gibi değiştirebilirsiniz. Her satır bir madde.</div>
</div></div>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>
<form method="post" action="weekly_reports.php" class="card wr-write">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save"><input type="hidden" name="kind" value="<?= e($writeKind) ?>">
    <div class="wr-upload">
        <div class="wr-field wr-grow"><label class="form-label" for="wrTitle">Rapor başlığı</label><input id="wrTitle" name="title" class="form-control" maxlength="200" required value="<?= e($wf['title']) ?>"></div>
        <div class="wr-field"><label class="form-label" for="wrPs">Dönem başı</label><input type="date" id="wrPs" name="period_start" class="form-control" required value="<?= e($wf['period_start']) ?>"></div>
        <div class="wr-field"><label class="form-label" for="wrPe">Dönem sonu</label><input type="date" id="wrPe" name="period_end" class="form-control" required value="<?= e($wf['period_end']) ?>"></div>
    </div>
    <?php foreach ($wf['sections'] as $i => $s): ?>
    <fieldset class="wr-sec">
        <input name="heading[]" class="form-control wr-sec-head" maxlength="120" value="<?= e($s['heading']) ?>" aria-label="Bölüm başlığı">
        <div class="wr-picker">
            <select class="form-select wr-pick-inc" aria-label="Arıza seç">
                <option value="">Arızadan ekle…</option>
                <?php foreach ($inc as $r): $nm = $r['title'] . (($r['room'] || $r['location_desc']) ? ' (' . trim(($r['room'] ?? '') . ($r['location_desc'] ? ' – ' . $r['location_desc'] : ''), ' –') . ')' : ''); ?>
                <option value="<?= e($nm) ?>"><?= e($nm) ?> · <?= e(t($statusTr[$r['status']] ?? '')) ?></option>
                <?php endforeach ?>
            </select>
            <select class="form-select wr-pick-phrase" aria-label="Durum">
                <?php foreach ($phrases as $ph => $lbl): ?><option value="<?= e($ph) ?>" <?= $ph === $defPhrase($s['heading']) ? 'selected' : '' ?>><?= e(t($lbl)) ?></option><?php endforeach ?>
            </select>
            <input class="form-control wr-pick-free" placeholder="veya kendiniz yazın…" aria-label="Serbest madde">
            <button type="button" class="btn btn-secondary wr-pick-add">Ekle</button>
        </div>
        <textarea name="items[]" class="form-control wr-items" rows="<?= max(3, count($s['items']) + 1) ?>" aria-label="Maddeler"><?= e(implode("\n", array_map('strval', $s['items']))) ?></textarea>
    </fieldset>
    <?php endforeach ?>
    <div class="wr-actions"><a class="btn btn-secondary" href="weekly_reports.php">Vazgeç</a><button type="submit" class="btn btn-primary">Kaydet</button></div>
</form>
<script>
document.querySelectorAll('.wr-sec').forEach(function (sec) {
    var inc = sec.querySelector('.wr-pick-inc'), ph = sec.querySelector('.wr-pick-phrase'), free = sec.querySelector('.wr-pick-free'), ta = sec.querySelector('.wr-items');
    sec.querySelector('.wr-pick-add').addEventListener('click', function () {
        var line = free.value.trim() || (inc.value ? inc.value + ' ' + (ph.value.indexOf('için') === 0 ? '' : 'sorunu ') + ph.value : '');
        if (!line) return;
        ta.value = ta.value.replace(/\s+$/, '') + (ta.value.trim() ? '\n' : '') + line;
        ta.rows = Math.max(ta.rows, ta.value.split('\n').length + 1);
        free.value = ''; inc.value = '';
    });
});
</script>
<?php page_foot(); exit; }

// ── Listeleme (isteğe bağlı tarih aralığı) ──
$from = (string)($_GET['from'] ?? '');
$to   = (string)($_GET['to'] ?? '');
$where = [];
$params = [];
if (valid_date($from)) { $where[] = 'w.period_end >= ?';   $params[] = $from; } else { $from = ''; }
if (valid_date($to))   { $where[] = 'w.period_start <= ?'; $params[] = $to; }   else { $to = ''; }
$sql = 'SELECT w.*, u.username FROM weekly_reports w LEFT JOIN users u ON u.id = w.uploaded_by'
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . ' ORDER BY w.week_start DESC'
     . ($where ? '' : ' LIMIT 60');   // filtre yoksa son ~30 hafta
$st = db()->prepare($sql);
$st->execute($params);

$weeks = [];
foreach ($st->fetchAll() as $r) {
    $r['sections'] = json_decode((string)$r['content'], true) ?: [];
    $weeks[$r['week_start']][$r['kind']] = $r;
}

function weekly_range_tr(string $a, string $b): string {
    $ta = strtotime($a); $tb = strtotime($b);
    $ma = MONTHS_TR[(int)date('n', $ta)]; $mb = MONTHS_TR[(int)date('n', $tb)];
    if (date('Y-m', $ta) === date('Y-m', $tb)) return date('j', $ta) . ' – ' . date('j', $tb) . " $mb " . date('Y', $tb);
    if (date('Y', $ta) === date('Y', $tb)) return date('j', $ta) . " $ma – " . date('j', $tb) . " $mb " . date('Y', $tb);
    return date('j', $ta) . " $ma " . date('Y', $ta) . ' – ' . date('j', $tb) . " $mb " . date('Y', $tb);
}

function weekly_items(array $items): string {
    if (!$items) return '<p class="wr-empty">Madde yok.</p>';
    $h = '<ul class="wr-list">';
    foreach ($items as $it) $h .= '<li>' . e((string)$it) . '</li>';
    return $h . '</ul>';
}

function weekly_meta(array $r, bool $isAdmin, bool $canEdit = false): string {
    $id = (int)$r['id'];
    $h = '<div class="wr-meta"><span>' . e($r['file_name'] ?: t('Panelde yazıldı')) . ' · ' . e($r['username'] ?? '—') . ' · '
       . e(date('d.m.Y H:i', strtotime((string)$r['updated_at']))) . '</span>';
    if (!isset($_SESSION['uid'])) return $h . '</div>';   // ziyaretçi: indirme bağlantısı hiç gösterilmez
    $h .= '<span class="wr-export"><a href="weekly_reports.php?indir=' . $id . '&amp;bicim=docx">Word</a>'
       . '<a href="weekly_reports.php?indir=' . $id . '&amp;bicim=xlsx">Excel</a>'
       . '<a href="weekly_reports.php?indir=' . $id . '&amp;bicim=pdf" target="_blank" rel="noopener">PDF</a>'
       . ($canEdit ? '<a href="weekly_reports.php?yaz=' . e($r['kind']) . '&amp;hafta=' . e($r['week_start']) . '">✏️ Düzenle</a>' : '') . '</span>';
    if ($isAdmin) {
        $h .= '<form method="post" onsubmit="return confirm(\'Bu rapor silinsin mi?\')">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button type="submit" class="wr-del" title="Sil" aria-label="Raporu sil">🗑️</button></form>';
    }
    return $h . '</div>';
}

page_head('Haftalık Raporlar', 'weekly');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Haftalık Raporlar</h1>
        <div class="page-subtitle">Pazartesi planı ve cuma özeti, hafta hafta yan yana</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<?php if ($canAdd): ?>
<form method="get" class="card wr-upload wr-new">
    <div class="wr-field"><label class="form-label" for="wrWeek">Hafta</label><input type="date" id="wrWeek" name="hafta" class="form-control" value="<?= e(date('Y-m-d')) ?>"></div>
    <button type="submit" name="yaz" value="plan" class="btn btn-primary">📋 Pazartesi planı yaz</button>
    <button type="submit" name="yaz" value="summary" class="btn btn-primary">🗒️ Cuma özeti yaz</button>
    <p class="wr-hint">Panel, o haftanın arızalarından taslak hazırlar; siz düzenleyip kaydedersiniz. Kaydedilen rapor Word, Excel veya PDF olarak indirilebilir.</p>
</form>
<details class="card">
    <summary class="wr-hint">Elinizde Word dosyası varsa yükleyin</summary>
    <form method="post" enctype="multipart/form-data" class="wr-upload">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= WEEKLY_REPORT_MAX_UPLOAD ?>">
        <div class="wr-field wr-grow">
            <label class="form-label" for="wrFile">Word dosyası (.docx)</label>
            <input type="file" name="docx" id="wrFile" class="form-control" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
        </div>
        <div class="wr-field">
            <label class="form-label" for="wrKind">Tür</label>
            <select name="kind" id="wrKind" class="form-select">
                <option value="">Otomatik algıla</option>
                <option value="plan">Pazartesi planı</option>
                <option value="summary">Cuma özeti</option>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Yükle</button>
    </form>
    <p class="wr-hint">İlk satırda “Rapor Dönemi: 07.12.2026 – 11.12.2026” olmalı. Bölümler “1. Olumlu Gelişmeler”, “2. Yaşanan Aksaklıklar” gibi numaralı başlık, içerik madde madde. Aynı haftanın aynı türü yeniden yüklenirse eskisinin yerine geçer.</p>
</details>
<?php endif ?>

<form method="get" class="card wr-filter">
    <div class="wr-field"><label class="form-label" for="wrFrom">Başlangıç</label><input type="date" id="wrFrom" name="from" class="form-control" value="<?= e($from) ?>"></div>
    <div class="wr-field"><label class="form-label" for="wrTo">Bitiş</label><input type="date" id="wrTo" name="to" class="form-control" value="<?= e($to) ?>"></div>
    <button type="submit" class="btn btn-secondary">Filtrele</button>
    <?php if ($from || $to): ?><a class="btn btn-secondary" href="weekly_reports.php">Temizle</a><?php endif ?>
</form>

<?php if (!$weeks): ?>
    <div class="card wr-empty-card">Bu aralıkta haftalık rapor yok.<?= $canAdd ? ' Yukarıdan rapor yazabilir ya da Word dosyası yükleyebilirsiniz.' : '' ?></div>
<?php endif ?>

<?php foreach ($weeks as $weekStart => $w):
    $plan = $w['plan'] ?? null;
    $sum  = $w['summary'] ?? null;
    $ref  = $sum ?: $plan;
?>
<section class="card wr-week">
    <header class="wr-week-head">
        <h2 class="wr-week-title"><?= e(weekly_range_tr($ref['period_start'], $ref['period_end'])) ?></h2>
        <div class="wr-chips">
            <span class="chip chip-sm <?= $plan ? 'chip-blue' : 'chip-grey' ?>">Plan <?= $plan ? '✓' : 'yok' ?></span>
            <span class="chip chip-sm <?= $sum ? 'chip-green' : 'chip-grey' ?>">Özet <?= $sum ? '✓' : 'yok' ?></span>
        </div>
    </header>
    <div class="wr-cols">
        <div class="wr-col">
            <h3 class="wr-col-title">📋 Pazartesi Planı</h3>
            <?php if ($plan): ?>
                <?php foreach ($plan['sections'] as $s): ?>
                    <div class="wr-block"><h4><?= e($s['heading']) ?></h4><?= weekly_items($s['items']) ?></div>
                <?php endforeach ?>
                <?= weekly_meta($plan, $canDel, $canEdit) ?>
            <?php else: ?>
                <p class="wr-empty">Bu hafta için plan yüklenmedi.</p>
            <?php endif ?>
        </div>
        <div class="wr-col">
            <h3 class="wr-col-title">🗒️ Cuma Özeti</h3>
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
                        <?= isset($byBucket[$key]) ? weekly_items($byBucket[$key]) : '<p class="wr-empty">Belirtilmemiş.</p>' ?>
                    </div>
                <?php endforeach ?>
                <?php foreach ($other as $s): ?>
                    <div class="wr-block"><h4><?= e($s['heading']) ?></h4><?= weekly_items($s['items']) ?></div>
                <?php endforeach ?>
                <?= weekly_meta($sum, $canDel, $canEdit) ?>
            <?php else: ?>
                <p class="wr-empty">Bu hafta için özet yüklenmedi.</p>
            <?php endif ?>
        </div>
    </div>
</section>
<?php endforeach ?>

<?php page_foot(); ?>
