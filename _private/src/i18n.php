<?php
declare(strict_types=1);

// İki dil: İngilizce (varsayılan) ve Türkçe. Seçim 'lang' çerezinde (1 yıl) tutulur.
// Kod Türkçe yazılmaya devam eder; İngilizcede çıktı, lang_en.php sözlüğüyle (Türkçe => İngilizce) çevrilir.
// Kullanıcı verisi (e() ile basılan her şey) işaretlenir ve asla çevrilmez.

const I18N_A = "\u{E000}";   // e() çıktısının başı/sonu: kullanıcı verisi işareti (çıktıdan silinir)
const I18N_B = "\u{E001}";

function lang(): string {
    return ($_COOKIE['lang'] ?? '') === 'tr' ? 'tr' : 'en';
}

/** ?lang=tr|en: çerezi yazar, aynı adrese parametresiz döner (yalnız site içi göreli yol). */
function i18n_switch(bool $secure): void {
    $v = $_GET['lang'] ?? null;
    if (!in_array($v, ['tr', 'en'], true) || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return;
    setcookie('lang', $v, ['expires' => time() + 31536000, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    $q = $_GET;
    unset($q['lang']);
    // '//host' veya '\' ile başka siteye gitmesin: yol her zaman tek '/' ile başlar
    $path = '/' . ltrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/\\');
    header('Location: ' . $path . ($q ? '?' . http_build_query($q) : ''), true, 302);
    exit;
}

/** İngilizcede çıktı çevirmenini başlatır. */
function i18n_start(): void {
    if (lang() !== 'en' || !empty($GLOBALS['i18n_on'])) return;
    $GLOBALS['i18n_on'] = true;
    ob_start('i18n_ob');
}

/** e() çıktısını kullanıcı verisi olarak işaretler (yalnız çevirmen açıkken). */
function i18n_mark(string $s): string {
    return empty($GLOBALS['i18n_on']) ? $s : I18N_A . str_replace([I18N_A, I18N_B], '', $s) . I18N_B;
}

function i18n_dict(): array {
    static $d;
    return $d ??= require __DIR__ . '/lang_en.php';
}

/**
 * Kod içindeki metni çevirir. $args verilirse $tr sprintf kalıbıdır (%s), yoksa rakamlar kendiliğinden yer tutucudur.
 * Türkçede kalıp aynen (sprintf ile) döner.
 */
function t(string $tr, ...$args): string {
    if ($args) {
        $f = lang() === 'en' ? (i18n_dict()[$tr] ?? $tr) : $tr;
        return vsprintf($f, $args);
    }
    if (lang() !== 'en') return $tr;
    return i18n_lookup($tr, false) ?? $tr;
}

/**
 * Bir metin parçasını (HTML metin düğümü / öznitelik değeri ya da düz metin) sözlükte arar.
 * İşaretli kullanıcı verisi ve rakamlar %s olur, çeviriye aynen geri konur. Bulunamazsa null.
 */
function i18n_lookup(string $s, bool $html): ?string {
    if (!preg_match('/^(\s*)(.*?)(\s*)$/su', $s, $m) || $m[2] === '') return null;
    $key = '';
    $args = [];
    foreach (preg_split('/(' . I18N_A . '.*?' . I18N_B . ')/su', $m[2], -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        if ($i % 2) { $key .= '%s'; $args[] = $part; continue; }
        if ($html) $part = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (preg_split('/(\d+(?:\.\d+)?)/', $part, -1, PREG_SPLIT_DELIM_CAPTURE) as $j => $p) {
            if ($j % 2) { $key .= '%s'; $args[] = $p; } else { $key .= str_replace('%', '%%', $p); }
        }
    }
    $en = i18n_dict()[$key] ?? null;
    if ($en === null) {
        if (($log = getenv('I18N_MISSING_LOG')) && preg_match('/\p{L}{2}/u', $key)) @file_put_contents($log, $key . "\n", FILE_APPEND);
        return null;
    }
    if ($html) $en = htmlspecialchars($en, ENT_QUOTES, 'UTF-8');
    try { return $m[1] . vsprintf($en, $args) . $m[3]; } catch (\ValueError $x) { return null; }
}

/** Çıktı tamponu: HTML'de metin düğümlerini ve okunur öznitelikleri tam eşleşmeyle çevirir, işaretleri siler. */
function i18n_ob(string $buf): string {
    $type = '';
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0) $type = strtolower($h);
    if ($type !== '' && !preg_match('#text/(html|plain)#', $type)) {
        return str_contains($type, 'json') ? i18n_unmark($buf) : $buf;   // ikili dosyalara dokunma
    }
    $out = '';
    $skip = '';
    foreach (preg_split('/(<!--.*?-->|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/s', $buf, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $tok) {
        if ($i % 2 === 0) {
            $out .= ($skip === '' && $tok !== '') ? (i18n_lookup($tok, true) ?? $tok) : $tok;
            continue;
        }
        if ($skip !== '') {
            if (preg_match('#^</' . $skip . '\b#i', $tok)) $skip = '';
            $out .= $tok;
            continue;
        }
        if (preg_match('#^<(script|style|textarea)\b#i', $tok, $m)) $skip = strtolower($m[1]);
        $out .= $tok[1] === '!' ? $tok : i18n_tag($tok);
    }
    return i18n_unmark($out);
}

function i18n_unmark(string $s): string {
    return getenv('I18N_KEEP_MARKS') ? $s : str_replace([I18N_A, I18N_B], '', $s);
}

/** Etiketteki okunur öznitelikler ve on* içindeki confirm('...') metinleri. Form değerlerine dokunmaz. */
function i18n_tag(string $tag): string {
    $tag = preg_replace_callback('/(\s(?:title|placeholder|aria-label|alt|label|data-label|data-msg|data-status|data-kind|data-dates|data-instructor|data-issue)\s*=\s*")([^"]*)"/i',
        fn($m) => $m[1] . (i18n_lookup($m[2], true) ?? $m[2]) . '"', $tag);
    // adı olmayan gönder düğmesinin değeri sunucuya gitmez, yalnız görünür yazıdır
    if (preg_match('/^<input\b/i', $tag) && preg_match('/\stype\s*=\s*"(submit|button)"/i', $tag) && !preg_match('/\sname\s*=/i', $tag)) {
        $tag = preg_replace_callback('/(\svalue\s*=\s*")([^"]*)"/i', fn($m) => $m[1] . (i18n_lookup($m[2], true) ?? $m[2]) . '"', $tag);
    }
    return preg_replace_callback('/(\son\w+\s*=\s*")([^"]*)"/i', fn($m) => $m[1] . preg_replace_callback(
        '/(confirm\(\s*)(\'|&#0?39;|&apos;)(.*?)\2(\s*\))/',
        fn($c) => $c[1] . $c[2] . (($tr = i18n_lookup($c[3], true)) === null ? $c[3] : str_replace('&#039;', '\\&#039;', $tr)) . $c[2] . $c[4],
        $m[2]) . '"', $tag);
}

/** Alt bilgi ve giriş sayfasındaki dil seçici: "English · Türkçe", etkin olan vurgulu. */
function lang_switcher(): string {
    $q = $_GET;
    $a = [];
    foreach (['en' => 'English', 'tr' => 'Türkçe'] as $code => $name) {
        $q['lang'] = $code;
        $a[] = lang() === $code
            ? '<strong class="lang-active" aria-current="true">' . $name . '</strong>'
            : '<a href="?' . htmlspecialchars(http_build_query($q), ENT_QUOTES) . '" hreflang="' . $code . '" lang="' . $code . '">' . $name . '</a>';
    }
    return '<span class="lang-switch" aria-label="Language">' . implode(' · ', $a) . '</span>';
}

// app.js ve sayfa içi betiklerin kullandığı metinler (yalnız bunlar sayfaya gömülür)
const I18N_JS = [
    'Etkinlik Detayı', 'Belirtilmedi', 'Belirtilmemiş',
    'Bu gün için yapılmış geçici değişikliği iptal edip orijinal haftalık programa dönmek istiyor musunuz?',
    'Seçilen %s arıza Silinenler bölümüne taşınsın mı?', 'Seçilenleri sil',
    'Yeni Salon Ekle', 'Salonu Düzenle:', '(Zorunlu)', '(İsteğe bağlı)',
    'Yeni Haftalık Ders / Kurs Ekle', 'Yeni Özel Etkinlik / Salon Tahsisi Ekle', 'Programı Düzenle:',
    'Passkey işlemi tamamlanamadı.',
];

/** window.I18N ve T(): İngilizcede I18N_JS'in çevirileri, Türkçede boş. */
function i18n_js_tag(): string {
    $m = [];
    if (lang() === 'en') foreach (I18N_JS as $k) $m[$k] = i18n_dict()[$k] ?? $k;
    return '<script>window.I18N=' . json_encode((object)$m, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';window.T=function(s){return window.I18N[s]||s;};</script>';
}
