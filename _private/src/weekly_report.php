<?php
declare(strict_types=1);

/**
 * Weekly reports: reads a Word (.docx) file and splits it into sections.
 * Needs no extra library; reads word/document.xml with ZipArchive.
 */

const WEEKLY_REPORT_MAX_UPLOAD = 5 * 1024 * 1024;   // uploaded file
const WEEKLY_REPORT_MAX_XML    = 20 * 1024 * 1024;  // unpacked document.xml (against zip bombs)

// Group to show, chosen by a keyword in the summary headings (Turkish words: lang_tr_reports.php)
const WEEKLY_BUCKETS = [
    'done'    => ['label' => 'Done',       'icon' => '✅', 'words' => ['positive', 'done', 'completed', 'achieved']],
    'partial' => ['label' => 'Unfinished', 'icon' => '⏳', 'words' => ['unfinished', 'in progress', 'ongoing', 'partial']],
    'notdone' => ['label' => 'Not done',   'icon' => '⛔', 'words' => ['not done', 'could not', 'postponed', 'cancelled']],
    'issues'  => ['label' => 'Problems',   'icon' => '⚠️', 'words' => ['problem', 'issue', 'fault', 'negative']],
];

// Sentence added for an incident => label in the list. Keys: 'plan' and the groups above.
const WEEKLY_PHRASES = [
    'plan'    => ['%s will be fixed.', 'to do (plan)'],
    'done'    => ['%s has been fixed.', 'done'],
    'issues'  => ['%s has been reported.', 'newly reported'],
    'partial' => ['Work on %s is ongoing.', 'ongoing'],
    'notdone' => ['%s could not be fixed yet.', 'could not be done'],
];

/** Words and patterns of Turkish reports, so that uploaded Turkish Word files are read too. */
function weekly_tr(): array {
    static $w;
    return $w ??= require __DIR__ . '/lang_tr_reports.php';
}

function weekly_bucket_for(string $heading): ?string {
    $h = mb_strtolower($heading);
    // a negative heading can also contain a positive word ("not done"), so the negative groups are tried first
    foreach (['issues', 'notdone', 'partial', 'done'] as $key) {
        foreach (array_merge(WEEKLY_BUCKETS[$key]['words'], weekly_tr()['words'][$key]) as $w) {
            if (str_contains($h, $w)) return $key;
        }
    }
    return null;
}

/** "07.12.2026" / "7/12/2026" -> "2026-12-07" */
function weekly_parse_date(string $s): ?string {
    if (!preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return null;
    return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
}

/**
 * Returns the paragraphs of a .docx file: [['text'=>..., 'heading'=>bool, 'list'=>bool], ...]
 * Throws RuntimeException on error (the message can be shown to the user).
 */
function weekly_docx_paragraphs(string $path): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The server has no ZipArchive (PHP zip) extension.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('The file is not a valid Word (.docx) file.');
    $stat = $zip->statName('word/document.xml');
    if ($stat === false) { $zip->close(); throw new RuntimeException('The content of the Word document was not found.'); }
    if ($stat['size'] > WEEKLY_REPORT_MAX_XML) { $zip->close(); throw new RuntimeException('The document content is too large.'); }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false || $xml === '') throw new RuntimeException('The Word document could not be read.');
    if (stripos($xml, '<!DOCTYPE') !== false) throw new RuntimeException('The Word document is in an unsupported format.'); // Against XML entity attacks

    $doc = new DOMDocument();
    // LIBXML_NONET: no external sources are fetched; entities are not expanded
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) throw new RuntimeException('The Word document looks damaged.');
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    $out = [];
    // In document order, paragraphs inside tables included
    foreach ($xp->query('//w:body//w:p') as $p) {
        $text = '';
        foreach ($xp->query('.//w:t | .//w:tab | .//w:br', $p) as $n) {
            $text .= ($n->localName === 't') ? $n->textContent : ' ';
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '') continue;

        $style = '';
        $st = $xp->query('./w:pPr/w:pStyle/@w:val', $p)->item(0);
        if ($st) $style = mb_strtolower($st->nodeValue);
        $isList = $xp->query('./w:pPr/w:numPr', $p)->length > 0;

        // Is all text in the paragraph bold? (headings made bold by hand)
        $runs = $xp->query('.//w:r[w:t]', $p);
        $bold = $runs->length > 0;
        foreach ($runs as $r) {
            $b = $xp->query('./w:rPr/w:b', $r)->item(0);
            if (!$b || in_array($b->getAttribute('w:val'), ['0', 'false'], true)) { $bold = false; break; }
        }

        $isHeading = (bool)preg_match('/^(heading|title|' . weekly_tr()['heading'] . ')/u', $style) || ($bold && !$isList && mb_strlen($text) <= 120);
        $out[] = ['text' => $text, 'heading' => $isHeading, 'list' => $isList];
    }
    return $out;
}

/**
 * Turns paragraphs into a report:
 * ['kind'=>'plan'|'summary', 'title'=>..., 'period_start'=>Y-m-d, 'period_end'=>Y-m-d, 'sections'=>[['heading'=>..., 'bucket'=>?, 'items'=>[...]]]]
 */
function weekly_parse_paragraphs(array $paras, string $forceKind = ''): array {
    $start = $end = null;
    $title = '';
    $sections = [];
    $cur = null;
    $isPlan = false;

    foreach ($paras as $p) {
        $t = $p['text'];

        if ($start === null && preg_match('/(?:report\s*period|' . weekly_tr()['period'] . ')\s*:?\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\s*[–—\-]+\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})/iu', $t, $m)) {
            $start = weekly_parse_date($m[1]);
            $end   = weekly_parse_date($m[2]);
            continue;
        }
        if (preg_match('/weekly\s+plan|this\s+week|' . weekly_tr()['plan'] . '/iu', $t)) $isPlan = true;

        // a numbered line such as "1. Positive Developments" or a Word heading = a new section
        $numbered = preg_match('/^\d{1,2}[.)]\s+(\S.{0,118})$/u', $t, $nm) && !$p['list'];
        if ($numbered || $p['heading']) {
            $heading = $t;
            if ($cur === null && $title === '' && !$numbered && empty($sections)) {
                // The first heading of the document is the report name ("Weekly Plan", "Weekly Summary" ...)
                $title = $t;
                continue;
            }
            if ($cur !== null) $sections[] = $cur;
            $cur = ['heading' => $heading, 'bucket' => weekly_bucket_for($heading), 'items' => []];
            continue;
        }

        if ($cur === null) {
            if ($title === '') $title = $t;   // the first line if no heading style was used
            continue;                          // explanation lines before the first section are skipped
        }
        // Strip bullet characters
        $cur['items'][] = preg_replace('/^[•\-\*▪●◦·–]\s*/u', '', $t);
    }
    if ($cur !== null) $sections[] = $cur;

    if ($start === null || $end === null) {
        throw new RuntimeException('No "Report Period: DD.MM.YYYY – DD.MM.YYYY" line was found in the document.');
    }
    if ($end < $start) throw new RuntimeException('The end date of the report period is before the start.');
    if ((strtotime($end) - strtotime($start)) > 13 * 86400) throw new RuntimeException('The report period cannot be longer than two weeks.');
    if (!$sections) throw new RuntimeException('No section heading in the form "1. ..." was found in the document.');

    $kind = in_array($forceKind, ['plan', 'summary'], true) ? $forceKind : ($isPlan ? 'plan' : 'summary');
    return [
        'kind'         => $kind,
        'title'        => mb_substr($title !== '' ? $title : t($kind === 'plan' ? 'Weekly Plan' : 'Weekly Summary'), 0, 200),
        'period_start' => $start,
        'period_end'   => $end,
        'sections'     => $sections,
    ];
}

/** Monday of the week the report belongs to */
function weekly_week_start(string $date): string {
    return date('Y-m-d', strtotime($date . ' -' . ((int)date('N', strtotime($date)) - 1) . ' days'));
}

/** Builds a .docx in the report layout from a list of paragraphs (template: report_template.docx). Returns the file path. */
function weekly_build_docx(array $rep): string {
    $x = fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $p = fn(string $style, string $text, bool $bold = false): string =>
        '<w:p><w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr><w:r>' . ($bold ? '<w:rPr><w:bCs/><w:b/></w:rPr>' : '')
        . '<w:t xml:space="preserve">' . $x($text) . '</w:t></w:r></w:p>';
    $body = $p('FirstParagraph', $rep['title'], true)
          . $p('BodyText', t('Report Period: %s – %s', date('d.m.Y', strtotime($rep['period_start'])), date('d.m.Y', strtotime($rep['period_end']))));
    foreach ($rep['sections'] as $s) {
        $body .= $p('BodyText', $s['heading'], true);
        foreach ($s['items'] as $it) {
            $body .= '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1001"/></w:numPr><w:pStyle w:val="Compact"/></w:pPr>'
                   . '<w:r><w:t xml:space="preserve">' . $x((string)$it) . '</w:t></w:r></w:p>';
        }
    }
    $tpl = __DIR__ . '/report_template.docx';
    $out = tempnam(sys_get_temp_dir(), 'rap');
    if (!copy($tpl, $out)) throw new RuntimeException('Report template not found.');
    $zip = new ZipArchive();
    if ($zip->open($out) !== true) throw new RuntimeException('The report file could not be created.');
    $doc = $zip->getFromName('word/document.xml');
    $doc = preg_replace('#<w:body>.*(<w:sectPr)#s', '<w:body>' . str_replace(['\\', '$'], ['\\\\', '\\$'], $body) . '$1', $doc, 1);
    $zip->addFromString('word/document.xml', $doc);
    $zip->close();
    return $out;
}

/** Report draft from panel data: open incidents for the plan, the week's incident activity for the summary. */
function weekly_draft(string $kind, string $from, string $to): array {
    $rows = db()->query('SELECT i.title, i.location_desc, i.status, i.custom_date, i.created_at, i.resolved_at, r.name AS room
                         FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id ORDER BY i.id')->fetchAll();
    $where = fn(array $r): string => trim(($r['room'] ?? '') . ($r['location_desc'] ? ' – ' . $r['location_desc'] : ''), ' –');
    $name  = fn(array $r): string => $r['title'] . ($where($r) !== '' ? ' (' . $where($r) . ')' : '');
    $say   = fn(string $key, array $r): string => t(WEEKLY_PHRASES[$key][0], $name($r));
    $toEnd = $to . ' 23:59:59';
    if ($kind === 'plan') {
        $items = [];
        foreach ($rows as $r) if ($r['status'] !== 'resolved') $items[] = $say('plan', $r);
        return [['heading' => t('1. Work to Do This Week'), 'items' => $items]];
    }
    $done = $issues = $partial = $notdone = [];
    foreach ($rows as $r) {
        $reported = $r['custom_date'] ?: substr((string)$r['created_at'], 0, 10);
        if ($r['status'] === 'resolved') {
            if ($r['resolved_at'] >= $from && $r['resolved_at'] <= $toEnd) $done[] = $say('done', $r);
            continue;
        }
        if ($reported >= $from && $reported <= $to) $issues[] = $say('issues', $r);
        if ($r['status'] === 'in_progress') $partial[] = $say('partial', $r);
        elseif ($reported < $from) $notdone[] = $say('notdone', $r);
    }
    return [
        ['heading' => t('1. Positive Developments'),   'items' => $done],
        ['heading' => t('2. Problems Encountered'), 'items' => $issues],
        ['heading' => t('3. Unfinished Work'),   'items' => $partial],
        ['heading' => t('4. Work Not Done'),   'items' => $notdone],
    ];
}
