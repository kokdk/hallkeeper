<?php
declare(strict_types=1);

// Two languages: English (default) and Turkish. The choice is kept in the 'lang' cookie (1 year).
// The code is written in English; for the Turkish option the output is translated with the lang_tr.php dictionary (English => Turkish).
// User data (everything printed with e()) is marked and never translated.

const I18N_A = "\u{E000}";   // start/end of e() output: marks user data (removed from the output)
const I18N_B = "\u{E001}";

function lang(): string {
    return ($_COOKIE['lang'] ?? '') === 'tr' ? 'tr' : 'en';
}

/** ?lang=tr|en: writes the cookie and returns to the same address without the parameter (relative path on this site only). */
function i18n_switch(bool $secure): void {
    $v = $_GET['lang'] ?? null;
    if (!in_array($v, ['tr', 'en'], true) || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return;
    setcookie('lang', $v, ['expires' => time() + 31536000, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    $q = $_GET;
    unset($q['lang']);
    // Never leave for another site through '//host' or '\': the path always starts with a single '/'
    $path = '/' . ltrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/\\');
    header('Location: ' . $path . ($q ? '?' . http_build_query($q) : ''), true, 302);
    exit;
}

/** Starts the output translator for Turkish. */
function i18n_start(): void {
    if (lang() !== 'tr' || !empty($GLOBALS['i18n_on'])) return;
    $GLOBALS['i18n_on'] = true;
    ob_start('i18n_ob');
}

/** Marks e() output as user data (only while the translator is on). */
function i18n_mark(string $s): string {
    return empty($GLOBALS['i18n_on']) ? $s : I18N_A . str_replace([I18N_A, I18N_B], '', $s) . I18N_B;
}

function i18n_dict(): array {
    static $d;
    return $d ??= require __DIR__ . '/lang_tr.php';
}

/**
 * Translates a text in the code. With $args, $en is a sprintf pattern (%s); otherwise digits become placeholders by themselves.
 * In English the pattern is returned as it is (through sprintf). Texts that versions before v28 saved in Turkish are shown in English.
 */
function t(string $en, ...$args): string {
    $tr = lang() === 'tr';
    if ($args) return vsprintf($tr ? (i18n_dict()[$en] ?? $en) : $en, $args);
    if ($tr) return i18n_lookup($en, false) ?? $en;
    static $old;
    if (!preg_match('/[^\x00-\x7F]/', $en)) return $en;   // plain English text: nothing to look up
    return i18n_lookup($en, false, $old ??= array_flip(i18n_dict())) ?? $en;
}

/** The Turkish form of an English word, whatever the chosen language (to read files filled in in Turkish). */
function i18n_tr(string $en): string {
    return i18n_dict()[$en] ?? $en;
}

/**
 * Looks up a piece of text (HTML text node / attribute value or plain text) in the dictionary.
 * Marked user data and digits become %s and are put back unchanged. Returns null if not found.
 */
function i18n_lookup(string $s, bool $html, ?array $dict = null): ?string {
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
    $out = ($dict ?? i18n_dict())[$key] ?? null;
    if ($out === null) {
        if (($log = getenv('I18N_MISSING_LOG')) && preg_match('/\p{L}{2}/u', $key)) @file_put_contents($log, $key . "\n", FILE_APPEND);
        return null;
    }
    if ($html) $out = htmlspecialchars($out, ENT_QUOTES, 'UTF-8');
    try { return $m[1] . vsprintf($out, $args) . $m[3]; } catch (\ValueError $x) { return null; }
}

/** Output buffer: translates HTML text nodes and readable attributes by exact match and removes the marks. */
function i18n_ob(string $buf): string {
    $type = '';
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0) $type = strtolower($h);
    if ($type !== '' && !preg_match('#text/(html|plain)#', $type)) {
        return str_contains($type, 'json') ? i18n_unmark($buf) : $buf;   // leave binary files alone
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

/** Readable attributes of a tag and the confirm('...') texts in on* handlers. Form values are left alone. */
function i18n_tag(string $tag): string {
    $tag = preg_replace_callback('/(\s(?:title|placeholder|aria-label|alt|label|data-label|data-msg|data-status|data-kind|data-dates|data-instructor|data-issue)\s*=\s*")([^"]*)"/i',
        fn($m) => $m[1] . (i18n_lookup($m[2], true) ?? $m[2]) . '"', $tag);
    // the value of a submit button without a name is never sent to the server, it is only the visible text
    if (preg_match('/^<input\b/i', $tag) && preg_match('/\stype\s*=\s*"(submit|button)"/i', $tag) && !preg_match('/\sname\s*=/i', $tag)) {
        $tag = preg_replace_callback('/(\svalue\s*=\s*")([^"]*)"/i', fn($m) => $m[1] . (i18n_lookup($m[2], true) ?? $m[2]) . '"', $tag);
    }
    return preg_replace_callback('/(\son\w+\s*=\s*")([^"]*)"/i', fn($m) => $m[1] . preg_replace_callback(
        '/(confirm\(\s*)(\'|&#0?39;|&apos;)(.*?)\2(\s*\))/',
        fn($c) => $c[1] . $c[2] . (($tr = i18n_lookup($c[3], true)) === null ? $c[3] : str_replace('&#039;', '\\&#039;', $tr)) . $c[2] . $c[4],
        $m[2]) . '"', $tag);
}

/** Language switch in the footer and on the sign-in page: "English · Türkçe", the active one highlighted. */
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

// texts used by app.js and inline scripts (only these are embedded in the page)
const I18N_JS = [
    'Event Details', 'Not specified',
    'Cancel the temporary change for this day and return to the original weekly schedule?',
    'Move the %s selected faults to Deleted?', 'Delete selected',
    'Add New Hall',
    'Edit Hall:',
    '(Required)',
    '(Optional)',
    'Add New Weekly Class / Course',
    'Add New Special Event / Hall Booking',
    'Edit Program:',
    'The passkey step could not be completed.',
    'Notifications are blocked for this site in the phone settings.',
    'Notifications are on for this device.',
    'Notifications are off for this device.',
    'Notifications could not be turned on. Try again later.',
    'Something went wrong. Try again later.',
    'Test notification sent.',
    'The test notification could not be sent.',
];

/** window.I18N and T(): the I18N_JS translations in Turkish, empty in English. */
function i18n_js_tag(): string {
    $m = [];
    if (lang() === 'tr') foreach (I18N_JS as $k) $m[$k] = i18n_dict()[$k] ?? $k;
    return '<script>window.I18N=' . json_encode((object)$m, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';window.T=function(s){return window.I18N[s]||s;};</script>';
}
