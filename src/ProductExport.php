<?php
declare(strict_types=1);

/** What goes into the "Export file" page's PDF / Excel files. Never writes to Firebase. */
class ProductExport
{
    /** field => [heading, is a price, ticked at first] — the unticked ones are private to the store.
     *  This order is used on the page and in the files; prices come early so Edit is visible without scrolling. */
    public const COLUMNS = [
        'modelNumber'    => ['Model number', false, true],
        'name'           => ['Product name', false, true],
        'brand'          => ['Brand', false, true],
        'category'       => ['Category', false, true],
        'sellingPrice'   => ['Selling price', true, true],
        'discount'       => ['Discount', true, true],
        'finalPrice'     => ['Final price', true, true],
        'warrantyPeriod' => ['Warranty', false, true],
        'description'    => ['Description', false, true],
        'purchaseDate'   => ['Purchase date', false, false],
        'purchasePrice'  => ['Purchase price', true, false],
        'remarks'        => ['Remarks', false, false],
    ];
    public const ALL = '__all';

    /** Category key => ['name' => …, 'n' => count], A–Z. */
    public static function categories(array $products): array
    {
        $out = [];
        foreach ($products as $p) {
            if ($p['category'] === '') continue;
            $k = Store::categoryKey($p['category']);
            $out[$k] = ['name' => Store::canonCategory($p['category']), 'n' => ($out[$k]['n'] ?? 0) + 1];
        }
        uasort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** Products of one category (or all), with clean prices, ordered by category, brand and name. */
    public static function rows(array $products, string $category): array
    {
        $rows = [];
        foreach ($products as $p) {
            if ($category !== self::ALL && Store::categoryKey($p['category']) !== $category) continue;
            $r = ['id' => (string) $p['id']];
            foreach (self::COLUMNS as $f => [, $isPrice]) $r[$f] = $isPrice ? ProductImport::cleanPrice($p[$f]) : $p[$f];
            $r['category'] = Store::canonCategory($p['category']);
            if ($r['finalPrice'] === '') $r['finalPrice'] = $r['sellingPrice'];
            $rows[] = $r;
        }
        usort($rows, fn($a, $b) => strcasecmp($a['category'], $b['category']) ?: strcasecmp($a['brand'], $b['brand'])
            ?: strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    /** Fingerprint of the list the admin is looking at, to notice products that changed before exporting. */
    public static function signature(array $rows): string
    {
        return sha1((string) json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Prices typed on the page: JSON {"productId": "12345"}.
     * @return array<string,string>|null  null when a price isn't valid
     */
    public static function parsePrices(string $json): ?array
    {
        $in = json_decode($json === '' ? '{}' : $json, true);
        if (!is_array($in)) return null;
        $out = [];
        foreach ($in as $id => $v) {
            $v = is_scalar($v) ? ProductImport::cleanPrice((string) $v) : '';
            if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v) || (float) $v <= 0) return null;
            $out[(string) $id] = $v;
        }
        return $out;
    }

    /** Puts the typed selling prices into the rows; final price = new selling price − discount. */
    public static function withPrices(array $rows, array $prices): array
    {
        foreach ($rows as &$r) {
            if (!isset($prices[$r['id']])) continue;
            $r['sellingPrice'] = $prices[$r['id']];
            $r['finalPrice'] = ProductImport::computeFinalPrice($r['sellingPrice'], $r['discount']);
        }
        unset($r);
        return $rows;
    }

    public static function xlsx(string $sheet, array $rows, array $cols): string
    {
        return XlsxWriter::build($sheet, array_map(fn($c) => self::COLUMNS[$c][0], $cols), array_map(
            fn($r) => array_map(fn($c) => self::COLUMNS[$c][1] && is_numeric($r[$c]) ? (float) $r[$c] : (string) $r[$c], $cols), $rows));
    }

    public static function pdf(string $title, string $subtitle, array $rows, array $cols): string
    {
        return (new PdfTableWriter())->build($title, $subtitle,
            array_map(fn($c) => ['label' => self::COLUMNS[$c][0], 'right' => self::COLUMNS[$c][1]], $cols),
            array_map(fn($r) => array_map(fn($c) => self::COLUMNS[$c][1] ? Store::money((string) $r[$c]) : (string) $r[$c], $cols), $rows));
    }
}
