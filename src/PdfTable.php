<?php
declare(strict_types=1);

/**
 * Turns a table printed in a (digital, not scanned) PDF price list into rows.
 *
 * How: pdfparser gives each text run with its start position and font. We cut
 * runs at large horizontal jumps (the gaps between table cells), measure every
 * piece with the font's glyph widths, then line cells up under the header row.
 */
class PdfTable
{
    private const CELL_GAP = 250;   // TJ jump (1/1000 em) that separates two cells
    private const ROW_TOL = 3.0;    // points: cells closer than this are on the same row

    public static function available(): bool
    {
        return extension_loaded('zlib') && (extension_loaded('iconv') || function_exists('iconv'));
    }

    private static function boot(): void
    {
        static $done = false;
        if ($done) return;
        spl_autoload_register(function ($class) {
            if (str_starts_with($class, 'Smalot\\PdfParser\\')) {
                $f = __DIR__ . '/vendor/' . str_replace('\\', '/', $class) . '.php';
                if (is_file($f)) require $f;
            }
        });
        $done = true;
    }

    /**
     * @return array{headers: string[], rows: array<int, array<int,string>>, text: string, pages: int}
     *         rows are lists aligned with headers.
     */
    public static function read(string $path): array
    {
        if (!self::available()) {
            throw new RuntimeException('Reading PDFs needs the PHP "zlib" and "iconv" extensions. Enable them in your hosting panel, or upload the price list as Excel.');
        }
        self::boot();
        $cfg = new \Smalot\PdfParser\Config();
        $cfg->setDataTmFontInfoHasToBeIncluded(true);
        $cfg->setRetainImageContent(false);
        try {
            $pdf = (new \Smalot\PdfParser\Parser([], $cfg))->parseFile($path);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Could not open this PDF: ' . $e->getMessage());
        }

        $pages = $pdf->getPages();
        $cellsByPage = [];
        $allText = '';
        foreach ($pages as $page) {
            $cells = self::pageCells($page);
            $cellsByPage[] = $cells;
            foreach ($cells as $c) $allText .= $c['t'] . ' ';
        }
        if (trim($allText) === '') {
            throw new InvalidArgumentException('No text found in this PDF. It is probably a scanned image — ask the brand for an Excel or digital PDF version.');
        }
        return self::buildTable($cellsByPage) + ['text' => $allText, 'pages' => count($pages)];
    }

    // ------------------------------------------------------------------
    // 1. Cells with positions
    // ------------------------------------------------------------------

    /** @return array<int, array{x0:float,x1:float,y:float,t:string}> */
    private static function pageCells(\Smalot\PdfParser\Page $page): array
    {
        $dataCmds = $page->getDataCommands();
        $tm = $page->getDataTm($dataCmds);
        $raw = [];
        foreach ($dataCmds as $c) {
            if (($c['o'] ?? '') === 'TJ' || ($c['o'] ?? '') === 'Tj') $raw[] = $c;
        }
        $aligned = count($raw) === count($tm);
        $widthCache = [];
        $out = [];

        foreach ($tm as $i => $item) {
            [$m, $text] = $item;
            $fontId = (string) ($item[2] ?? '');
            // effective font size = Tf size x text-matrix scale (e.g. 9.14 x 0.75)
            $size = (float) ($item[3] ?? 10) * (hypot((float) $m[0], (float) $m[1]) ?: 1.0);
            $x = (float) $m[4];
            $y = (float) $m[5];
            $font = $fontId !== '' ? $page->getFont($fontId) : null;

            if (!$aligned || !$font || ($raw[$i]['o'] ?? '') !== 'TJ' || !is_array($raw[$i]['c'] ?? null)) {
                // fall back: one cell, rough width
                $t = trim((string) $text);
                if ($t !== '') $out[] = ['x0' => $x, 'x1' => $x + mb_strlen($t) * $size * 0.5, 'y' => $y, 't' => $t];
                continue;
            }

            if (!isset($widthCache[$fontId])) $widthCache[$fontId] = self::fontWidths($font);
            [$widths, $dw, $twoByte] = $widthCache[$fontId];

            $cursor = $x;
            $segCmds = [];
            $segStart = $x;
            $flush = function () use (&$segCmds, &$segStart, &$cursor, &$out, $font, $y) {
                if (!$segCmds) return;
                $t = trim(preg_replace('/\s+/u', ' ', $font->decodeText($segCmds)));
                if ($t !== '') $out[] = ['x0' => $segStart, 'x1' => $cursor, 'y' => $y, 't' => $t];
                $segCmds = [];
            };

            foreach ($raw[$i]['c'] as $part) {
                $type = $part['t'] ?? '';
                if ($type === 'n') {
                    $n = (float) $part['c'];
                    if ($n <= -self::CELL_GAP) {           // big jump to the right = new cell
                        $flush();
                        $cursor -= $n / 1000 * $size;
                        $segStart = $cursor;
                        continue;
                    }
                    $cursor -= $n / 1000 * $size;
                    $segCmds[] = $part;
                    continue;
                }
                if (!$segCmds) $segStart = $cursor;
                $segCmds[] = $part;
                $cursor += self::advance($part, $widths, $dw, $twoByte) / 1000 * $size;
            }
            $flush();
        }
        return $out;
    }

    /** Glyph widths for simple (Widths) and CID (DescendantFonts/W) fonts. */
    private static function fontWidths(\Smalot\PdfParser\Font $font): array
    {
        $h = $font->getHeader();
        $widths = [];
        $dw = 500.0;
        $twoByte = false;
        try {
            $sub = (string) $h->get('Subtype')->getContent();
            if ($sub === 'Type0') {
                $twoByte = true;
                $desc = $h->get('DescendantFonts');
                $df = method_exists($desc, 'getContent') ? ($desc->getContent()[0] ?? null) : null;
                if ($df) {
                    $dfh = $df instanceof \Smalot\PdfParser\PDFObject ? $df->getHeader() : $df;
                    $dwEl = $dfh->get('DW');
                    if (is_numeric($dwEl->getContent())) $dw = (float) $dwEl->getContent();
                    $w = $dfh->get('W');
                    $els = $w instanceof \Smalot\PdfParser\PDFObject ? $w->getHeader()->getElements() : (array) $w->getContent();
                    $els = array_values($els);
                    for ($k = 0; $k < count($els);) {
                        $first = (int) $els[$k]->getContent();
                        $next = $els[$k + 1] ?? null;
                        if ($next instanceof \Smalot\PdfParser\Element\ElementArray) {
                            $c = $first;
                            foreach ($next->getContent() as $wv) $widths[$c++] = (float) $wv->getContent();
                            $k += 2;
                        } elseif ($next !== null && isset($els[$k + 2])) {
                            $last = (int) $next->getContent();
                            $wv = (float) $els[$k + 2]->getContent();
                            for ($c = $first; $c <= $last && $c - $first < 65536; $c++) $widths[$c] = $wv;
                            $k += 3;
                        } else {
                            break;
                        }
                    }
                }
            } else {
                $fc = (int) $h->get('FirstChar')->getContent();
                $ws = $h->get('Widths');
                $list = $ws instanceof \Smalot\PdfParser\PDFObject ? $ws->getHeader()->getElements() : (array) $ws->getContent();
                foreach (array_values($list) as $j => $wv) $widths[$fc + $j] = (float) $wv->getContent();
            }
        } catch (Throwable $e) {
            // keep defaults
        }
        if ($widths) $dw = $dw ?: (array_sum($widths) / count($widths));
        return [$widths, $dw, $twoByte];
    }

    private static function advance(array $part, array $widths, float $dw, bool $twoByte): float
    {
        $type = $part['t'] ?? '';
        $s = (string) ($part['c'] ?? '');
        $codes = [];
        if ($type === '<') {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $s);
            $step = $twoByte ? 4 : 2;
            for ($k = 0; $k + $step <= strlen($hex); $k += $step) $codes[] = hexdec(substr($hex, $k, $step));
        } else {
            $s = stripcslashes($s);
            for ($k = 0; $k < strlen($s); $k++) $codes[] = ord($s[$k]);
        }
        $sum = 0.0;
        foreach ($codes as $c) $sum += $widths[$c] ?? $dw;
        return $sum;
    }

    // ------------------------------------------------------------------
    // 2. Cells -> rows -> table
    // ------------------------------------------------------------------

    private static function rows(array $cells): array
    {
        usort($cells, fn($a, $b) => $b['y'] <=> $a['y'] ?: $a['x0'] <=> $b['x0']);
        $rows = [];
        foreach ($cells as $c) {
            $n = count($rows);
            if ($n && abs($rows[$n - 1]['y'] - $c['y']) <= self::ROW_TOL) {
                $rows[$n - 1]['cells'][] = $c;
            } else {
                $rows[] = ['y' => $c['y'], 'cells' => [$c]];
            }
        }
        foreach ($rows as &$r) usort($r['cells'], fn($a, $b) => $a['x0'] <=> $b['x0']);
        return $rows;
    }

    private static function isHeaderish(array $row): bool
    {
        if (count($row['cells']) < 3) return false;
        $letters = 0;
        foreach ($row['cells'] as $c) {
            if (preg_match('/^[^\d₹]*[A-Za-z][^\d₹]*$/u', $c['t'])) $letters++;
        }
        return $letters >= count($row['cells']) * 0.7;
    }

    /** Finds the header (may span 2-3 lines) and lines up all data cells under it. */
    private static function buildTable(array $cellsByPage): array
    {
        $headers = null;   // [ ['t'=>, 'x0'=>, 'x1'=>] ]
        $headerKey = '';
        $outRows = [];
        $dataRows = [];

        foreach ($cellsByPage as $cells) {
            $rows = self::rows($cells);
            $start = null;
            // locate header on this page: first header-like row followed by a numeric-ish row
            for ($r = 0; $r < count($rows); $r++) {
                if (!self::isHeaderish($rows[$r])) continue;
                $group = [$rows[$r]];
                $k = $r + 1;
                while (isset($rows[$k]) && $rows[$k - 1]['y'] - $rows[$k]['y'] < 16 && self::isHeaderish($rows[$k]) === false
                       && count($rows[$k]['cells']) <= 4 && !preg_match('/\d/', implode('', array_column($rows[$k]['cells'], 't')))) {
                    $group[] = $rows[$k];
                    $k++;
                }
                // also merge a header line just ABOVE (two-line headers like RETAILER / BASIC)
                if ($r > 0 && $rows[$r - 1]['y'] - $rows[$r]['y'] < 16 && count($rows[$r - 1]['cells']) <= 4
                    && !preg_match('/\d/', implode('', array_column($rows[$r - 1]['cells'], 't')))) {
                    array_unshift($group, $rows[$r - 1]);
                }
                $h = self::mergeHeader($group);
                if (count($h) >= 3) {
                    $key = implode('|', array_map(fn($c) => self::norm($c['t']), $h));
                    if ($headers === null) { $headers = $h; $headerKey = $key; }
                    if ($key === $headerKey || $headers !== null) { $start = $k; }
                    break;
                }
            }
            if ($headers === null || $start === null) continue;

            for ($r = $start; $r < count($rows); $r++) {
                $row = $rows[$r];
                if (self::isHeaderish($row) && count($row['cells']) >= count($headers) - 2) continue; // repeated header
                $dataRows[] = $row['cells'];
            }
        }
        if ($headers !== null) {
            $outRows = self::assign($headers, $dataRows ?? []);
        }
        if ($headers === null) {
            throw new InvalidArgumentException('Could not find a table header in this PDF.');
        }
        return ['headers' => array_map(fn($c) => $c['t'], $headers), 'rows' => $outRows];
    }

    /**
     * Two passes so left-aligned text under a centred header still lands in the
     * right column: (1) cells overlapping exactly one header teach us each
     * column's real width; (2) everything else goes to the best widened column.
     */
    private static function assign(array $headers, array $dataRows): array
    {
        $spans = array_map(fn($h) => [$h['x0'], $h['x1']], $headers);
        foreach ($dataRows as $cells) {
            foreach ($cells as $c) {
                $hits = [];
                foreach ($headers as $i => $h) {
                    if (min($c['x1'], $h['x1']) - max($c['x0'], $h['x0']) > 0) $hits[] = $i;
                }
                if (count($hits) === 1) {
                    $i = $hits[0];
                    $spans[$i][0] = min($spans[$i][0], $c['x0']);
                    $spans[$i][1] = max($spans[$i][1], $c['x1']);
                }
            }
        }
        // widened spans must not cross the neighbouring header
        $n = count($headers);
        for ($i = 0; $i < $n; $i++) {
            if ($i > 0) $spans[$i][0] = max($spans[$i][0], $headers[$i - 1]['x1']);
            if ($i < $n - 1) $spans[$i][1] = min($spans[$i][1], $headers[$i + 1]['x0']);
        }
        $out = [];
        foreach ($dataRows as $cells) {
            $vals = array_fill(0, $n, '');
            foreach ($cells as $c) {
                $col = self::columnFor($c, array_map(fn($s) => ['x0' => $s[0], 'x1' => $s[1]], $spans));
                if ($col === null) continue;
                $vals[$col] = trim($vals[$col] . ' ' . $c['t']);
            }
            if (count(array_filter($vals, fn($v) => $v !== '')) >= 2) $out[] = $vals;
        }
        return $out;
    }

    /** Merge stacked header lines: cells that overlap horizontally become one header. */
    private static function mergeHeader(array $lines): array
    {
        $cols = [];
        foreach ($lines as $line) {
            foreach ($line['cells'] as $c) {
                $placed = false;
                foreach ($cols as &$col) {
                    if ($c['x0'] < $col['x1'] && $c['x1'] > $col['x0']) {
                        $col['t'] .= ' ' . $c['t'];
                        $col['x0'] = min($col['x0'], $c['x0']);
                        $col['x1'] = max($col['x1'], $c['x1']);
                        $placed = true;
                        break;
                    }
                }
                unset($col);
                if (!$placed) $cols[] = $c;
            }
        }
        usort($cols, fn($a, $b) => $a['x0'] <=> $b['x0']);
        foreach ($cols as &$c) $c['t'] = trim(preg_replace('/\s+/', ' ', $c['t']));
        return $cols;
    }

    /** Column whose header overlaps the cell most; otherwise the nearest header by centre. */
    private static function columnFor(array $cell, array $headers): ?int
    {
        $best = null;
        $bestOverlap = 0.0;
        foreach ($headers as $i => $h) {
            $ov = min($cell['x1'], $h['x1']) - max($cell['x0'], $h['x0']);
            if ($ov > $bestOverlap) { $bestOverlap = $ov; $best = $i; }
        }
        if ($best !== null) return $best;
        $cx = ($cell['x0'] + $cell['x1']) / 2;
        $bestD = INF;
        foreach ($headers as $i => $h) {
            $d = abs($cx - ($h['x0'] + $h['x1']) / 2);
            if ($d < $bestD) { $bestD = $d; $best = $i; }
        }
        return $best;
    }

    public static function norm(string $s): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s));
    }
}
