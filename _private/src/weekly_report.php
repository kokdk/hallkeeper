<?php
declare(strict_types=1);

/**
 * Haftalık Raporlar: Word (.docx) dosyasını okuyup bölümlere ayırır.
 * Ek kütüphane gerekmez; ZipArchive + word/document.xml okunur.
 */

const WEEKLY_REPORT_MAX_UPLOAD = 5 * 1024 * 1024;   // yüklenen dosya
const WEEKLY_REPORT_MAX_XML    = 20 * 1024 * 1024;  // açılmış document.xml (zip bombasına karşı)

// Özet başlıklarındaki anahtar kelimeye göre gösterilecek grup
const WEEKLY_BUCKETS = [
    'done'    => ['label' => 'Yapılanlar',     'icon' => '✅', 'words' => ['olumlu', 'yapılan', 'tamamlan', 'gerçekleş', 'başarı']],
    'partial' => ['label' => 'Yarım Kalanlar', 'icon' => '⏳', 'words' => ['yarım', 'devam eden', 'süren', 'kısmen']],
    'notdone' => ['label' => 'Yapılmayanlar',  'icon' => '⛔', 'words' => ['yapılma', 'yapılama', 'ertelen', 'iptal', 'gerçekleşme']],
    'issues'  => ['label' => 'Aksaklıklar',    'icon' => '⚠️', 'words' => ['aksaklık', 'sorun', 'problem', 'arıza', 'olumsuz']],
];

function weekly_bucket_for(string $heading): ?string {
    $h = mb_strtolower($heading);
    // "gerçekleşmeyen" olumlu "gerçekleş" kelimesini de içerdiği için önce olumsuz gruplar denenir
    foreach (['issues', 'notdone', 'partial', 'done'] as $key) {
        foreach (WEEKLY_BUCKETS[$key]['words'] as $w) {
            if (str_contains($h, $w)) return $key;
        }
    }
    return null;
}

/** "07.12.2026" / "7/12/2026" -> "2026-12-07" */
function weekly_parse_tr_date(string $s): ?string {
    if (!preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return null;
    return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
}

/**
 * .docx dosyasının paragraflarını döndürür: [['text'=>..., 'heading'=>bool, 'list'=>bool], ...]
 * Hata durumunda RuntimeException (mesaj kullanıcıya gösterilebilir).
 */
function weekly_docx_paragraphs(string $path): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('Sunucuda ZipArchive (PHP zip) eklentisi yok.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Dosya geçerli bir Word (.docx) dosyası değil.');
    $stat = $zip->statName('word/document.xml');
    if ($stat === false) { $zip->close(); throw new RuntimeException('Word belgesinin içeriği bulunamadı.'); }
    if ($stat['size'] > WEEKLY_REPORT_MAX_XML) { $zip->close(); throw new RuntimeException('Belge içeriği çok büyük.'); }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false || $xml === '') throw new RuntimeException('Word belgesi okunamadı.');
    if (stripos($xml, '<!DOCTYPE') !== false) throw new RuntimeException('Word belgesi desteklenmeyen bir biçimde.'); // XML varlık saldırılarına karşı

    $doc = new DOMDocument();
    // LIBXML_NONET: dış kaynak çekilmez; varlıklar (entity) açılmaz
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) throw new RuntimeException('Word belgesi bozuk görünüyor.');
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    $out = [];
    // Tablolardaki paragraflar da dahil, belge sırasıyla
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

        // Paragraftaki tüm yazılar kalın mı? (elle kalın yapılmış başlıklar)
        $runs = $xp->query('.//w:r[w:t]', $p);
        $bold = $runs->length > 0;
        foreach ($runs as $r) {
            $b = $xp->query('./w:rPr/w:b', $r)->item(0);
            if (!$b || in_array($b->getAttribute('w:val'), ['0', 'false'], true)) { $bold = false; break; }
        }

        $isHeading = (bool)preg_match('/^(heading|başlık|title|konu ?başlığı)/u', $style) || ($bold && !$isList && mb_strlen($text) <= 120);
        $out[] = ['text' => $text, 'heading' => $isHeading, 'list' => $isList];
    }
    return $out;
}

/**
 * Paragrafları rapora çevirir:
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

        if ($start === null && preg_match('/(?:rapor\s*dönemi|report\s*period)\s*:?\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\s*[–—\-]+\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})/iu', $t, $m)) {
            $start = weekly_parse_tr_date($m[1]);
            $end   = weekly_parse_tr_date($m[2]);
            continue;
        }
        if (preg_match('/haftalık\s+plan|bu\s+hafta\s+yapılacak|weekly\s+plan/iu', $t)) $isPlan = true;

        // "1. Olumlu Gelişmeler" gibi numaralı satır veya Word başlığı = yeni bölüm
        $numbered = preg_match('/^\d{1,2}[.)]\s+(\S.{0,118})$/u', $t, $nm) && !$p['list'];
        if ($numbered || $p['heading']) {
            $heading = $t;
            if ($cur === null && $title === '' && !$numbered && empty($sections)) {
                // Belgenin ilk başlığı rapor adıdır ("Haftalık Plan", "Haftalık Özet" ...)
                $title = $t;
                continue;
            }
            if ($cur !== null) $sections[] = $cur;
            $cur = ['heading' => $heading, 'bucket' => weekly_bucket_for($heading), 'items' => []];
            continue;
        }

        if ($cur === null) {
            if ($title === '') $title = $t;   // başlık stili kullanılmamışsa ilk satır
            continue;                          // bölümden önceki açıklama satırları atlanır
        }
        // Madde işaretlerini temizle
        $cur['items'][] = preg_replace('/^[•\-\*▪●◦·–]\s*/u', '', $t);
    }
    if ($cur !== null) $sections[] = $cur;

    if ($start === null || $end === null) {
        throw new RuntimeException('Belgede "Rapor Dönemi: GG.AA.YYYY – GG.AA.YYYY" satırı bulunamadı.');
    }
    if ($end < $start) throw new RuntimeException('Rapor dönemindeki bitiş tarihi başlangıçtan önce.');
    if ((strtotime($end) - strtotime($start)) > 13 * 86400) throw new RuntimeException('Rapor dönemi iki haftadan uzun olamaz.');
    if (!$sections) throw new RuntimeException('Belgede "1. ..." biçiminde bölüm başlığı bulunamadı.');

    $kind = in_array($forceKind, ['plan', 'summary'], true) ? $forceKind : ($isPlan ? 'plan' : 'summary');
    return [
        'kind'         => $kind,
        'title'        => mb_substr($title !== '' ? $title : ($kind === 'plan' ? 'Haftalık Plan' : 'Haftalık Özet'), 0, 200),
        'period_start' => $start,
        'period_end'   => $end,
        'sections'     => $sections,
    ];
}

/** Raporun ait olduğu haftanın pazartesisi */
function weekly_week_start(string $date): string {
    return date('Y-m-d', strtotime($date . ' -' . ((int)date('N', strtotime($date)) - 1) . ' days'));
}

/** Paragraf listesini işyerinin rapor biçiminde .docx olarak üretir (şablon: rapor_sablon.docx). Dosya yolunu döndürür. */
function weekly_build_docx(array $rep): string {
    $x = fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $p = fn(string $style, string $text, bool $bold = false): string =>
        '<w:p><w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr><w:r>' . ($bold ? '<w:rPr><w:bCs/><w:b/></w:rPr>' : '')
        . '<w:t xml:space="preserve">' . $x($text) . '</w:t></w:r></w:p>';
    $body = $p('FirstParagraph', $rep['title'], true)
          . $p('BodyText', t('Rapor Dönemi: %s – %s', date('d.m.Y', strtotime($rep['period_start'])), date('d.m.Y', strtotime($rep['period_end']))));
    foreach ($rep['sections'] as $s) {
        $body .= $p('BodyText', $s['heading'], true);
        foreach ($s['items'] as $it) {
            $body .= '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1001"/></w:numPr><w:pStyle w:val="Compact"/></w:pPr>'
                   . '<w:r><w:t xml:space="preserve">' . $x((string)$it) . '</w:t></w:r></w:p>';
        }
    }
    $tpl = __DIR__ . '/rapor_sablon.docx';
    $out = tempnam(sys_get_temp_dir(), 'rap');
    if (!copy($tpl, $out)) throw new RuntimeException('Rapor şablonu bulunamadı.');
    $zip = new ZipArchive();
    if ($zip->open($out) !== true) throw new RuntimeException('Rapor dosyası oluşturulamadı.');
    $doc = $zip->getFromName('word/document.xml');
    $doc = preg_replace('#<w:body>.*(<w:sectPr)#s', '<w:body>' . str_replace(['\\', '$'], ['\\\\', '\\$'], $body) . '$1', $doc, 1);
    $zip->addFromString('word/document.xml', $doc);
    $zip->close();
    return $out;
}

/** Panel verisinden rapor taslağı: plan için açık arızalar, özet için haftanın arıza hareketleri. */
function weekly_draft(string $kind, string $from, string $to): array {
    $rows = db()->query('SELECT i.title, i.location_desc, i.status, i.custom_date, i.created_at, i.resolved_at, r.name AS room
                         FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id ORDER BY i.id')->fetchAll();
    $where = fn(array $r): string => trim(($r['room'] ?? '') . ($r['location_desc'] ? ' – ' . $r['location_desc'] : ''), ' –');
    $name  = fn(array $r): string => $r['title'] . ($where($r) !== '' ? ' (' . $where($r) . ')' : '');
    $toEnd = $to . ' 23:59:59';
    if ($kind === 'plan') {
        $items = [];
        foreach ($rows as $r) if ($r['status'] !== 'resolved') $items[] = $name($r) . ' sorunu giderilecektir.';
        return [['heading' => '1. Bu Hafta Yapılacak İşler', 'items' => $items]];
    }
    $done = $issues = $partial = $notdone = [];
    foreach ($rows as $r) {
        $reported = $r['custom_date'] ?: substr((string)$r['created_at'], 0, 10);
        if ($r['status'] === 'resolved') {
            if ($r['resolved_at'] >= $from && $r['resolved_at'] <= $toEnd) $done[] = $name($r) . ' sorunu giderilmiştir.';
            continue;
        }
        if ($reported >= $from && $reported <= $to) $issues[] = $name($r) . ' sorunu bildirilmiştir.';
        if ($r['status'] === 'in_progress') $partial[] = $name($r) . ' için çalışma devam etmektedir.';
        elseif ($reported < $from) $notdone[] = $name($r) . ' sorunu henüz giderilememiştir.';
    }
    return [
        ['heading' => '1. Olumlu Gelişmeler',   'items' => $done],
        ['heading' => '2. Yaşanan Aksaklıklar', 'items' => $issues],
        ['heading' => '3. Yarım Kalan İşler',   'items' => $partial],
        ['heading' => '4. Yapılamayan İşler',   'items' => $notdone],
    ];
}
