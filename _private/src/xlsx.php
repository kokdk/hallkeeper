<?php
declare(strict_types=1);

/**
 * Lightweight, standards-compliant XLSX (Excel) writer with no dependencies.
 * PHP 8.1 uyumlu.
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

        // Shared strings topla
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
        $styles .= '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0"/>'; // 2: Alternatif
        $styles .= '</cellXfs>';
        $styles .= '</styleSheet>';
        $zip->addFromString('xl/styles.xml', $styles);

        // 6. Sayfalar (Sheets)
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
 * Packs the Excel content into an encrypted ZIP archive.
 * The Excel file inside cannot be opened or extracted without the password.
 */
function create_protected_report_file(string $xlsxData, string $innerFilename, string $password, string $destPath, ?string &$error = null): bool
{
    $dir = dirname($destPath);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        $error = 'cannot create folder ' . basename($dir);
        return false;
    }
    if (!is_writable($dir)) {
        $error = 'folder not writable: ' . basename($dir);
        return false;
    }

    // Some hosts cannot create a new zip directly in the storage folder (code 5), so it is built in the temp folder and copied.
    $tmp = tempnam(sys_get_temp_dir(), 'report_');
    $zip = new ZipArchive();
    if (($rc = $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE)) !== true) {
        $error = 'zip open failed (code ' . $rc . ')';
        @unlink($tmp);
        return false;
    }

    $zip->addFromString($innerFilename, $xlsxData);

    // If encryption is not possible, fail instead of producing an open file and calling it "encrypted".
    // The server's libzip may not support AES: fall back to the classic ZIP password.
    if ($password !== '') {
        $encrypted = false;
        foreach (['EM_AES_256', 'EM_TRAD_PKWARE'] as $m) {
            if (defined("ZipArchive::$m") && $zip->setEncryptionName($innerFilename, constant("ZipArchive::$m"), $password)) {
                $encrypted = true;
                break;
            }
        }
        if (!$encrypted) {
            $error = 'zip encryption not supported on this server (libzip ' . (defined('ZipArchive::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : '?') . ')';
            $zip->unchangeAll();
            $zip->close();
            @unlink($tmp);
            return false;
        }
    }

    if (!$zip->close()) {
        $error = 'zip save failed: ' . $zip->getStatusString();
        @unlink($tmp);
        return false;
    }
    $saved = @copy($tmp, $destPath);
    @unlink($tmp);
    if (!$saved) {
        $error = 'could not copy the zip to ' . basename($dir);
        @unlink($destPath);
    }
    return $saved;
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
