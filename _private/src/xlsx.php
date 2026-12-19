<?php
declare(strict_types=1);

/**
 * Lightweight, standards-compliant XLSX (Excel) writer with no dependencies.
 * Works on PHP 8.1 and later.
 */
class SimpleXlsx
{
    private array $sheets = [];

    /**
     * Adds a new sheet
     */
    public function addSheet(string $name, array $headers, array $rows): void
    {
        $this->sheets[] = [
            'name'    => $name,
            'headers' => $headers,
            'rows'    => $rows,
        ];
    }

    /**
     * Returns the XLSX binary data
     */
    public function generate(): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        $zip = new ZipArchive();
        if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("The XLSX zip archive could not be created.");
        }

        // Collect the shared strings
        $sharedStrings = [];
        $stringIndexMap = [];
        $getStringIndex = function(string $str) use (&$sharedStrings, &$stringIndexMap): int {
            if (isset($stringIndexMap[$str])) {
                return $stringIndexMap[$str];
            }
            $idx = count($sharedStrings);
            $sharedStrings[] = $str;
            $stringIndexMap[$str] = $idx;
            return $idx;
        };

        // 1. [Content_Types].xml
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $contentTypes .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $contentTypes .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $contentTypes .= '<Default Extension="xml" ContentType="application/xml"/>';
        $contentTypes .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $contentTypes .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $contentTypes .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
        for ($i = 1; $i <= count($this->sheets); $i++) {
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $contentTypes .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $contentTypes);

        // 2. _rels/.rels
        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $rootRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $rootRels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
        $rootRels .= '</Relationships>';
        $zip->addFromString('_rels/.rels', $rootRels);

        // 3. xl/_rels/workbook.xml.rels
        $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $wbRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $wbRels .= '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $wbRels .= '<Relationship Id="rIdStrings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
        for ($i = 1; $i <= count($this->sheets); $i++) {
            $wbRels .= '<Relationship Id="rIdSheet' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $wbRels .= '</Relationships>';
        $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);

        // 4. xl/workbook.xml
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $wb .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $wb .= '<sheets>';
        for ($i = 0; $i < count($this->sheets); $i++) {
            $sheetName = htmlspecialchars($this->sheets[$i]['name'], ENT_XML1, 'UTF-8');
            $wb .= '<sheet name="' . $sheetName . '" sheetId="' . ($i + 1) . '" r:id="rIdSheet' . ($i + 1) . '"/>';
        }
        $wb .= '</sheets>';
        $wb .= '</workbook>';
        $zip->addFromString('xl/workbook.xml', $wb);

        // 5. xl/styles.xml (Material blue header design)
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $styles .= '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $styles .= '<fonts count="2">';
        $styles .= '<font><sz val="11"/><name val="Calibri"/></font>'; // Normal
        $styles .= '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'; // Header: bold white
        $styles .= '</fonts>';
        $styles .= '<fills count="3">';
        $styles .= '<fill><patternFill patternType="none"/></fill>';
        $styles .= '<fill><patternFill patternType="gray125"/></fill>';
        $styles .= '<fill><patternFill patternType="solid"><fgColor rgb="FF1A73E8"/></patternFill></fill>'; // Google Blue #1A73E8
        $styles .= '</fills>';
        $styles .= '<borders count="2">';
        $styles .= '<border><left/><right/><top/><bottom/></border>';
        $styles .= '<border><left style="thin"><color rgb="FFDDDDDD"/></left><right style="thin"><color rgb="FFDDDDDD"/></right><top style="thin"><color rgb="FFDDDDDD"/></top><bottom style="thin"><color rgb="FFDDDDDD"/></bottom></border>';
        $styles .= '</borders>';
        $styles .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
        $styles .= '<cellXfs count="3">';
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0"/>'; // 0: Normal cell
        $styles .= '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'; // 1: Header cell
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0"/>'; // 2: Alternative
        $styles .= '</cellXfs>';
        $styles .= '</styleSheet>';
        $zip->addFromString('xl/styles.xml', $styles);

        // 6. Sheets
        for ($i = 0; $i < count($this->sheets); $i++) {
            $sheetData = $this->sheets[$i];
            $ws = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
            $ws .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
            $ws .= '<sheetData>';

            $rowIdx = 1;
            // Header row
            if (!empty($sheetData['headers'])) {
                $ws .= '<row r="' . $rowIdx . '" spans="1:' . count($sheetData['headers']) . '">';
                $colIdx = 0;
                foreach ($sheetData['headers'] as $header) {
                    $colLetter = self::columnIndexToLetter($colIdx);
                    $sIdx = $getStringIndex((string)$header);
                    $ws .= '<c r="' . $colLetter . $rowIdx . '" t="s" s="1"><v>' . $sIdx . '</v></c>';
                    $colIdx++;
                }
                $ws .= '</row>';
                $rowIdx++;
            }

            // Data rows
            foreach ($sheetData['rows'] as $row) {
                $ws .= '<row r="' . $rowIdx . '">';
                $colIdx = 0;
                foreach ($row as $val) {
                    $colLetter = self::columnIndexToLetter($colIdx);
                    if ($val === null || $val === '') {
                        // Empty
                    } elseif (is_numeric($val) && !is_string($val)) {
                        $ws .= '<c r="' . $colLetter . $rowIdx . '" s="0"><v>' . $val . '</v></c>';
                    } else {
                        $sIdx = $getStringIndex((string)$val);
                        $ws .= '<c r="' . $colLetter . $rowIdx . '" t="s" s="0"><v>' . $sIdx . '</v></c>';
                    }
                    $colIdx++;
                }
                $ws .= '</row>';
                $rowIdx++;
            }

            $ws .= '</sheetData>';
            $ws .= '</worksheet>';
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $ws);
        }

        // 7. xl/sharedStrings.xml
        $ss = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $ss .= '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($sharedStrings) . '" uniqueCount="' . count($sharedStrings) . '">';
        foreach ($sharedStrings as $str) {
            $escaped = htmlspecialchars($str, ENT_XML1, 'UTF-8');
            $ss .= '<si><t>' . $escaped . '</t></si>';
        }
        $ss .= '</sst>';
        $zip->addFromString('xl/sharedStrings.xml', $ss);

        $zip->close();
        $content = file_get_contents($tempFile);
        @unlink($tempFile);
        return $content;
    }

    private static function columnIndexToLetter(int $colIndex): string
    {
        $colIndex++;
        $letter = '';
        while ($colIndex > 0) {
            $modulo = ($colIndex - 1) % 26;
            $letter = chr(65 + $modulo) . $letter;
            $colIndex = (int)(($colIndex - $modulo) / 26);
        }
        return $letter;
    }
}

/**
 * Saves the Excel content as a password-protected .xlsx: Excel asks for the password every time it is opened.
 * If encryption is not possible it fails; an open file is never saved as "encrypted".
 */
function create_protected_report_file(string $xlsxData, string $password, string $destPath, ?string &$error = null): bool
{
    $dir = dirname($destPath);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        $error = 'cannot create folder ' . basename($dir);
        return false;
    }
    // A folder uploaded with file permissions (644) looks writable, but nothing can be created in it
    if (!is_executable($dir)) { @chmod($dir, 0755); clearstatcache(); }
    if (!is_writable($dir) || !is_executable($dir)) {
        $error = 'folder not writable: ' . basename($dir);
        return false;
    }

    try {
        $file = xlsx_encrypt($xlsxData, $password);
    } catch (Throwable $e) {
        $error = 'excel encryption failed: ' . $e->getMessage();
        return false;
    }
    if (@file_put_contents($destPath, $file) !== strlen($file)) {
        $error = 'could not write the report file';
        @unlink($destPath);
        return false;
    }
    return true;
}

/** Excel's own password protection (MS-OFFCRYPTO "agile" encryption, Excel 2010 and later): AES-256, SHA-512, 100,000 rounds. */
function xlsx_encrypt(string $xlsx, string $password): string
{
    if ($password === '') throw new InvalidArgumentException('empty password');
    $spin = 100000;
    $aes = function (string $data, string $key, string $iv): string {
        $data = str_pad($data, (int)ceil(strlen($data) / 16) * 16, "\0");
        $out = openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($out === false) throw new RuntimeException('AES-256 is not available');
        return $out;
    };
    $sha = fn(string $d): string => hash('sha512', $d, true);

    // The file content, in 4096-byte blocks
    $key = random_bytes(32);
    $salt = random_bytes(16);
    $package = pack('P', strlen($xlsx));
    foreach (str_split($xlsx, 4096) as $i => $block) {
        $package .= $aes($block, $key, substr($sha($salt . pack('V', $i)), 0, 16));
    }

    // Integrity check
    $hmacKey = random_bytes(64);
    $encHmacKey = $aes($hmacKey, $key, substr($sha($salt . "\x5f\xb2\xad\x01\x0c\xb9\xe1\xf6"), 0, 16));
    $encHmac = $aes(hash_hmac('sha512', $package, $hmacKey, true), $key, substr($sha($salt . "\xa0\x67\x7f\x02\xb2\x2c\x84\x33"), 0, 16));

    // The file key, locked with the password
    $pwSalt = random_bytes(16);
    $h = $sha($pwSalt . mb_convert_encoding($password, 'UTF-16LE', 'UTF-8'));
    for ($i = 0; $i < $spin; $i++) $h = hash('sha512', pack('V', $i) . $h, true);
    $lock = fn(string $data, string $blockKey): string => base64_encode($aes($data, substr($sha($h . $blockKey), 0, 32), $pwSalt));
    $verifier = random_bytes(16);

    $alg = 'blockSize="16" keyBits="256" hashSize="64" cipherAlgorithm="AES" cipherChaining="ChainingModeCBC" hashAlgorithm="SHA512"';
    $info = pack('vvV', 4, 4, 0x40)
        . '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\r\n"
        . '<encryption xmlns="http://schemas.microsoft.com/office/2006/encryption" xmlns:p="http://schemas.microsoft.com/office/2006/keyEncryptor/password" xmlns:c="http://schemas.microsoft.com/office/2006/keyEncryptor/certificate">'
        . '<keyData saltSize="16" ' . $alg . ' saltValue="' . base64_encode($salt) . '"/>'
        . '<dataIntegrity encryptedHmacKey="' . base64_encode($encHmacKey) . '" encryptedHmacValue="' . base64_encode($encHmac) . '"/>'
        . '<keyEncryptors><keyEncryptor uri="http://schemas.microsoft.com/office/2006/keyEncryptor/password">'
        . '<p:encryptedKey spinCount="' . $spin . '" saltSize="16" ' . $alg . ' saltValue="' . base64_encode($pwSalt) . '"'
        . ' encryptedVerifierHashInput="' . $lock($verifier, "\xfe\xa7\xd2\x76\x3b\x4b\x9e\x79") . '"'
        . ' encryptedVerifierHashValue="' . $lock($sha($verifier), "\xd7\xaa\x0f\x6d\x30\x61\x34\x4e") . '"'
        . ' encryptedKeyValue="' . $lock($key, "\x14\x6e\x0b\xe7\xab\xac\xd0\xd6") . '"/>'
        . '</keyEncryptor></keyEncryptors></encryption>';
    return ole_container($info, $package);
}

/**
 * The outer file of a password-protected Office document (MS-CFB, 512-byte sectors) with its fixed set of streams.
 * shortcut: files up to about 6.8 MB (109 FAT sectors); add DIFAT sectors if reports ever get bigger.
 */
function ole_container(string $info, string $package): string
{
    $u = fn(string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
    $lp = fn(string $s): string => pack('V', strlen($s) * 2) . $u($s) . (strlen($s) % 2 ? "\0\0" : ''); // length, text, padded to 4 bytes
    $ver = str_repeat(pack('vv', 1, 0), 3);
    $mapEntry = pack('VV', 1, 0) . $lp('EncryptedPackage') . $lp('StrongEncryptionDataSpace');
    $transform = pack('V', 1) . $lp('{FF9A3F03-56EF-4613-BDD5-5A41C1D07246}');

    // name, type (5 root, 1 folder, 2 stream), left, right, child, content. Siblings are ordered by name length, then name.
    $no = 0xFFFFFFFF;
    $entries = [
        ['Root Entry', 5, $no, $no, 2, ''],
        ["\x06DataSpaces", 1, $no, $no, 5, ''],
        ['EncryptionInfo', 2, 1, 3, $no, $info],
        ['EncryptedPackage', 2, $no, $no, $no, $package],
        ['Version', 2, $no, $no, $no, $lp('Microsoft.Container.DataSpaces') . $ver],
        ['DataSpaceMap', 2, 4, 6, $no, pack('VVV', 8, 1, strlen($mapEntry) + 4) . $mapEntry],
        ['DataSpaceInfo', 1, $no, 7, 8, ''],
        ['TransformInfo', 1, $no, $no, 9, ''],
        ['StrongEncryptionDataSpace', 2, $no, $no, $no, pack('VV', 8, 1) . $lp('StrongEncryptionTransform')],
        ['StrongEncryptionTransform', 1, $no, $no, 10, ''],
        ["\x06Primary", 2, $no, $no, $no, pack('V', strlen($transform) + 4) . $transform . $lp('Microsoft.Container.EncryptionTransform') . $ver . pack('VVVV', 0, 0, 0, 4)],
    ];

    $end = 0xFFFFFFFE;
    $chain = function (array &$table, int $count) use ($end): int { // appends a chain of $count sectors, returns its first sector
        if ($count === 0) return $end;
        $start = count($table);
        for ($i = 1; $i < $count; $i++) $table[] = $start + $i;
        $table[] = $end;
        return $start;
    };
    $pad = fn(string $s, int $size): string => str_pad($s, (int)ceil(strlen($s) / $size) * $size, "\0");

    // Streams under 4096 bytes go to the mini stream (64-byte sectors), larger ones to normal sectors
    $fat = $miniFat = $starts = [];
    $sectors = $mini = '';
    foreach ($entries as $i => $en) {
        if ($en[1] !== 2) { $starts[$i] = 0; continue; }
        if (strlen($en[5]) < 4096) {
            $starts[$i] = $chain($miniFat, (int)ceil(strlen($en[5]) / 64));
            $mini .= $pad($en[5], 64);
        } else {
            $starts[$i] = $chain($fat, (int)ceil(strlen($en[5]) / 512));
            $sectors .= $pad($en[5], 512);
        }
    }
    $starts[0] = $chain($fat, (int)ceil(strlen($mini) / 512));
    $sectors .= $pad($mini, 512);
    $miniFatCount = (int)ceil(count($miniFat) / 128);
    $miniFatStart = $chain($fat, $miniFatCount);
    $sectors .= str_pad(pack('V*', ...$miniFat), $miniFatCount * 512, "\xFF");

    $dir = '';
    foreach ($entries as $i => [$name, $type, $left, $right, $child, $data]) {
        $size = $i === 0 ? strlen($mini) : strlen($data);
        $red = $i === 7; // the one entry on the deepest level of its folder
        $dir .= str_pad($u($name), 64, "\0") . pack('vCC', strlen($name) * 2 + 2, $type, $red ? 0 : 1)
            . pack('VVV', $left, $right, $child) . str_repeat("\0", 36) . pack('VP', $starts[$i], $size);
    }
    $dir .= str_repeat("\0", 68) . pack('VVV', $no, $no, $no) . str_repeat("\0", 48); // unused entry, fills the sector
    $dirStart = $chain($fat, strlen($dir) / 512);
    $sectors .= $dir;

    $used = count($fat);
    $fatCount = 1;
    while ($fatCount * 128 < $used + $fatCount) $fatCount++;
    if ($fatCount > 109) throw new RuntimeException('the report is too large');
    for ($i = 0; $i < $fatCount; $i++) $fat[] = 0xFFFFFFFD;
    $sectors .= str_pad(pack('V*', ...$fat), $fatCount * 512, "\xFF");

    $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 16) . pack('v5', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\0", 6)
        . pack('V9', 0, $fatCount, $dirStart, 0, 4096, $miniFatStart, $miniFatCount, $end, 0)
        . str_pad(pack('V*', ...range($used, $used + $fatCount - 1)), 436, "\xFF");
    return $header . $sectors;
}

/**
 * Reads the rows of the first sheet (text/numbers only, no formatting). Empty rows are skipped.
 * Date cells arrive as Excel serial numbers; converting them is up to the caller.
 * shortcut: only the first sheet and simple cells; reads the stored result of formulas.
 */
function xlsx_read_rows(string $path, int $maxRows = 1000): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('The file could not be opened. Please save it as .xlsx.');
    // Against decompression bombs: unpacked size at most 5 MB
    foreach (['xl/sharedStrings.xml', 'xl/worksheets/sheet1.xml'] as $n) {
        if (($st = $zip->statName($n)) !== false && $st['size'] > 5 * 1024 * 1024) { $zip->close(); throw new RuntimeException('The file content is too large.'); }
    }
    $strings = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        if (stripos($xml, '<!DOCTYPE') !== false) throw new RuntimeException('File format not supported.'); // Against XML entity attacks
        foreach ((new SimpleXMLElement($xml, LIBXML_NONET))->si as $si) {
            $strings[] = isset($si->t) ? (string)$si->t : implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]')));
        }
    }
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheet === false) throw new RuntimeException('No sheet was found in the file.');
    if (stripos($sheet, '<!DOCTYPE') !== false) throw new RuntimeException('File format not supported.');
    $rows = [];
    foreach ((new SimpleXMLElement($sheet, LIBXML_NONET))->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $col = 0;
            foreach (str_split(preg_replace('/\d+/', '', (string)$c['r'])) as $ch) $col = $col * 26 + ord($ch) - 64;
            $t = (string)$c['t'];
            $v = $t === 's' ? ($strings[(int)$c->v] ?? '') : ($t === 'inlineStr' ? (string)$c->is->t : (string)$c->v);
            if ($col > 50) continue; // the template has 6 columns; an extreme column address must not inflate memory
            $cells[max(0, $col - 1)] = trim($v);
        }
        if (array_filter($cells, 'strlen')) {
            $out = array_fill(0, max(array_keys($cells)) + 1, '');
            foreach ($cells as $i => $v) $out[$i] = $v;
            $rows[] = $out;
        }
        if (count($rows) > $maxRows) throw new RuntimeException("At most $maxRows rows can be uploaded.");
    }
    return $rows;
}
