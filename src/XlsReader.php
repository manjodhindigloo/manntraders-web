<?php
declare(strict_types=1);

/**
 * Minimal reader for old Excel 97-2003 files (.xls, BIFF8) — values only.
 * No extensions needed. Reads the OLE2 container, then the Workbook stream:
 * shared strings, numbers, RK/MULRK, labels and cached formula results.
 */
class XlsReader
{
    private string $data;
    private int $sectorSize;
    private int $miniSectorSize;
    private array $fat = [];
    private array $miniFat = [];
    private string $miniStream = '';
    private int $miniCutoff = 4096;

    /** @return array<int, array{name:string, hidden:bool, rows:array<int,array<int,string>>}> */
    public static function readSheets(string $path): array
    {
        $r = new self();
        $wb = $r->workbookStream((string) file_get_contents($path));
        return $r->parseWorkbook($wb);
    }

    // ------------------------------------------------------------------ OLE2

    private function u16(string $s, int $o): int { return unpack('v', substr($s, $o, 2))[1]; }
    private function u32(string $s, int $o): int { return unpack('V', substr($s, $o, 4))[1]; }
    private function i32(string $s, int $o): int { $v = $this->u32($s, $o); return $v >= 0x80000000 ? $v - 0x100000000 : $v; }

    private function workbookStream(string $data): string
    {
        if (strlen($data) < 512 || substr($data, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new InvalidArgumentException('This is not an old-style Excel (.xls) file. If it is really .xlsx, rename it to .xlsx.');
        }
        $this->data = $data;
        $this->sectorSize = 1 << $this->u16($data, 0x1E);
        $this->miniSectorSize = 1 << $this->u16($data, 0x20);
        $numFat = $this->u32($data, 0x2C);
        $dirStart = $this->i32($data, 0x30);
        $this->miniCutoff = $this->u32($data, 0x38);
        $miniFatStart = $this->i32($data, 0x3C);
        $difatStart = $this->i32($data, 0x44);
        $numDifat = $this->u32($data, 0x48);

        // FAT sector list: 109 entries in the header + DIFAT chain
        $fatSectors = [];
        for ($i = 0; $i < 109; $i++) {
            $s = $this->i32($data, 0x4C + $i * 4);
            if ($s >= 0) $fatSectors[] = $s;
        }
        $d = $difatStart;
        $per = intdiv($this->sectorSize, 4) - 1;
        for ($k = 0; $k < $numDifat && $d >= 0; $k++) {
            $sec = $this->sector($d);
            for ($i = 0; $i < $per; $i++) {
                $s = $this->i32($sec, $i * 4);
                if ($s >= 0) $fatSectors[] = $s;
            }
            $d = $this->i32($sec, $per * 4);
        }
        $fatSectors = array_slice($fatSectors, 0, max($numFat, 1));
        foreach ($fatSectors as $s) {
            $vals = array_values(unpack('V*', $this->sector($s)));
            foreach ($vals as $v) $this->fat[] = $v >= 0x80000000 ? $v - 0x100000000 : $v;
        }

        // directory
        $dir = $this->chain($dirStart);
        $entries = [];
        for ($o = 0; $o + 128 <= strlen($dir); $o += 128) {
            $nameLen = $this->u16($dir, $o + 64);
            $name = $nameLen > 2 ? mb_convert_encoding(substr($dir, $o, $nameLen - 2), 'UTF-8', 'UTF-16LE') : '';
            $entries[] = [
                'name' => $name, 'type' => ord($dir[$o + 66]),
                'start' => $this->i32($dir, $o + 116), 'size' => $this->u32($dir, $o + 120),
            ];
        }
        $root = $entries[0] ?? null;
        if ($root && $root['start'] >= 0) $this->miniStream = $this->chain($root['start']);
        if ($miniFatStart >= 0) {
            $mf = $this->chain($miniFatStart);
            foreach (array_values(unpack('V*', $mf)) as $v) $this->miniFat[] = $v >= 0x80000000 ? $v - 0x100000000 : $v;
        }
        foreach ($entries as $e) {
            if ($e['type'] === 2 && in_array($e['name'], ['Workbook', 'Book'], true)) {
                $s = $e['size'] < $this->miniCutoff ? $this->miniChain($e['start']) : $this->chain($e['start']);
                return substr($s, 0, $e['size']);
            }
        }
        throw new InvalidArgumentException('No workbook found inside this .xls file.');
    }

    private function sector(int $n): string
    {
        return substr($this->data, ($n + 1) * $this->sectorSize, $this->sectorSize);
    }

    private function chain(int $start): string
    {
        $out = '';
        $seen = [];
        for ($s = $start; $s >= 0 && !isset($seen[$s]) && isset($this->fat[$s]); $s = $this->fat[$s]) {
            $seen[$s] = true;
            $out .= $this->sector($s);
        }
        return $out;
    }

    private function miniChain(int $start): string
    {
        $out = '';
        $seen = [];
        for ($s = $start; $s >= 0 && !isset($seen[$s]) && isset($this->miniFat[$s]); $s = $this->miniFat[$s]) {
            $seen[$s] = true;
            $out .= substr($this->miniStream, $s * $this->miniSectorSize, $this->miniSectorSize);
        }
        return $out;
    }

    // ------------------------------------------------------------------ BIFF

    /** Records as [type, data] with CONTINUE data kept as separate segments. */
    private function records(string $wb): array
    {
        $out = [];
        $len = strlen($wb);
        for ($o = 0; $o + 4 <= $len;) {
            $type = $this->u16($wb, $o);
            $size = $this->u16($wb, $o + 2);
            $body = substr($wb, $o + 4, $size);
            if ($type === 0x003C && $out) {
                $out[count($out) - 1]['cont'][] = $body;
            } else {
                $out[] = ['type' => $type, 'pos' => $o, 'data' => $body, 'cont' => []];
            }
            $o += 4 + $size;
        }
        return $out;
    }

    private function parseWorkbook(string $wb): array
    {
        $recs = $this->records($wb);
        $sheets = [];
        $sst = [];
        $codepage = 'Windows-1252';
        foreach ($recs as $r) {
            if ($r['type'] === 0x0085) { // BOUNDSHEET
                $d = $r['data'];
                $pos = $this->u32($d, 0);
                $hidden = (ord($d[4]) & 0x03) !== 0;
                $kind = ord($d[5]);
                [$name] = $this->shortString($d, 6);
                if ($kind === 0) $sheets[] = ['name' => $name, 'hidden' => $hidden, 'pos' => $pos];
            } elseif ($r['type'] === 0x00FC) { // SST
                $sst = $this->parseSst($r['data'], $r['cont']);
            } elseif ($r['type'] === 0x0042) { // CODEPAGE
                $cp = $this->u16($r['data'], 0);
                if ($cp === 1200) $codepage = 'UTF-16LE';
            }
        }
        $byPos = [];
        foreach ($recs as $i => $r) $byPos[$r['pos']] = $i;

        $out = [];
        foreach ($sheets as $sh) {
            $i = $byPos[$sh['pos']] ?? null;
            if ($i === null) continue;
            $cells = [];
            $pendingFormula = null;
            for ($k = $i + 1, $n = count($recs); $k < $n; $k++) {
                $r = $recs[$k];
                $t = $r['type'];
                $d = $r['data'];
                if ($t === 0x000A) break; // EOF
                switch ($t) {
                    case 0x00FD: // LABELSST
                        $cells[$this->u16($d, 0)][$this->u16($d, 2)] = $sst[$this->u32($d, 6)] ?? '';
                        break;
                    case 0x0203: // NUMBER
                        $cells[$this->u16($d, 0)][$this->u16($d, 2)] = self::num(unpack('e', substr($d, 6, 8))[1]);
                        break;
                    case 0x027E: // RK
                        $cells[$this->u16($d, 0)][$this->u16($d, 2)] = self::num($this->rk($this->u32($d, 6)));
                        break;
                    case 0x00BD: // MULRK
                        $row = $this->u16($d, 0);
                        $col = $this->u16($d, 2);
                        $cnt = intdiv(strlen($d) - 6, 6);
                        for ($j = 0; $j < $cnt; $j++) {
                            $cells[$row][$col + $j] = self::num($this->rk($this->u32($d, 4 + $j * 6 + 2)));
                        }
                        break;
                    case 0x0204: // LABEL (BIFF8: XLUnicodeString)
                        [$s] = $this->longString($d, 6, $r['cont']);
                        $cells[$this->u16($d, 0)][$this->u16($d, 2)] = $s;
                        break;
                    case 0x0205: // BOOLERR
                        $cells[$this->u16($d, 0)][$this->u16($d, 2)] = ord($d[7]) === 0 ? (ord($d[6]) ? 'TRUE' : 'FALSE') : '';
                        break;
                    case 0x0006: // FORMULA: cached result
                        $row = $this->u16($d, 0);
                        $col = $this->u16($d, 2);
                        $res = substr($d, 6, 8);
                        if (substr($res, 6, 2) === "\xFF\xFF") {
                            $kind = ord($res[0]);
                            if ($kind === 0) { $pendingFormula = [$row, $col]; break; }      // string follows in STRING
                            $cells[$row][$col] = $kind === 1 ? (ord($res[2]) ? 'TRUE' : 'FALSE') : '';
                        } else {
                            $cells[$row][$col] = self::num(unpack('e', $res)[1]);
                        }
                        break;
                    case 0x0207: // STRING (result of the previous formula)
                        if ($pendingFormula) {
                            [$s] = $this->longString($d, 0, $r['cont']);
                            $cells[$pendingFormula[0]][$pendingFormula[1]] = $s;
                            $pendingFormula = null;
                        }
                        break;
                }
            }
            ksort($cells);
            $rows = [];
            foreach ($cells as $rowIdx => $cols) {
                while (count($rows) < $rowIdx) $rows[] = [];
                $max = max(array_keys($cols));
                $line = array_fill(0, $max + 1, '');
                foreach ($cols as $c => $v) $line[$c] = trim((string) $v);
                $rows[] = $line;
            }
            $out[] = ['name' => $sh['name'], 'hidden' => $sh['hidden'], 'rows' => $rows];
        }
        return $out;
    }

    private static function num(float $f): string
    {
        return SheetReader::normalizeNumber(sprintf('%.10F', $f));
    }

    private function rk(int $v): float
    {
        $div100 = $v & 1;
        if ($v & 2) {
            $n = $v >> 2;
            if ($n & 0x20000000) $n -= 0x40000000; // sign-extend 30 bits
            $f = (float) $n;
        } else {
            $f = unpack('e', pack('V2', 0, $v & 0xFFFFFFFC))[1];
        }
        return $div100 ? $f / 100 : $f;
    }

    private function decodeChars(string $raw, bool $high): string
    {
        return $high ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
    }

    /** ShortXLUnicodeString (cch:1 byte) */
    private function shortString(string $d, int $o): array
    {
        $cch = ord($d[$o]);
        $high = (ord($d[$o + 1]) & 1) === 1;
        $bytes = $high ? $cch * 2 : $cch;
        return [$this->decodeChars(substr($d, $o + 2, $bytes), $high), $o + 2 + $bytes];
    }

    /** XLUnicodeString (cch:2 bytes) inside one record, joined with its CONTINUE data. */
    private function longString(string $d, int $o, array $cont): array
    {
        $cch = $this->u16($d, $o);
        $flags = ord($d[$o + 2]);
        $high = ($flags & 1) === 1;
        $p = $o + 3;
        $rich = ($flags & 8) ? $this->u16($d, $p) : 0;
        if ($flags & 8) $p += 2;
        if ($flags & 4) $p += 4;
        $bytes = $high ? $cch * 2 : $cch;
        $raw = substr($d, $p, $bytes);
        if (strlen($raw) < $bytes && $cont) {
            // continued: each CONTINUE starts with a fresh high-byte flag
            $need = $cch - ($high ? intdiv(strlen($raw), 2) : strlen($raw));
            $text = $this->decodeChars($raw, $high);
            foreach ($cont as $c) {
                if ($need <= 0) break;
                $h = (ord($c[0]) & 1) === 1;
                $take = min($need, $h ? intdiv(strlen($c) - 1, 2) : strlen($c) - 1);
                $text .= $this->decodeChars(substr($c, 1, $h ? $take * 2 : $take), $h);
                $need -= $take;
            }
            return [$text, 0];
        }
        return [$this->decodeChars($raw, $high), $p + $bytes + $rich * 4];
    }

    /** Shared string table, handling strings split across CONTINUE records. */
    private function parseSst(string $first, array $cont): array
    {
        $segs = array_merge([$first], $cont);
        $seg = 0;
        $pos = 8; // skip cstTotal, cstUnique
        $total = $this->u32($first, 4);
        $out = [];
        $read = function (int $n) use (&$segs, &$seg, &$pos): string {
            $s = '';
            while ($n > 0 && $seg < count($segs)) {
                $avail = strlen($segs[$seg]) - $pos;
                if ($avail <= 0) { $seg++; $pos = 0; continue; }
                $take = min($n, $avail);
                $s .= substr($segs[$seg], $pos, $take);
                $pos += $take;
                $n -= $take;
            }
            return $s;
        };
        for ($i = 0; $i < $total && $seg < count($segs); $i++) {
            if ($pos >= strlen($segs[$seg])) { $seg++; $pos = 0; if ($seg >= count($segs)) break; }
            $hdr = $read(3);
            if (strlen($hdr) < 3) break;
            $cch = unpack('v', substr($hdr, 0, 2))[1];
            $flags = ord($hdr[2]);
            $high = ($flags & 1) === 1;
            $runs = ($flags & 8) ? unpack('v', $read(2))[1] : 0;
            $ext = ($flags & 4) ? unpack('V', $read(4))[1] : 0;
            $text = '';
            $left = $cch;
            while ($left > 0 && $seg < count($segs)) {
                $avail = strlen($segs[$seg]) - $pos;
                if ($avail <= 0) {
                    // string continues in next CONTINUE record: new flags byte
                    $seg++; $pos = 0;
                    if ($seg >= count($segs)) break;
                    $high = (ord($segs[$seg][0]) & 1) === 1;
                    $pos = 1;
                    continue;
                }
                $charsHere = $high ? intdiv($avail, 2) : $avail;
                $take = min($left, $charsHere);
                $bytes = $high ? $take * 2 : $take;
                $text .= $this->decodeChars(substr($segs[$seg], $pos, $bytes), $high);
                $pos += $bytes;
                $left -= $take;
            }
            $read($runs * 4 + $ext); // skip formatting runs and phonetic data
            $out[] = $text;
        }
        return $out;
    }
}
