<?php
declare(strict_types=1);

/** Writes one sheet to an .xlsx file (needs only PHP's zip extension). */
class XlsxWriter
{
    /**
     * Strings are written as text (so "73566" stays a model number and "=…" is never a formula);
     * ints and floats are written as numbers, shown with Indian digit grouping.
     * @param string[] $headers
     * @param array<int, array<int, string|int|float>> $rows
     */
    public static function build(string $sheetName, array $headers, array $rows): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP "zip" extension is required to create .xlsx files. Enable it in your hosting panel, or export a PDF instead.');
        }
        $widths = array_map(fn($h) => mb_strlen($h) + 4, $headers);
        $data = self::row(1, $headers, 1);
        foreach (array_values($rows) as $i => $row) {
            $data .= self::row($i + 2, $row, 0);
            foreach ($row as $c => $v) $widths[$c] = max($widths[$c], min(60, mb_strlen((string) $v) + 3));
        }
        $cols = '';
        foreach ($widths as $c => $w) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        $range = 'A1:' . self::col(count($headers) - 1) . (count($rows) + 1);
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006';
        $inr = '[&gt;=10000000]##\,##\,##\,##0;[&gt;=100000]##\,##\,##0;##,##0';
        // sheet names: at most 31 characters, none of []:*?/\
        $sheetName = trim(mb_substr((string) preg_replace('/[\[\]:*?\/\\\\]+/u', ' ', $sheetName), 0, 31), " '") ?: 'Products';

        $files = [
            '[Content_Types].xml' => "<Types xmlns=\"$pkg/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/>"
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => "<Relationships xmlns=\"$pkg/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
            'xl/workbook.xml' => "<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets><sheet name=\"" . self::esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => "<Relationships xmlns=\"$pkg/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet1.xml\"/><Relationship Id=\"rId2\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>",
            // cell styles: 0 text, 1 header, 2 whole number, 3 number with paise
            'xl/styles.xml' => "<styleSheet xmlns=\"$main\"><numFmts count=\"1\"><numFmt numFmtId=\"164\" formatCode=\"$inr\"/></numFmts>"
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1D4ED8"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
            'xl/worksheets/sheet1.xml' => "<worksheet xmlns=\"$main\"><sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"1\" topLeftCell=\"A2\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews>"
                . "<cols>$cols</cols><sheetData>$data</sheetData><autoFilter ref=\"$range\"/></worksheet>",
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($tmp === false) throw new RuntimeException('Could not create a temporary file on the server.');
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the .xlsx file.');
            foreach ($files as $name => $xml) $zip->addFromString($name, $x . $xml);
            if (!$zip->close()) throw new RuntimeException('Could not create the .xlsx file.');
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private static function row(int $n, array $cells, int $style): string
    {
        $s = '<row r="' . $n . '">';
        foreach (array_values($cells) as $c => $v) {
            $ref = self::col($c) . $n;
            if (is_int($v) || is_float($v)) {
                $whole = (float) $v === floor((float) $v);
                $s .= '<c r="' . $ref . '" s="' . ($whole ? 2 : 3) . '"><v>' . ($whole ? sprintf('%.0F', $v) : rtrim(sprintf('%.6F', $v), '0')) . '</v></c>';
            } elseif ($v !== '') {
                $s .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
            }
        }
        return $s . '</row>';
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
        return $s;
    }

    private static function esc(string $v): string
    {
        $v = mb_substr(mb_scrub($v, 'UTF-8'), 0, 32767); // Excel's limit per cell
        return htmlspecialchars((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $v), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
