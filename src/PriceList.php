<?php
declare(strict_types=1);

/**
 * Brand price-list updates: per-admin brand profiles (column maps), reading
 * PDF/Excel/CSV price lists into a table, and working out what will change.
 */
class PriceList
{
    /** Fields a profile can fill from a price-list column. */
    public const FIELDS = [
        'modelNumber'    => ['Model number', true],
        'name'           => ['Product name', true],
        'purchasePrice'  => ['Purchase price', true],
        'sellingPrice'   => ['Selling price printed in the list (optional — e.g. Customer Pays)', false],
        'category'       => ['Category', false],
        'description'    => ['Description', false],
        'warrantyPeriod' => ['Warranty period', false],
        'remarks'        => ['Remarks', false],
        '_basic'         => ['Price before GST (only to check the list was read correctly)', false],
        '_margin'        => ['Dealer margin (only to check: selling price − margin = purchase price)', false],
    ];

    /** Virtual column holding the group heading a row sits under (e.g. "Cook Tops - Glass Top"). */
    public const GROUP_COLUMN = '(Group heading)';

    /** Ready-made profiles offered on the Price lists page. */
    public static function presets(): array
    {
        return ['sunflame' => self::sunflamePreset(), 'glen' => self::glenPreset()];
    }

    /** Glen: no code column — the full product name is the model number; category from group headings. */
    public static function glenPreset(): array
    {
        return [
            'brand'    => 'Glen',
            'detect'   => 'GLEN',
            'map'      => [
                'modelNumber'   => 'Product',
                'name'          => 'Product',
                'purchasePrice' => 'Dealer Cost',
                'sellingPrice'  => 'Customer Pays',
                'category'      => self::GROUP_COLUMN,
                '_margin'       => 'Dealer Margin',
            ],
            'titleCase'   => false,
            'rounding'    => 10,
            'markup'      => 30,
            'sellingMode' => 'markup',
            'headers'     => ['Product', 'MRP NEW', 'Customer Offer', 'Offer %', 'Customer Pays', 'Dealer Margin', 'Margin %', 'Dealer Cost', self::GROUP_COLUMN],
        ];
    }

    /** Built-in starting point for Sunflame, as agreed. */
    public static function sunflamePreset(): array
    {
        return [
            'brand'    => 'Sunflame',
            'detect'   => 'SUNFLAME',
            'map'      => [
                'modelNumber'   => 'SAP CODE',
                'name'          => 'MATERIAL DESCRIPTION',
                'purchasePrice' => 'RETAILER PRICE WITH GST',
                'category'      => 'SUB CATEGORY',
                '_basic'        => 'RETAILER BASIC',
            ],
            'titleCase' => true,
            'rounding'  => 10,
            'markup'    => 30,
            'headers'   => ['S.NO', 'CATEGORY', 'SUB CATEGORY', 'SERIES', 'SAP CODE', 'MATERIAL DESCRIPTION', 'MRP', 'RETAILER BASIC', 'RETAILER PRICE WITH GST'],
        ];
    }

    // ================================================================ Tables

    /** Reads a price list into ['headers'=>[], 'rows'=>[[...]], 'text'=>string]. */
    public static function readTable(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            $t = PdfTable::read($path);
            return ['headers' => $t['headers'], 'rows' => $t['rows'], 'text' => $t['text']];
        }
        $sheet = SheetReader::read($path, $name); // xlsx / csv
        $rows = $sheet['rows'];
        // header = first row with at least 3 text cells
        $hi = null;
        foreach ($rows as $i => $r) {
            $text = array_filter($r, fn($c) => $c !== '' && !is_numeric(str_replace([',', '₹', ' '], '', $c)));
            if (count($text) >= 3) { $hi = $i; break; }
        }
        if ($hi === null) throw new InvalidArgumentException('Could not find the column headings in this file.');
        $headers = array_map(fn($h) => trim((string) $h), $rows[$hi]);
        // blank headings (e.g. Glen's unlabeled % columns) get a name so they can be told apart
        foreach ($headers as $c => $h) if ($h === '') $headers[$c] = 'Column ' . ($c + 1);
        $out = [];
        $all = implode(' ', array_map(fn($r) => implode(' ', $r), array_slice($rows, 0, $hi + 1)));
        $group = '';
        $groups = 0;
        foreach (array_slice($rows, $hi + 1) as $r) {
            $vals = [];
            foreach ($headers as $c => $_) $vals[] = trim((string) ($r[$c] ?? ''));
            $filled = array_values(array_filter($vals, fn($v) => $v !== ''));
            // a row with a single text cell is a group heading ("Cook Tops - Glass Top", "Island Hoods")
            if (count($filled) === 1 && !is_numeric(str_replace([',', '₹', ' '], '', $filled[0]))) {
                $group = $filled[0];
                $groups++;
                continue;
            }
            if (count($filled) >= 2) { $vals[] = $group; $out[] = $vals; }
        }
        if ($groups > 0) {
            $headers[] = self::GROUP_COLUMN;
        } else {
            foreach ($out as &$o) array_pop($o);
            unset($o);
        }
        return ['headers' => $headers, 'rows' => $out, 'text' => $all . ' ' . $name];
    }

    public static function effectiveDate(string $text): string
    {
        if (preg_match('/(?:effective|w\.?\s*e\.?\s*f\.?)\s*(?:from|date)?\s*[:\-]?\s*(\d{1,2})\s*[,.\-\/ ]\s*([A-Za-z]+|\d{1,2})\s*[,.\-\/ ]\s*(\d{4})/i', $text, $m)) {
            $mon = is_numeric($m[2]) ? (int) $m[2] : (int) date('n', strtotime('1 ' . $m[2] . ' 2000'));
            if ($mon >= 1 && $mon <= 12) return sprintf('%02d-%02d-%04d', (int) $m[1], $mon, (int) $m[3]);
        }
        return '';
    }

    // ============================================================== Profiles

    private static function dir(): string
    {
        return dirname(__DIR__) . '/data/profiles';
    }

    private static function file(string $uid): string
    {
        return self::dir() . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $uid) . '.json';
    }

    public static function storageOk(): bool
    {
        $d = self::dir();
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return is_dir($d) && is_writable($d);
    }

    /** @return array<string, array> id => profile */
    public static function profiles(string $uid): array
    {
        $f = self::file($uid);
        if (!is_file($f)) return [];
        $data = json_decode((string) file_get_contents($f), true);
        $list = is_array($data['profiles'] ?? null) ? $data['profiles'] : [];
        uasort($list, fn($a, $b) => strcasecmp($a['brand'], $b['brand']));
        return $list;
    }

    public static function profile(string $uid, string $id): ?array
    {
        return self::profiles($uid)[$id] ?? null;
    }

    public static function saveProfile(string $uid, array $p): string
    {
        if (!self::storageOk()) {
            throw new RuntimeException('The data/profiles folder is not writable. Make it writable by PHP on your server.');
        }
        $all = self::profiles($uid);
        $id = $p['id'] ?? '';
        if ($id === '' || !isset($all[$id])) $id = substr(bin2hex(random_bytes(8)), 0, 12);
        $p['id'] = $id;
        $p['updatedAt'] = date('c');
        $all[$id] = $p;
        $f = self::file($uid);
        file_put_contents($f . '.tmp', json_encode(['profiles' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($f . '.tmp', $f);
        return $id;
    }

    public static function deleteProfile(string $uid, string $id): void
    {
        $all = self::profiles($uid);
        unset($all[$id]);
        $f = self::file($uid);
        file_put_contents($f . '.tmp', json_encode(['profiles' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($f . '.tmp', $f);
    }

    /** Index of each mapped column in this table, or list of missing headings. */
    public static function resolveColumns(array $profile, array $headers): array
    {
        $idx = [];
        foreach ($headers as $i => $h) $idx[PdfTable::norm($h)] = $i;
        $cols = [];
        $missing = [];
        foreach ($profile['map'] as $field => $header) {
            if ($header === '' || $header === null) continue;
            $k = PdfTable::norm($header);
            if (isset($idx[$k])) $cols[$field] = $idx[$k];
            else $missing[] = $header;
        }
        return [$cols, $missing];
    }

    /** Best profile for a file: brand keyword in the text + all its columns present. */
    public static function detect(array $profiles, array $table): ?string
    {
        $text = strtoupper($table['text'] . ' ' . implode(' ', $table['headers']));
        $best = null;
        $bestScore = 0;
        foreach ($profiles as $id => $p) {
            [$cols, $missing] = self::resolveColumns($p, $table['headers']);
            if ($missing || !isset($cols['modelNumber'], $cols['purchasePrice'])) continue;
            $score = count($cols);
            $kw = trim(strtoupper((string) ($p['detect'] ?? '')));
            if ($kw !== '') {
                if (!str_contains($text, $kw)) continue;
                $score += 10;
            }
            if ($score > $bestScore) { $bestScore = $score; $best = $id; }
        }
        return $best;
    }

    // ================================================================ Values

    /** "BUILT IN HOB" -> "Built In Hob"; keeps short codes like SS, LPG, OTG upper-case. */
    public static function titleCase(string $s): string
    {
        $keep = ['OTG', 'OFR', 'LED', 'TV', 'AC', 'RO', 'UV', 'LPG', 'PTC', 'SS', 'CT', 'BLDC', 'DX', 'LK', 'SK', 'HD', 'UHD', 'QLED', 'OLED', 'IFB', 'BLDC'];
        $s = trim(preg_replace('/\s+/', ' ', $s));
        return preg_replace_callback('/[A-Za-z][A-Za-z\']*/', function ($m) use ($keep) {
            $w = $m[0];
            $up = strtoupper($w);
            if (in_array($up, $keep, true)) return $up;
            if (strlen($w) <= 3 && !preg_match('/[AEIOUY]/i', $w)) return $up; // e.g. "CT", "PTC"
            return ucfirst(strtolower($w));
        }, $s);
    }

    /**
     * Category for a product: the profile's rename table first
     * (e.g. "STORAGE" -> "Geyser / Water Heater"), otherwise normal case,
     * re-using the store's existing spelling when it only differs in case/spaces.
     */
    public static function category(array $profile, string $raw, array $catSpelling = []): string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        $map = $profile['categoryMap'] ?? [];
        $k = PdfTable::norm($raw);
        if (isset($map[$k]['to']) && trim($map[$k]['to']) !== '') return trim($map[$k]['to']);
        $c = !empty($profile['titleCase']) ? self::titleCase($raw) : $raw;
        $ck = strtolower(preg_replace('/[^a-z0-9]/i', '', $c));
        return $catSpelling[$ck] ?? $c;
    }

    public static function roundUp(float $v, int $step): float
    {
        if ($step <= 1) return round($v, 2);
        return ceil(round($v, 4) / $step) * $step;
    }

    private static function fmt(float $v): string
    {
        return $v == floor($v) ? (string) (int) $v : number_format($v, 2, '.', '');
    }

    /**
     * Works out the update for one price list.
     * @param array $products  existing store products (Store::products())
     */
    public static function plan(array $profile, array $table, float $markup, array $products, string $mode = 'markup'): array
    {
        [$cols, $missing] = self::resolveColumns($profile, $table['headers']);
        $res = [
            'missingColumns' => $missing, 'new' => [], 'changed' => [], 'same' => [], 'notInList' => [],
            'errors' => [], 'gst' => [], 'dupes' => [], 'locked' => [], 'rows' => count($table['rows']),
        ];
        if ($missing) return $res;
        $useColumn = $mode === 'column' && isset($cols['sellingPrice']);
        $res['mode'] = $useColumn ? 'column' : 'markup';

        $step = (int) ($profile['rounding'] ?? 10);
        $brand = trim((string) $profile['brand']);

        // existing products by normalized model / id
        $byKey = [];
        $catSpelling = [];
        foreach ($products as $id => $p) {
            // a model can exist more than once in a store: remember every copy
            $k = ProductImport::normalizeDocId($p['modelNumber'] !== '' ? $p['modelNumber'] : (string) $id);
            $byKey[$k][(string) $id] = true;
            $byKey[ProductImport::normalizeDocId((string) $id)][(string) $id] = true;
            if ($p['category'] !== '') $catSpelling[strtolower(preg_replace('/[^a-z0-9]/i', '', $p['category']))] = $p['category'];
        }

        $seen = [];
        $get = fn(array $r, string $f) => isset($cols[$f]) ? trim((string) ($r[$cols[$f]] ?? '')) : '';
        foreach ($table['rows'] as $n => $r) {
            $model = $get($r, 'modelNumber');
            $name = $get($r, 'name');
            $buy = ProductImport::cleanPrice($get($r, 'purchasePrice'));
            if ($model === '' && $name === '' && $buy === '') continue;
            if ($model === '' || !is_numeric($buy) || (float) $buy <= 0) {
                $res['errors'][] = ['row' => $n + 1, 'model' => $model, 'name' => $name, 'msg' => $model === '' ? 'No model number' : 'Purchase price "' . $get($r, 'purchasePrice') . '" is not a number'];
                continue;
            }
            $key = ProductImport::normalizeDocId($model);
            if (isset($seen[$key])) { $res['dupes'][] = ['model' => $model, 'name' => $name]; continue; }
            $seen[$key] = true;

            // GST sanity check (with-GST ÷ basic must look like a GST rate)
            if (isset($cols['_basic'])) {
                $basic = (float) ProductImport::cleanPrice($get($r, '_basic'));
                $ratio = $basic > 0 ? (float) $buy / $basic : 0;
                if ($ratio < 0.999 || $ratio > 1.30) {
                    $res['gst'][] = ['model' => $model, 'name' => $name, 'why' => 'basic ' . $get($r, '_basic') . ', with GST ' . $buy];
                    continue;
                }
            }
            $listSell = isset($cols['sellingPrice']) ? ProductImport::cleanPrice($get($r, 'sellingPrice')) : '';
            // margin check: printed selling price − margin = purchase price (₹1 rounding allowed)
            if (isset($cols['_margin'], $cols['sellingPrice'])) {
                $mar = ProductImport::cleanPrice($get($r, '_margin'));
                if (!is_numeric($listSell) || !is_numeric($mar) || abs((float) $listSell - (float) $mar - (float) $buy) > 1.01) {
                    $res['gst'][] = ['model' => $model, 'name' => $name, 'why' => 'selling ' . $listSell . ' − margin ' . $mar . ' ≠ purchase ' . $buy];
                    continue;
                }
            }
            if ($useColumn && (!is_numeric($listSell) || (float) $listSell <= 0)) {
                $res['errors'][] = ['row' => $n + 1, 'model' => $model, 'name' => $name, 'msg' => 'Selling price "' . $get($r, 'sellingPrice') . '" is not a number'];
                continue;
            }

            $category = self::category($profile, $get($r, 'category'), $catSpelling);

            $buyF = (float) $buy;
            $sell = $useColumn ? (float) $listSell : self::roundUp($buyF * (1 + $markup / 100), $step);
            $item = [
                'key' => $key, 'modelNumber' => mb_strtoupper($model), 'name' => $name !== '' ? $name : $model,
                'brand' => $brand, 'category' => $category,
                'description' => $get($r, 'description'), 'warrantyPeriod' => $get($r, 'warrantyPeriod'), 'remarks' => $get($r, 'remarks'),
                'purchasePrice' => self::fmt($buyF), 'sellingPrice' => self::fmt($sell),
            ];

            $hits = array_keys($byKey[$key] ?? []);
            if (!$hits) {
                $item['discount'] = '0';
                $item['finalPrice'] = self::fmt($sell);
                $res['new'][] = $item;
                continue;
            }
            foreach ($hits as $hit) {
                $ex = $products[$hit];
                $disc = (float) (is_numeric(ProductImport::cleanPrice($ex['discount'])) ? ProductImport::cleanPrice($ex['discount']) : 0);
                $one = $item;
                $one['id'] = (string) $hit;
                $one['oldPurchase'] = ProductImport::cleanPrice($ex['purchasePrice']);
                $one['oldSelling'] = ProductImport::cleanPrice($ex['sellingPrice']);
                $one['oldName'] = $ex['name'];
                $one['finalPrice'] = self::fmt(max(0, $sell - $disc));
                $same = abs((float) $one['oldPurchase'] - $buyF) < 0.005 && abs((float) $one['oldSelling'] - $sell) < 0.005;
                if ($same) { $res['same'][] = $one; continue; }
                if ($ex['createdAt'] === '') { $res['locked'][] = $one; continue; } // rules need createdAt to update
                $res['changed'][] = $one;
            }
        }

        // store products of this brand that are not in the list (shown only, never touched)
        foreach ($products as $id => $p) {
            if (strcasecmp(trim($p['brand']), $brand) !== 0) continue;
            $k = ProductImport::normalizeDocId($p['modelNumber'] !== '' ? $p['modelNumber'] : (string) $id);
            if (!isset($seen[$k]) && !isset($seen[ProductImport::normalizeDocId((string) $id)])) {
                $res['notInList'][] = $p;
            }
        }
        return $res;
    }
}
