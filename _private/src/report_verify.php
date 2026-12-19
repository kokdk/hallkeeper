<?php
declare(strict_types=1);

/**
 * Checks whether an Excel report still matches the original kept on the server.
 * First the whole file (SHA-256). If that differs (Excel rewrites the file on every save), the cells are compared.
 */

const REPORT_VERIFY_MAX_BYTES   = 10 * 1024 * 1024;
const REPORT_VERIFY_MAX_SECONDS = 8; // each stored password costs about 0.05 s to try

/**
 * $reports: rows of the reports table the user may see, newest first.
 * Returns state (identical, same, changed, unverified), report (the matching row), cells (differing cell addresses),
 * sheets (number of extra sheets) and hidden (the file has hidden rows or columns).
 */
function verify_report_file(string $data, array $reports, string $dir): array
{
    $result = ['state' => 'unverified', 'report' => null, 'cells' => [], 'sheets' => 0, 'hidden' => false];
    $hash = hash('sha256', $data);
    $excel = []; // ready reports that are Excel files; reports approved before v32 are zips and only match as a whole
    foreach ($reports as $r) {
        $path = $dir . basename((string)$r['file_name']);
        if ($r['status'] !== 'ready' || empty($r['file_name']) || !is_file($path)) continue;
        if (filesize($path) === strlen($data) && hash_equals((string)hash_file('sha256', $path), $hash)) {
            return ['state' => 'identical', 'report' => $r] + $result;
        }
        if (str_ends_with($path, '.xlsx')) $excel[(int)$r['id']] = $r + ['path' => $path, 'password' => decrypt_secret($r['file_password'] ?? null)];
    }

    $deadline = microtime(true) + REPORT_VERIFY_MAX_SECONDS;
    try {
        if (str_starts_with($data, "PK")) { // saved without a password
            $sent = xlsx_cells($data);
        } else {
            $lock = xlsx_lock($data);
            $xlsx = $used = null;
            foreach (array_unique(array_column($excel, 'password')) as $password) {
                if (microtime(true) > $deadline) break;
                if (($xlsx = xlsx_unlock($lock, $password)) !== null) { $used = $password; break; }
            }
            if ($xlsx === null) return $result;
            $sent = xlsx_cells($xlsx);
            $excel = array_filter($excel, fn($r) => $r['password'] === $used);
        }

        // The sheet name ends with the report number. Without a number only an exact content match counts.
        $numbered = $sent['no'] !== null;
        if ($numbered) $excel = array_intersect_key($excel, [$sent['no'] => 1]);
        foreach ($excel as $r) {
            if (microtime(true) > $deadline) break;
            $xlsx = xlsx_unlock(xlsx_lock((string)file_get_contents($r['path'])), $r['password']);
            if ($xlsx === null) continue;
            $original = xlsx_cells($xlsx)['cells'];
            $diff = [];
            foreach ($original + $sent['cells'] as $ref => $_) {
                if (($original[$ref] ?? '') !== ($sent['cells'][$ref] ?? '')) $diff[] = $ref;
            }
            $same = !$diff && $sent['sheets'] === 1;
            if (!$same && !$numbered) continue;
            usort($diff, fn($a, $b) => [(int)preg_replace('/\D/', '', $a), strlen($a), $a] <=> [(int)preg_replace('/\D/', '', $b), strlen($b), $b]);
            return ['state' => $same ? 'same' : 'changed', 'report' => $r, 'cells' => $diff, 'sheets' => $sent['sheets'] - 1, 'hidden' => $sent['hidden']];
        }
    } catch (Throwable $e) {
        // Damaged or unknown file: not verified
    }
    return $result;
}

/** Cells of the report sheet: address => text. Looks (colours, widths, zoom) are ignored; a formula never equals plain text. */
function xlsx_cells(string $xlsx): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'verify_');
    $zip = new ZipArchive();
    $open = false;
    try {
        file_put_contents($tmp, $xlsx);
        $open = str_starts_with($xlsx, "PK") && $zip->open($tmp) === true;
        if (!$open) throw new RuntimeException('not an Excel file');
        $xml = function (string $name, bool $required = true) use ($zip): ?SimpleXMLElement {
            $stat = $zip->statName($name);
            if ($stat === false) {
                if ($required) throw new RuntimeException("missing $name");
                return null;
            }
            if ($stat['size'] > 5 * 1024 * 1024) throw new RuntimeException('too large'); // against decompression bombs
            $s = (string)$zip->getFromName($name);
            if (stripos($s, '<!DOCTYPE') !== false) throw new RuntimeException('not allowed'); // against XML entity attacks
            return new SimpleXMLElement($s, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        };

        $sheets = [];
        foreach ($xml('xl/workbook.xml')->sheets->sheet as $s) {
            $sheets[(string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id']] = (string)$s['name'];
        }
        $id = array_key_first($sheets);
        $no = null;
        foreach ($sheets as $rid => $name) {
            if (preg_match('/#(\d{1,9})$/', trim($name), $m)) { $id = $rid; $no = (int)$m[1]; break; }
        }
        $path = null;
        foreach ($xml('xl/_rels/workbook.xml.rels')->Relationship as $rel) {
            if ((string)$rel['Id'] === (string)$id) $path = (string)$rel['Target'];
        }
        if ($path === null) throw new RuntimeException('no sheet');
        $path = str_starts_with($path, '/') ? substr($path, 1) : 'xl/' . $path;

        $text = fn(SimpleXMLElement $n): string => isset($n->r) ? implode('', array_map(fn($r) => (string)$r->t, iterator_to_array($n->r, false))) : (string)$n->t;
        $strings = [];
        foreach ($xml('xl/sharedStrings.xml', false)->si ?? [] as $si) $strings[] = $text($si);

        $sheet = $xml($path);
        $hidden = false;
        foreach ($sheet->cols->col ?? [] as $col) $hidden = $hidden || in_array((string)$col['hidden'], ['1', 'true'], true);
        $cells = [];
        foreach ($sheet->sheetData->row as $row) {
            $hidden = $hidden || in_array((string)$row['hidden'], ['1', 'true'], true);
            foreach ($row->c as $c) {
                $v = match ((string)$c['t']) {
                    's' => $strings[(int)$c->v] ?? '',
                    'inlineStr' => $text($c->is),
                    default => (string)$c->v,
                };
                // Excel may write spaces and line breaks differently when it saves
                $v = trim((string)preg_replace('/\s+/u', ' ', str_replace('_x000D_', '', $v)));
                if (isset($c->f)) $v = '=' . $c->f . ' ' . $v;
                if ($v !== '') $cells[(string)$c['r']] = $v;
            }
        }
        return ['no' => $no, 'sheets' => count($sheets), 'hidden' => $hidden, 'cells' => $cells];
    } finally {
        if ($open) $zip->close(); // closing a zip that never opened throws, and the temp file would stay
        @unlink($tmp);
    }
}

/** Reads the encryption settings of a password-protected Excel file. Accepts what Excel 2013+ (AES, SHA-512) and LibreOffice (AES, SHA-1, the Excel 2007 form) write. */
function xlsx_lock(string $file): array
{
    $streams = ole_streams($file, ['EncryptionInfo', 'EncryptedPackage']);
    $info = $streams['EncryptionInfo'];
    if (in_array(substr($info, 0, 4), ["\x03\0\x02\0", "\x04\0\x02\0"], true) && strlen($info) > 100) {
        $h = unpack('Vlen/Vflags/Vextra/Valg/Vhash/Vbits', $info, 8);
        $v = substr($info, 12 + $h['len']);
        if (!in_array($h['bits'], [128, 256], true) || strlen($v) < 72) throw new RuntimeException('encryption not supported');
        return ['old' => true, 'bits' => $h['bits'], 'salt' => substr($v, 4, 16), 'verifier' => substr($v, 20, 16), 'verifierHash' => substr($v, 40, 32), 'package' => $streams['EncryptedPackage']];
    }
    if (substr($info, 0, 4) !== "\x04\0\x04\0" || stripos($info, '<!DOCTYPE') !== false) throw new RuntimeException('encryption not supported');
    $x = new SimpleXMLElement(substr($info, 8), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $x->registerXPathNamespace('p', 'http://schemas.microsoft.com/office/2006/keyEncryptor/password');
    $key = $x->xpath('//p:encryptedKey')[0] ?? null;
    $data = $x->keyData;
    foreach ([$key, $data] as $n) {
        if ($n === null || (string)$n['cipherAlgorithm'] !== 'AES' || (string)$n['cipherChaining'] !== 'ChainingModeCBC' || (string)$n['hashAlgorithm'] !== 'SHA512'
            || !in_array((int)$n['keyBits'], [128, 256], true)) throw new RuntimeException('encryption not supported');
    }
    $spin = (int)$key['spinCount'];
    if ($spin < 0 || $spin > 100000) throw new RuntimeException('encryption not supported'); // the file must not set how long the server works
    $b = fn($v): string => (string)base64_decode((string)$v, true);
    return [
        'old' => false, 'spin' => $spin, 'bits' => (int)$key['keyBits'], 'salt' => $b($key['saltValue']),
        'verifier' => $b($key['encryptedVerifierHashInput']), 'verifierHash' => $b($key['encryptedVerifierHashValue']), 'key' => $b($key['encryptedKeyValue']),
        'dataBits' => (int)$data['keyBits'], 'dataSalt' => $b($data['saltValue']), 'package' => $streams['EncryptedPackage'],
    ];
}

/** Opens the file with the password; null if the password is wrong. */
function xlsx_unlock(array $lock, string $password): ?string
{
    $utf16 = mb_convert_encoding($password, 'UTF-16LE', 'UTF-8');
    $size = unpack('P', str_pad(substr($lock['package'], 0, 8), 8, "\0"))[1];
    if ($lock['old']) {
        $h = sha1($lock['salt'] . $utf16, true);
        for ($i = 0; $i < 50000; $i++) $h = sha1(pack('V', $i) . $h, true);
        $h = str_pad(sha1($h . pack('V', 0), true), 64, "\0");
        $key = substr(sha1($h ^ str_repeat("\x36", 64), true) . sha1($h ^ str_repeat("\x5c", 64), true), 0, intdiv($lock['bits'], 8));
        $ecb = fn(string $d): string => (string)openssl_decrypt($d, "aes-{$lock['bits']}-ecb", $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if (!hash_equals(sha1($ecb($lock['verifier']), true), substr($ecb($lock['verifierHash']), 0, 20))) return null;
        return substr($ecb(substr($lock['package'], 8)), 0, $size);
    }
    $aes = fn(string $d, string $k, int $bits, string $iv): string
        => (string)openssl_decrypt($d, "aes-$bits-cbc", $k, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_pad(substr($iv, 0, 16), 16, "\x36"));
    $h = hash('sha512', $lock['salt'] . $utf16, true);
    for ($i = 0; $i < $lock['spin']; $i++) $h = hash('sha512', pack('V', $i) . $h, true);
    $open = fn(string $d, string $block): string
        => $aes($d, substr(hash('sha512', $h . $block, true), 0, intdiv($lock['bits'], 8)), $lock['bits'], $lock['salt']);

    $verifier = substr($open($lock['verifier'], "\xfe\xa7\xd2\x76\x3b\x4b\x9e\x79"), 0, strlen($lock['salt']));
    $expected = substr($open($lock['verifierHash'], "\xd7\xaa\x0f\x6d\x30\x61\x34\x4e"), 0, 64);
    if ($verifier === '' || !hash_equals(hash('sha512', $verifier, true), $expected)) return null;

    $key = substr($open($lock['key'], "\x14\x6e\x0b\xe7\xab\xac\xd0\xd6"), 0, intdiv($lock['dataBits'], 8));
    $out = '';
    foreach (str_split(substr($lock['package'], 8), 4096) as $i => $block) {
        $out .= $aes($block, $key, $lock['dataBits'], hash('sha512', $lock['dataSalt'] . pack('V', $i), true));
    }
    return substr($out, 0, $size);
}

/** Reads the named streams of an OLE container (MS-CFB), the outer file of password-protected Office documents. */
function ole_streams(string $f, array $names): array
{
    if (!str_starts_with($f, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") || strlen($f) < 1536) throw new RuntimeException('not an Office file');
    $h = unpack('vshift/vmini', $f, 30) + unpack('Vfat/Vdir/Vx/Vcutoff/VminiFat/VminiFatCount/Vdifat/VdifatCount', $f, 44);
    if (!in_array($h['shift'], [9, 12], true) || $h['mini'] !== 6) throw new RuntimeException('not an Office file');
    $size = 1 << $h['shift'];
    $sector = fn(int $n): string => str_pad(substr($f, ($n + 1) * $size, $size), $size, "\0");
    $ints = fn(string $s): array => array_values(unpack('V*', $s));
    $max = intdiv(strlen($f), $size); // no chain can be longer than the file

    $fatSectors = $ints(substr($f, 76, 436));
    for ($n = $h['difat'], $i = 0; $i < $h['difatCount'] && $n < $max; $i++) {
        $list = $ints($sector($n));
        $n = array_pop($list);
        array_push($fatSectors, ...$list);
        if ($i > $max) break;
    }
    $fat = [];
    foreach ($fatSectors as $n) if ($n < $max && count($fat) <= $max) array_push($fat, ...$ints($sector($n)));

    $chain = function (int $n, array $table, callable $read, int $limit): string {
        $out = [];
        while ($n < 0xFFFFFFFA) {
            if (!isset($table[$n]) || count($out) > $limit) throw new RuntimeException('damaged file');
            $out[] = $read($n);
            $n = $table[$n];
        }
        return implode('', $out);
    };
    $dir = str_split($chain($h['dir'], $fat, $sector, $max), 128);
    $entry = fn(string $d): array => unpack('Vstart/Vsize', $d, 116);
    $root = $entry($dir[0]);
    $mini = $chain($root['start'], $fat, $sector, $max);
    $miniFat = $h['miniFatCount'] ? $ints($chain($h['miniFat'], $fat, $sector, $max)) : [];

    $found = [];
    foreach ($dir as $d) {
        $len = unpack('v', $d, 64)[1];
        $name = $len >= 2 && $len <= 64 ? mb_convert_encoding(substr($d, 0, $len - 2), 'UTF-8', 'UTF-16LE') : '';
        if (!in_array($name, $names, true) || ord($d[66]) !== 2) continue;
        $en = $entry($d);
        $data = $en['size'] < $h['cutoff']
            ? $chain($en['start'], $miniFat, fn(int $n): string => substr($mini, $n * 64, 64), intdiv(strlen($mini), 64))
            : $chain($en['start'], $fat, $sector, $max);
        $found[$name] = substr($data, 0, $en['size']);
    }
    if (count($found) !== count($names)) throw new RuntimeException('not a password-protected Excel file');
    return $found;
}
