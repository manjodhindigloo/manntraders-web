<?php
declare(strict_types=1);

/**
 * Reads .xlsx (no external libraries — uses ZipArchive + SimpleXML) and .csv.
 * Returns a list of rows; each row is a list of cell strings (0-indexed columns).
 */
class SheetReader
{
    /** @return array{sheet:string, rows:array<int,array<int,string>>} */
    public static function read(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'xlsx') {
            return self::readXlsx($path);
        }
        if ($ext === 'csv') {
            return ['sheet' => 'CSV', 'rows' => self::readCsv($path)];
        }
        if ($ext === 'xls') {
            $sheets = array_values(array_filter(XlsReader::readSheets($path), fn($s) => !$s['hidden']));
            if (!$sheets) throw new InvalidArgumentException('The workbook has no visible sheets.');
            $pick = $sheets[0];
            foreach ($sheets as $s) if (strcasecmp(trim($s['name']), 'Products') === 0) { $pick = $s; break; }
            return ['sheet' => $pick['name'], 'rows' => $pick['rows']];
        }
        throw new InvalidArgumentException('Please upload an .xlsx, .xls or .csv file.');
    }

    /**
     * Every visible sheet of a workbook (xlsx / xls), or the single CSV table.
     * @return array<int, array{name:string, rows:array}>
     */
    public static function readAll(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'csv') return [['name' => 'CSV', 'rows' => self::readCsv($path)]];
        if ($ext === 'xls') {
            return array_values(array_map(fn($s) => ['name' => $s['name'], 'rows' => $s['rows']],
                array_filter(XlsReader::readSheets($path), fn($s) => !$s['hidden'])));
        }
        if ($ext !== 'xlsx') throw new InvalidArgumentException('Please upload an .xlsx, .xls or .csv file.');
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP "zip" extension is required to read .xlsx files. Enable it in your hosting panel, or upload a .csv instead.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new InvalidArgumentException('This file is not a valid .xlsx workbook.');
        try {
            $wb = self::loadXml($zip->getFromName('xl/workbook.xml'));
            $rels = self::loadXml($zip->getFromName('xl/_rels/workbook.xml.rels'));
            if (!$wb || !$rels) throw new InvalidArgumentException('This file is not a valid .xlsx workbook.');
            $targets = [];
            foreach ($rels->Relationship as $rel) $targets[(string) $rel['Id']] = (string) $rel['Target'];
            $shared = self::sharedStrings($zip);
            $out = [];
            foreach ($wb->sheets->sheet as $s) {
                if (in_array((string) $s['state'], ['hidden', 'veryHidden'], true)) continue;
                $rid = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $t = ltrim($targets[$rid] ?? '', '/');
                if ($t === '') continue;
                $t = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                $xml = $zip->getFromName($t);
                if ($xml === false) continue;
                $out[] = ['name' => (string) $s['name'], 'rows' => self::parseSheet($xml, $shared)];
            }
            return $out;
        } finally {
            $zip->close();
        }
    }

    // ------------------------------------------------------------------ CSV

    public static function readCsv(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            throw new InvalidArgumentException('The CSV file is empty.');
        }
        // Strip UTF-8 BOM; convert from Windows-1252 if not valid UTF-8 (Excel "CSV" exports)
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        } elseif (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            if ($r === [null]) {
                $rows[] = [];
                continue;
            }
            $rows[] = array_map(fn($c) => trim((string) $c), $r);
        }
        fclose($fh);
        return $rows;
    }

    // ----------------------------------------------------------------- XLSX

    public static function readXlsx(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP "zip" extension is required to read .xlsx files. Enable it in your hosting panel, or upload a .csv instead.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('This file is not a valid .xlsx workbook.');
        }
        try {
            $sheetPath = self::pickSheet($zip, $sheetName);
            $shared = self::sharedStrings($zip);
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false) {
                throw new InvalidArgumentException('Could not read the worksheet inside the .xlsx file.');
            }
            return ['sheet' => $sheetName, 'rows' => self::parseSheet($xml, $shared)];
        } finally {
            $zip->close();
        }
    }

    /** Prefers a sheet named "Products" (same as the app), otherwise the first sheet. */
    private static function pickSheet(ZipArchive $zip, ?string &$sheetName): string
    {
        $wb = self::loadXml($zip->getFromName('xl/workbook.xml'));
        $rels = self::loadXml($zip->getFromName('xl/_rels/workbook.xml.rels'));
        if (!$wb || !$rels) {
            throw new InvalidArgumentException('This file is not a valid .xlsx workbook.');
        }
        $targets = [];
        foreach ($rels->Relationship as $rel) {
            $targets[(string) $rel['Id']] = (string) $rel['Target'];
        }
        $sheets = [];
        foreach ($wb->sheets->sheet as $s) {
            $rid = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $sheets[] = ['name' => (string) $s['name'], 'rid' => $rid];
        }
        if (!$sheets) {
            throw new InvalidArgumentException('The workbook has no sheets.');
        }
        $chosen = $sheets[0];
        foreach ($sheets as $s) {
            if (strcasecmp(trim($s['name']), 'Products') === 0) {
                $chosen = $s;
                break;
            }
        }
        $sheetName = $chosen['name'];
        $target = $targets[$chosen['rid']] ?? 'worksheets/sheet1.xml';
        $target = ltrim($target, '/');
        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
    }

    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = self::loadXml($zip->getFromName('xl/sharedStrings.xml'));
        if (!$xml) {
            return [];
        }
        $out = [];
        foreach ($xml->si as $si) {
            $out[] = self::richText($si);
        }
        return $out;
    }

    private static function richText(SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $s = '';
        foreach ($node->r as $run) {
            $s .= (string) $run->t;
        }
        return $s;
    }

    private static function parseSheet(string $xml, array $shared): array
    {
        $doc = self::loadXml($xml);
        if (!$doc || !isset($doc->sheetData)) {
            return [];
        }
        $rows = [];
        foreach ($doc->sheetData->row as $row) {
            $rIndex = isset($row['r']) ? ((int) $row['r']) - 1 : count($rows);
            $cells = [];
            $nextCol = 0;
            foreach ($row->c as $c) {
                $col = isset($c['r']) ? self::colIndex((string) $c['r']) : $nextCol;
                $nextCol = $col + 1;
                $type = (string) $c['t'];
                $v = isset($c->v) ? (string) $c->v : '';
                switch ($type) {
                    case 's':
                        $val = $shared[(int) $v] ?? '';
                        break;
                    case 'inlineStr':
                        $val = isset($c->is) ? self::richText($c->is) : '';
                        break;
                    case 'b':
                        $val = $v === '1' ? 'TRUE' : 'FALSE';
                        break;
                    case 'str':
                    case 'e':
                        $val = $v;
                        break;
                    default: // number
                        $val = self::normalizeNumber($v);
                }
                $cells[$col] = trim($val);
            }
            if ($cells) {
                $max = max(array_keys($cells));
                $line = array_fill(0, $max + 1, '');
                foreach ($cells as $i => $val) {
                    $line[$i] = $val;
                }
            } else {
                $line = [];
            }
            // keep row numbering faithful to Excel (blank rows stay blank)
            while (count($rows) < $rIndex) {
                $rows[] = [];
            }
            $rows[] = $line;
        }
        return $rows;
    }

    /** 54990 -> "54990", 31199.700000000001 -> "31199.7" */
    public static function normalizeNumber(string $v): string
    {
        if ($v === '' || !is_numeric($v)) {
            return $v;
        }
        $f = (float) $v;
        if (abs($f) < 1e15 && $f == floor($f)) {
            return (string) (int) $f;
        }
        $s = rtrim(rtrim(sprintf('%.6F', $f), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }

    private static function colIndex(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref));
        $n = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return $n - 1;
    }

    private static function loadXml($xml): ?SimpleXMLElement
    {
        if ($xml === false || $xml === null || $xml === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch external resources
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc ?: null;
    }
}
