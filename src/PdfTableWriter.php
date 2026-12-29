<?php
declare(strict_types=1);

/**
 * Writes one table to a PDF (A4, header repeated on every page, page numbers).
 * No external libraries: embeds the fonts in src/fonts, which include the ₹ sign.
 * Characters the font doesn't have (e.g. Hindi letters) are written as "?".
 */
class PdfTableWriter
{
    private const MARGIN = 28.0;
    private const PAD = 4.0;

    private array $fonts;
    /** @var array<string, array<int,int>> font key => glyph id => code point */
    private array $used = ['regular' => [], 'bold' => []];

    public function __construct()
    {
        $this->fonts = require __DIR__ . '/fonts/metrics.php';
    }

    /**
     * @param array<int, array{label:string, right:bool}> $cols
     * @param iterable<array<int,string>> $rows
     */
    public function build(string $title, string $subtitle, array $cols, array $rows): string
    {
        $n = count($cols);
        [$pw, $ph] = $n > 6 ? [841.89, 595.28] : [595.28, 841.89];
        $size = $n > 9 ? 7.0 : ($n > 6 ? 7.5 : 8.5);
        $lh = $size * 1.3;
        $avail = $pw - 2 * self::MARGIN;
        $w = $this->columnWidths($cols, $rows, $size, $avail);
        $bottom = self::MARGIN + 16;

        $pages = [];
        $c = '';
        $y = $ph - self::MARGIN;
        $header = function () use (&$c, &$y, $cols, $w, $size, $lh, $avail) {
            $cells = [];
            foreach ($cols as $i => $col) $cells[$i] = $this->wrap($col['label'], $w[$i] - 2 * self::PAD, $size, 'bold');
            $h = max(array_map('count', $cells)) * $lh + 2 * self::PAD;
            $c .= sprintf("0.114 0.306 0.847 rg %.2F %.2F %.2F %.2F re f\n", self::MARGIN, $y - $h, $avail, $h);
            $this->cells($c, $cells, $cols, $w, $y, $size, $lh, 'bold', '1 1 1');
            $y -= $h;
        };

        // title on the first page
        foreach ($this->wrap($title, $avail, 15, 'bold') as $line) {
            $y -= 15;
            $this->text($c, self::MARGIN, $y, $line, 15, 'bold', '0.06 0.09 0.16');
            $y -= 5;
        }
        $y -= 7;
        $this->text($c, self::MARGIN, $y, $subtitle, 9, 'regular', '0.39 0.45 0.55');
        $y -= 10;
        $header();

        $maxLines = (int) floor(($ph - 2 * self::MARGIN - 80) / $lh);
        foreach ($rows as $r => $row) {
            $cells = [];
            foreach ($cols as $i => $_) {
                $lines = $this->wrap((string) ($row[$i] ?? ''), $w[$i] - 2 * self::PAD, $size, 'regular');
                if (count($lines) > $maxLines) { $lines = array_slice($lines, 0, $maxLines - 1); $lines[] = '…'; }
                $cells[$i] = $lines;
            }
            $h = max(array_map('count', $cells)) * $lh + 2 * self::PAD;
            if ($y - $h < $bottom) {
                $pages[] = $c;
                $c = '';
                $y = $ph - self::MARGIN;
                $header();
            }
            if ($r % 2) $c .= sprintf("0.973 0.980 0.988 rg %.2F %.2F %.2F %.2F re f\n", self::MARGIN, $y - $h, $avail, $h);
            $this->cells($c, $cells, $cols, $w, $y, $size, $lh, 'regular', '0.06 0.09 0.16');
            $y -= $h;
            $c .= sprintf("0.886 0.910 0.941 RG 0.5 w %.2F %.2F m %.2F %.2F l S\n", self::MARGIN, $y, self::MARGIN + $avail, $y);
        }
        $pages[] = $c;

        foreach ($pages as $i => &$p) {
            $label = 'Page ' . ($i + 1) . ' of ' . count($pages);
            $this->text($p, $pw - self::MARGIN - $this->width($label, 8, 'regular'), self::MARGIN, $label, 8, 'regular', '0.39 0.45 0.55');
        }
        unset($p);
        return $this->document($pages, $pw, $ph, $title);
    }

    // -------------------------------------------------------------- Layout

    /** Each column gets what its text needs; when that's too wide, wordy columns shrink (and wrap) first. */
    private function columnWidths(array $cols, array $rows, float $size, float $avail): array
    {
        $min = [];
        $nat = [];
        foreach ($cols as $i => $col) {
            $min[$i] = $nat[$i] = 0.0;
            foreach (explode(' ', $col['label']) as $word) $min[$i] = max($min[$i], $this->width($word, $size, 'bold'));
            $nat[$i] = $this->width($col['label'], $size, 'bold');
        }
        foreach ($rows as $row) {
            foreach ($cols as $i => $_) {
                $v = (string) ($row[$i] ?? '');
                if ($v === '') continue;
                $nat[$i] = max($nat[$i], min(260.0, $this->width($v, $size, 'regular')));
                foreach (preg_split('/\s+/u', $v) ?: [] as $word) $min[$i] = max($min[$i], min(90.0, $this->width($word, $size, 'regular')));
            }
        }
        foreach ($cols as $i => $_) {
            $min[$i] += 2 * self::PAD + 1;
            $nat[$i] = max($min[$i], $nat[$i] + 2 * self::PAD + 1);
        }
        $sumMin = array_sum($min);
        $sumNat = array_sum($nat);
        $w = [];
        foreach ($cols as $i => $_) {
            if ($sumNat <= $avail) $w[$i] = $nat[$i] * $avail / $sumNat;
            elseif ($sumMin >= $avail) $w[$i] = $min[$i] * $avail / $sumMin;
            else $w[$i] = $min[$i] + ($nat[$i] - $min[$i]) * ($avail - $sumMin) / ($sumNat - $sumMin);
        }
        return $w;
    }

    /** @return string[] lines that fit the width; words that are too long are split */
    private function wrap(string $s, float $max, float $size, string $font): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($s)) ?: [''] as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para)) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($this->width($try, $size, $font) <= $max) { $line = $try; continue; }
                if ($line !== '') $lines[] = $line;
                $line = '';
                foreach (mb_str_split($word) as $ch) {
                    if ($line !== '' && $this->width($line . $ch, $size, $font) > $max) { $lines[] = $line; $line = ''; }
                    $line .= $ch;
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    private function cells(string &$c, array $cells, array $cols, array $w, float $top, float $size, float $lh, string $font, string $rgb): void
    {
        $x = self::MARGIN;
        foreach ($cells as $i => $lines) {
            foreach ($lines as $k => $line) {
                if ($line === '') continue;
                $tx = $cols[$i]['right'] ? $x + $w[$i] - self::PAD - $this->width($line, $size, $font) : $x + self::PAD;
                $this->text($c, $tx, $top - self::PAD - $size * 0.95 - $k * $lh, $line, $size, $font, $rgb);
            }
            $x += $w[$i];
        }
    }

    // ---------------------------------------------------------------- Text

    /** @return array{0:int,1:int,2:int} glyph id, width, code point */
    private function glyph(string $ch, string $font): array
    {
        $map = $this->fonts[$font]['map'];
        $cp = mb_ord($ch, 'UTF-8') ?: 63;
        if (!isset($map[$cp])) $cp = 63; // "?"
        return [$map[$cp][0], $map[$cp][1], $cp];
    }

    private function width(string $s, float $size, string $font): float
    {
        $map = $this->fonts[$font]['map'];
        $t = 0;
        foreach (mb_str_split($s) as $ch) $t += ($map[mb_ord($ch, 'UTF-8')] ?? $map[63])[1];
        return $t * $size / 1000;
    }

    private function text(string &$c, float $x, float $y, string $s, float $size, string $font, string $rgb): void
    {
        $hex = '';
        foreach (mb_str_split($s) as $ch) {
            [$gid, , $cp] = $this->glyph($ch, $font);
            $this->used[$font][$gid] = $cp;
            $hex .= sprintf('%04X', $gid);
        }
        $c .= sprintf("BT /%s %.2F Tf %s rg %.2F %.2F Td <%s> Tj ET\n", $font === 'bold' ? 'F2' : 'F1', $size, $rgb, $x, $y, $hex);
    }

    // ------------------------------------------------------------ PDF file

    private function document(array $pages, float $pw, float $ph, string $title): string
    {
        // 1 catalog, 2 page tree, 3 info, 4-8 regular font, 9-13 bold font, then page + content pairs
        $obj = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Title <FEFF' . strtoupper(bin2hex(mb_convert_encoding($title, 'UTF-16BE', 'UTF-8'))) . '> /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>',
        ];
        $this->fontObjects($obj, 4, 'regular');
        $this->fontObjects($obj, 9, 'bold');
        $kids = [];
        $id = 14;
        foreach ($pages as $content) {
            $kids[] = "$id 0 R";
            $obj[$id] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 9 0 R >> >> /Contents %d 0 R >>', $pw, $ph, $id + 1);
            $obj[$id + 1] = self::stream($content);
            $id += 2;
        }
        $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($obj);

        $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($obj as $i => $body) {
            $offsets[$i] = strlen($out);
            $out .= "$i 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) $out .= sprintf("%010d 00000 n \n", $o);
        return $out . 'trailer << /Size ' . (count($obj) + 1) . " /Root 1 0 R /Info 3 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    private function fontObjects(array &$obj, int $id, string $key): void
    {
        $f = $this->fonts[$key];
        $used = $this->used[$key];
        ksort($used);
        $name = 'EXPORT+' . $f['name'];
        $w = '';
        $chars = '';
        foreach ($used as $gid => $cp) {
            $w .= $gid . ' [' . $f['map'][$cp][1] . '] ';
            $chars .= sprintf("<%04X> <%04X>\n", $gid, $cp);
        }
        $cmap = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n/CMapName /Adobe-Identity-UCS def /CMapType 2 def\n"
            . "1 begincodespacerange <0000> <FFFF> endcodespacerange\n";
        foreach (array_chunk(array_filter(explode("\n", $chars)), 100) as $chunk) {
            $cmap .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $cmap .= 'endcmap CMapName currentdict /CMap defineresource pop end end';
        $ttf = (string) file_get_contents(__DIR__ . '/fonts/' . $f['file']);

        $obj[$id] = "<< /Type /Font /Subtype /Type0 /BaseFont /$name /Encoding /Identity-H /DescendantFonts [" . ($id + 1) . ' 0 R] /ToUnicode ' . ($id + 4) . ' 0 R >>';
        $obj[$id + 1] = "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /$name /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>"
            . ' /FontDescriptor ' . ($id + 2) . ' 0 R /CIDToGIDMap /Identity /DW 600 /W [' . trim($w) . '] >>';
        $obj[$id + 2] = "<< /Type /FontDescriptor /FontName /$name /Flags 32 /FontBBox [" . implode(' ', $f['bbox']) . "] /ItalicAngle 0 /Ascent {$f['ascent']} /Descent {$f['descent']} /CapHeight 729 /StemV " . ($key === 'bold' ? 140 : 80) . ' /FontFile2 ' . ($id + 3) . ' 0 R >>';
        $obj[$id + 3] = self::stream($ttf, '/Length1 ' . strlen($ttf));
        $obj[$id + 4] = self::stream($cmap);
    }

    private static function stream(string $data, string $extra = ''): string
    {
        $z = (string) gzcompress($data);
        return '<< /Length ' . strlen($z) . ' /Filter /FlateDecode ' . $extra . " >>\nstream\n" . $z . "\nendstream";
    }
}
