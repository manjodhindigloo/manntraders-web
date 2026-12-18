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
    /** Virtual column with the sheet a row came from (workbooks with several sheets). */
    /** In a name pattern, {Model number} is the cleaned model number (after "remove words"). */
    public const MODEL_TOKEN = 'Model number';

    /** Category tick-box label for rows without a category. */
    public const NO_CATEGORY = '(no category)';

    /**
     * Ready-made "contains" category rules for Glen's group headings (first match wins):
     * "Built-in-Hobs Induction", "Hob Top Induction", "Induction Cooker" → Induction;
     * "Built-in-Ovens" → Oven; "Hob Tops with DB Burners", "Hobs with Double Ring Forged Brass Burners",
     * "Cook Tops - Glass Top" … → Gas Stove; chimneys and hoods → Kitchen Chimney.
     */
    public const GLEN_CATEGORY_RULES = [
        ['contains' => 'Chimney', 'to' => 'Kitchen Chimney'],
        ['contains' => 'Hood', 'to' => 'Kitchen Chimney'],
        ['contains' => 'Cook Top', 'to' => 'Gas Stove'],
        ['contains' => 'Induction', 'to' => 'Induction Cooktop'],
        ['contains' => 'Hob', 'to' => 'Built In Hob'],
        ['contains' => 'Oven Toaster', 'to' => 'OTG (Oven Toaster Griller)'],
        ['contains' => 'Oven', 'to' => 'Microwave Oven'],
    ];

    /** Second version of the ready-made Glen rules (replaced the same way). */
    private const GLEN_CATEGORY_RULES_V2 = [
        ['contains' => 'Induction',     'to' => 'Induction'],
        ['contains' => 'Built-in-Oven', 'to' => 'Oven'],
        ['contains' => 'Hob',           'to' => 'Gas Stove'],
        ['contains' => 'Cook Top',      'to' => 'Gas Stove'],
        ['contains' => 'Chimney',       'to' => 'Kitchen Chimney'],
        ['contains' => 'Hood',          'to' => 'Kitchen Chimney'],
    ];

    /** Category value meaning "decide from each product's name" (groups with mixed products). */
    public const BY_NAME = '(by product name)';

    /**
     * Glen group heading → category, from "Category Mapping – Punjab Dealer List (Sept 2026)".
     * These exact names come before the "contains" rules (which only catch headings Glen adds later).
     */
    public const GLEN_GROUPS = [
        ['Cooking Ranges - Indian', 'Cooking Range'],
        ['Built-in-Ovens', 'Microwave Oven'],
        ['Built-in-Hobs Induction', 'Built In Hob'],
        ['Hob Top Induction', 'Induction Cooktop'],
        ['Hobs with Double Ring Italian Burners', 'Built In Hob'],
        ['Hobs in Stainless Steel', 'Built In Hob'],
        ['Hobs with Double Ring Forged Brass Burners', 'Built In Hob'],
        ['Hob Tops with DB Burners', 'Built In Hob'],
        ['Free Standing Hob', 'Gas Stove'],
        ['Hobs with FFD', 'Built In Hob'],
        ['Hobs with Total Brass Burners', 'Built In Hob'],
        ['Hobs with Total Brass Burners FFD', 'Built In Hob'],
        ['Hobs with Total Brass Burners Brushed Glass Metal Ring Around', 'Built In Hob'],
        ['Hobs with Total Brass Burners Brushed Glass Metal Ring Around FFD', 'Built In Hob'],
        ['Hobs in SS with DF Burners', 'Built In Hob'],
        ['Hob Tops with DF Burners', 'Built In Hob'],
        ['Hob Tops with DF Total Brass Burners with Glossy Glass', 'Built In Hob'],
        ['Hob Tops with DF Total Brass Burners with Matt Glass', 'Built In Hob'],
        ['Hobs with Total Brass Burners Brushed Glass', 'Built In Hob'],
        ['Easy Clean Chimneys', 'Kitchen Chimney'],
        ['Island Hoods', 'Kitchen Chimney'],
        ['Auto Clean Chimneys', 'Kitchen Chimney'],
        ['Under Cabinet Auto Clean Chimneys', 'Kitchen Chimney'],
        ['Auto Clean Chimneys with BLDC Motor', 'Kitchen Chimney'],
        ['Portable Chimney', 'Kitchen Chimney'],
        ['Cook Tops', 'Gas Stove'],
        ['Cook Tops - Glass Top', 'Gas Stove'],
        ['Cook Tops - Glass Crown Pan Supports 5 year Glass Warranty', 'Gas Stove'],
        ['Cook Tops - Glass Square', 'Gas Stove'],
        ['Cook Tops - Ultra Slim', 'Gas Stove'],
        ['Cook Tops - Matte Glass', 'Gas Stove'],
        ['Cook Tops Stainless Steel', 'Gas Stove'],
        ['Cook Tops - Glass Top Junior', 'Gas Stove'],
        ['Cook Tops - Top Knob Glass', 'Gas Stove'],
        ['Hobtops & Built-in-Hobs', 'Built In Hob'],
        ['Cook Tops - ONLINE for Trade', 'Gas Stove'],
        ['Cooker Hoods', 'Kitchen Chimney'],
        ['Chimney Hoods', 'Kitchen Chimney'],
        ['Online Rates only for Trade', '(by product name)'],
        ['Toasters', 'Sandwich Maker'],
        ['Air Fryer', 'Air Fryer'],
        ['Steam Cooker', 'Electric Pressure Cooker'],
        ['Induction Cooker', 'Induction Cooktop'],
        ['Food Preperation', 'Food Processor'],
        ['Oven Toaster Griller', 'OTG (Oven Toaster Griller)'],
        ['Tandoor', 'Electric Tandoor'],
        ['Kettles', 'Electric Kettle'],
        ['Coffee Machines', 'Coffee Maker'],
        ['Air Purifier', 'Air Purifier'],
        ['SA Online', '(by product name)'],
    ];

    /** For groups set to (by product name): checked against the product name, first match wins. */
    public const GLEN_NAME_RULES = [
        ['contains' => 'Hood', 'to' => 'Kitchen Chimney'],
        ['contains' => 'Chimney', 'to' => 'Kitchen Chimney'],
        ['contains' => 'Kettle', 'to' => 'Electric Kettle'],
        ['contains' => 'Oven Toaster', 'to' => 'OTG (Oven Toaster Griller)'],
        ['contains' => 'Coffee', 'to' => 'Coffee Maker'],
        ['contains' => 'Air Purifier', 'to' => 'Air Purifier'],
        ['contains' => 'Fryer', 'to' => 'Air Fryer'],
        ['contains' => 'Atta Kneader', 'to' => 'Atta Kneader'],
        ['contains' => 'Egg Boiler', 'to' => 'Egg Boiler'],
        ['contains' => 'Sandwich Maker', 'to' => 'Sandwich Maker'],
        ['contains' => 'Waffle Maker', 'to' => 'Sandwich Maker'],
        ['contains' => 'Induction', 'to' => 'Induction Cooktop'],
        ['contains' => 'Hot Plate', 'to' => 'Electric Cooktop'],
        ['contains' => 'Infrared', 'to' => 'Electric Cooktop'],
        ['contains' => 'Dosa Maker', 'to' => 'Roti Maker'],
        ['contains' => 'Mixer', 'to' => 'Food Processor'],
        ['contains' => 'Grinder', 'to' => 'Food Processor'],
        ['contains' => 'Chopper', 'to' => 'Food Processor'],
        ['contains' => 'Blender', 'to' => 'Food Processor'],
        ['contains' => 'Juicer', 'to' => 'Food Processor'],
    ];

    /** Glen's exact group map in profile form: NORMKEY => ['from' => heading, 'to' => category]. */
    public static function glenCategoryMap(): array
    {
        $m = [];
        foreach (self::GLEN_GROUPS as [$from, $to]) $m[PdfTable::norm($from)] = ['from' => $from, 'to' => $to];
        return $m;
    }

    /** "Split" rules: in this category, a model/name containing the word moves to another category. */
    public static function splitCategory(array $profile, string $category, string $modelAndName): string
    {
        $c = PdfTable::norm($category);
        $k = PdfTable::norm($modelAndName);
        foreach (($profile['splitRules'] ?? []) as $rule) {
            $w = PdfTable::norm((string) ($rule['contains'] ?? ''));
            $to = trim((string) ($rule['to'] ?? ''));
            if ($w !== '' && $to !== '' && PdfTable::norm((string) ($rule['in'] ?? '')) === $c && str_contains($k, $w)) return $to;
        }
        return $category;
    }

    /** Which ready-made profile a saved profile is (its 'preset', or same brand + model-number column). */
    public static function presetKeyOf(array $p): ?string
    {
        if (!empty($p['preset'])) return (string) $p['preset'];
        foreach (self::presets() as $key => $pr) {
            if (strcasecmp((string) $p['brand'], (string) $pr['brand']) === 0
                && PdfTable::norm((string) ($p['map']['modelNumber'] ?? '')) === PdfTable::norm((string) $pr['map']['modelNumber'])) return $key;
        }
        return null;
    }

    /** Category for a "(by product name)" row: name rules, else the profile's default (Other). */
    public static function categoryFromName(array $profile, string $name): string
    {
        $k = PdfTable::norm($name);
        foreach (($profile['nameCategoryRules'] ?? []) as $rule) {
            $w = PdfTable::norm((string) ($rule['contains'] ?? ''));
            $to = trim((string) ($rule['to'] ?? ''));
            if ($w !== '' && $to !== '' && str_contains($k, $w)) return $to;
        }
        $d = trim((string) ($profile['nameCategoryDefault'] ?? ''));
        return $d !== '' ? $d : 'Other';
    }

    /** The first ready-made Glen rules; profiles still using them exactly are upgraded. */
    private const GLEN_CATEGORY_RULES_V1 = [
        ['contains' => 'Induction', 'to' => 'Induction Cooker'],
        ['contains' => 'Hob',       'to' => 'Gas Stove'],
        ['contains' => 'Cook Top',  'to' => 'Gas Stove'],
        ['contains' => 'Chimney',   'to' => 'Kitchen Chimney'],
        ['contains' => 'Hood',      'to' => 'Kitchen Chimney'],
    ];

    /** In a name pattern, {IFB KG} is the capacity read from an IFB model code (TL701MG1S → 7, 1014 → 10). */
    public const IFB_KG_TOKEN = 'IFB KG';

    /** Earlier ready-made IFB washing machine patterns, upgraded automatically when never edited. */
    public const OLD_IFB_TEMPLATES = [
        'Front Load Washing Machine {KG} Kg {MODEL}',
        '{PRODUCT: FL=Front Load, TL=Top Load} Washing Machine {KG} Kg {MODEL}',
    ];

    public const SHEET_COLUMN = '(Sheet)';

    /** Ready-made profiles offered on the Add/Update Bulk Products page. */
    public static function presets(): array
    {
        return ['sunflame' => self::sunflamePreset(), 'glen' => self::glenPreset(), 'whirlpool' => self::whirlpoolPreset(), 'voltasbeko' => self::voltasBekoPreset(), 'ifb' => self::ifbPreset(), 'ifbmicrowave' => self::ifbMicrowavePreset(), 'sunflameexcel' => self::sunflameExcelPreset()];
    }

    /**
     * IFB microwave ovens: Product (MWO) | SAP Description ("MICRO WAVE OVEN 20BC4") | CAT | LTR | MRP | New DP.
     * Model number is the code after "MICRO WAVE OVEN"; purchase = New DP.
     */
    public static function ifbMicrowavePreset(): array
    {
        return [
            'brand'      => 'IFB',
            'label'      => 'IFB Microwave',
            'detect'     => 'IFB',
            'map'        => [
                'modelNumber'   => 'SAP Description',
                'name'          => 'SAP Description',
                'purchasePrice' => 'New DP',
                'category'      => 'Product',
            ],
            'modelStrip'    => 'MICROWAVE OVEN, MICRO WAVE OVEN',
            'nameTemplate'  => '{CAT} Microwave Oven {LTR} L {Model number}',
            'titleCase'     => true,
            'nameTitleCase' => true,
            'rounding'      => 10,
            'markup'        => 30,
            'sellingMode'   => 'markup',
            'headers'       => ['Product', 'SAP Description', 'CAT', 'LTR', 'MRP', 'New DP'],
            'categoryMap'   => [
                'MWO' => ['from' => 'MWO', 'to' => 'Microwave Oven'],
            ],
        ];
    }

    /**
     * IFB washing machines, front load and top load lists: PRODUCT (FL/TL) | MODEL | KG | MRP | DP.
     * Name from a pattern (no name column, unit not in the cells); purchase = DP.
     */
    public static function ifbPreset(): array
    {
        return [
            'brand'    => 'IFB',
            'label'    => 'IFB Washing Machine',
            'detect'   => 'IFB',
            'map'      => [
                'modelNumber'   => 'MODEL',
                'name'          => 'MODEL',
                'purchasePrice' => 'DP',
                'category'      => 'PRODUCT',
            ],
            'nameTemplate'  => 'IFB Washing Machine {PRODUCT: FL=Front Load, TL=Top Load} {MODEL} {IFB KG} Kg',
            'titleCase'     => true,
            'nameTitleCase' => true,
            'rounding'      => 10,
            'markup'        => 30,
            'sellingMode'   => 'markup',
            'headers'       => ['PRODUCT', 'MODEL', 'KG', 'MRP', 'DP'],
            'categoryMap'   => [
                'FL' => ['from' => 'FL', 'to' => 'Front Load Washing Machine'],
                'TL' => ['from' => 'TL', 'to' => 'Top Load Washing Machine'],
            ],
            'catGuideVersion' => 1,
        ];
    }

    /**
     * Voltas Beko: MODEL is the model number; no name column, so the name is built
     * from Category + CAP/STAR + COLOR. Purchase price = NLC; selling price by markup.
     */
    public static function voltasBekoPreset(): array
    {
        return [
            'brand'    => 'Voltas Beko',
            'detect'   => 'VOLTAS',
            'map'      => [
                'modelNumber'    => 'MODEL',
                'name'           => ['Category', 'CAP/STAR', 'COLOR'],
                'purchasePrice'  => 'NLC',
                'category'       => 'Category',
                'description'    => 'Features / Description',
                'warrantyPeriod' => 'WRNT',
                'remarks'        => 'Remarks',
            ],
            'titleCase'     => true,
            'nameTitleCase' => true,
            'rounding'      => 10,
            'markup'        => 30,
            'sellingMode'   => 'markup',
            'headers'       => ['Category', 'WRNT', 'MODEL', 'Code', 'CAP/STAR', 'COLOR', 'Features / Description', 'MRP', 'DP', 'NLC', 'Remarks'],
            'categoryMap'   => [
                'DIRECTCOOLREFRIGERATOR'  => ['from' => 'DIRECT COOL REFRIGERATOR', 'to' => 'Single Door Refrigerator'],
                'FROSTFREE'               => ['from' => 'FROST FREE', 'to' => 'Double Door Refrigerator'],
                'SEMIAUTOWASHINGMACHINE'  => ['from' => 'SEMI-AUTO WASHING MACHINE', 'to' => 'Semi Automatic Washing Machine'],
                'FULLYAUTOWASHINGMACHINE' => ['from' => 'FULLY AUTO WASHING MACHINE', 'to' => 'Top Load Washing Machine'],
                'DISHWASHER'              => ['from' => 'DISHWASHER', 'to' => 'Dishwasher'],
                'MICROWAVE'               => ['from' => 'MICROWAVE', 'to' => 'Microwave Oven'],
            ],
            // Frost Free side-by-side models (RSB…, R4D…) aren't double door
            'splitRules' => [
                ['in' => 'Double Door Refrigerator', 'contains' => 'RSB', 'to' => 'Side-by-Side Refrigerator'],
                ['in' => 'Double Door Refrigerator', 'contains' => 'R4D', 'to' => 'Side-by-Side Refrigerator'],
            ],
            'catGuideVersion' => 1,
        ];
    }

    /** Whirlpool: Category | Model (code) | Product | NLC (net landing cost). No selling-price column. */
    public static function whirlpoolPreset(): array
    {
        return [
            'brand'    => 'Whirlpool',
            'detect'   => 'WHIRLPOOL',   // found in the file name, e.g. Whirlpool_Price_List_26_Oct_2026.xlsx
            'map'      => [
                'modelNumber'   => 'Model',
                'name'          => 'Product',
                'purchasePrice' => 'NLC',
                'category'      => 'Category',
            ],
            'titleCase'   => true,
            'rounding'    => 10,
            'markup'      => 30,
            'sellingMode' => 'markup',
            'headers'     => ['Category', 'Model', 'Product', 'NLC'],
            // Whirlpool's product types -> the app's store categories (agreed)
            'categoryMap' => [
                'DIRECTCOOL'     => ['from' => 'DIRECT COOL', 'to' => 'Single Door Refrigerator'],
                'FROSTFREE'      => ['from' => 'FROST FREE', 'to' => 'Double Door Refrigerator'],
                'SEMIAUTOMATIC'  => ['from' => 'SEMI AUTOMATIC', 'to' => 'Semi Automatic Washing Machine'],
                'FULLYAUTOMATIC' => ['from' => 'FULLY AUTOMATIC', 'to' => 'Top Load Washing Machine'],
                'MICROWAVE'      => ['from' => 'MICRO WAVE', 'to' => 'Microwave Oven'],
            ],
            // Fully automatic front loaders (FL XS…, FL XO…)
            'splitRules' => [
                ['in' => 'Top Load Washing Machine', 'contains' => 'FL XS', 'to' => 'Front Load Washing Machine'],
                ['in' => 'Top Load Washing Machine', 'contains' => 'FL XO', 'to' => 'Front Load Washing Machine'],
            ],
            'catGuideVersion' => 1,
        ];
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
            'headers'     => ['Product', 'MRP', 'Customer Offer', 'Column 4', 'Customer Pays', 'Dealer Margin', 'Column 7', 'Dealer Cost', self::GROUP_COLUMN, self::SHEET_COLUMN],
            'categoryRules' => self::GLEN_CATEGORY_RULES,
            'categoryMap'   => self::glenCategoryMap(),
            'nameCategoryRules'   => self::GLEN_NAME_RULES,
            'nameCategoryDefault' => 'Other',
            'glenMapVersion'      => 1,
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
            'label'     => 'Sunflame PDF',
            'categoryMap'    => self::sunflameCategoryMap(),
            'sunflameMapVersion' => 1,
        ];
    }

    /** Sunflame categories → store categories (same for the PDF's SUB CATEGORY and the Excel list's category). */
    public const SUNFLAME_CATEGORIES = [
        ['Cooker Hoods', 'Kitchen Chimney'], ['Cooker Hood', 'Kitchen Chimney'],
        ['Glass Cooktops', 'Gas Stove'],     ['Glass Cooktop', 'Gas Stove'],
        ['Built-in Hobs', 'Built In Hob'],   ['Built In Hob', 'Built In Hob'],
        ['Hobtops', 'Gas Stove'],            ['Hobtop', 'Gas Stove'],
    ];

    public static function sunflameCategoryMap(): array
    {
        $m = [];
        foreach (self::SUNFLAME_CATEGORIES as [$from, $to]) $m[PdfTable::norm($from)] = ['from' => $from, 'to' => $to];
        return $m;
    }

    /**
     * Sunflame product list in the app's own columns (e.g. Sunflame_Price_List_Pages_1_to_14.xlsx):
     * modelNumber | name | brand | category | description | purchasePrice | sellingPrice | remarks.
     */
    public static function sunflameExcelPreset(): array
    {
        return [
            'brand'    => 'Sunflame',
            'label'    => 'Sunflame Excel',
            'detect'   => 'SUNFLAME',
            'map'      => [
                'modelNumber'   => 'modelNumber',
                'name'          => 'name',
                'purchasePrice' => 'purchasePrice',
                'sellingPrice'  => 'sellingPrice',
                'category'      => 'category',
                'description'   => 'description',
            ],
            'titleCase'   => false,
            'rounding'    => 10,
            'markup'      => 30,
            'sellingMode' => 'markup',
            'headers'     => ['modelNumber', 'name', 'brand', 'category', 'description', 'purchasePrice', 'sellingPrice', 'remarks'],
            'categoryMap' => self::sunflameCategoryMap(),
            'sunflameMapVersion' => 1,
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
        return self::readSheets(SheetReader::readAll($path, $name), $name);
    }

    /**
     * Combines every sheet of a workbook into one table.
     * - header = first row with 3+ text cells; a following row with an empty first cell
     *   and 2+ text cells is a second header line ("Customer" / "Pays" -> "Customer Pays")
     * - later sheets are lined up with the first sheet's columns by name, or by position
     *   when most headings agree (e.g. "Customer Price" vs "Customer Pays")
     * - a row with one text cell is a group heading -> "(Group heading)" column
     *   (sheets without headings use the sheet name); "(Sheet)" column added for workbooks
     */
    public static function readSheets(array $sheets, string $name = ''): array
    {
        $canon = null;
        $out = [];
        $text = $name;
        $info = [];
        $groupsSeen = 0;
        $isText = fn($v) => $v !== '' && !is_numeric(str_replace([',', '₹', ' '], '', $v));

        foreach ($sheets as $sh) {
            $rows = $sh['rows'];
            $hi = null;
            foreach ($rows as $i => $r) {
                if (count(array_filter($r, $isText)) >= 3) { $hi = $i; break; }
            }
            if ($hi === null) { $info[] = ['name' => $sh['name'], 'rows' => 0, 'used' => false, 'why' => 'no column headings found']; continue; }
            foreach (array_slice($rows, 0, $hi + 1) as $r) $text .= ' ' . implode(' ', $r);

            $hdr = array_map(fn($h) => trim((string) $h), $rows[$hi]);
            $k = $hi + 1;
            while ($k <= $hi + 2 && isset($rows[$k]) && trim((string) ($rows[$k][0] ?? '')) === ''
                   && count(array_filter($rows[$k], $isText)) >= 2) {
                foreach ($rows[$k] as $c => $v) {
                    $v = trim((string) $v);
                    if ($isText($v)) $hdr[$c] = trim(($hdr[$c] ?? '') . ' ' . $v);
                }
                $k++;
            }
            $width = max(count($hdr), $canon ? count($canon) : 0);
            for ($c = 0; $c < count($hdr); $c++) if (($hdr[$c] ?? '') === '') $hdr[$c] = 'Column ' . ($c + 1);

            // map this sheet's columns onto the first sheet's columns
            if ($canon === null) {
                $canon = $hdr;
                $map = array_keys($hdr);
            } else {
                $map = [];
                $canonNorm = array_map(fn($h) => PdfTable::norm($h), $canon);
                $named = 0; $agree = 0; $real = 0;
                foreach ($canon as $ci => $ch) {
                    if (str_starts_with($ch, 'Column ')) continue;
                    $real++;
                    if (isset($hdr[$ci]) && PdfTable::norm($hdr[$ci]) === $canonNorm[$ci]) $agree++;
                }
                if ($real > 0 && $agree * 2 >= $real && count($hdr) <= count($canon) + 1) {
                    $map = array_keys(array_slice($hdr, 0, count($canon), true));   // by position
                } else {
                    foreach ($hdr as $c => $h) {
                        $ci = array_search(PdfTable::norm($h), $canonNorm, true);
                        if ($ci !== false) { $map[$c] = $ci; $named++; }
                    }
                    if ($named < 3) {
                        $info[] = ['name' => $sh['name'], 'rows' => 0, 'used' => false, 'why' => 'its columns don’t match the first sheet'];
                        continue;
                    }
                }
            }

            $group = '';
            $count = 0;
            $sheetGroups = 0;
            foreach (array_slice($rows, $k) as $r) {
                $filled = array_values(array_filter(array_map(fn($v) => trim((string) $v), $r), fn($v) => $v !== ''));
                if (count($filled) === 1 && $isText($filled[0])) { $group = $filled[0]; $sheetGroups++; continue; }
                if (count($filled) < 2) continue;
                $vals = array_fill(0, count($canon), '');
                foreach ($map as $c => $ci) {
                    if (is_int($c) && isset($r[$c])) $vals[is_int($ci) ? $ci : $c] = trim((string) $r[$c]);
                }
                $vals[] = $group !== '' ? $group : (count($sheets) > 1 ? $sh['name'] : '');
                $vals[] = $sh['name'];
                $out[] = $vals;
                $count++;
            }
            $groupsSeen += $sheetGroups;
            $info[] = ['name' => $sh['name'], 'rows' => $count, 'used' => true, 'why' => ''];
        }
        if ($canon === null) throw new InvalidArgumentException('Could not find the column headings in this file.');

        $headers = $canon;
        $multi = count(array_filter($info, fn($i) => $i['used'])) > 1;
        $keepGroup = $groupsSeen > 0 || $multi;
        if ($keepGroup) $headers[] = self::GROUP_COLUMN;
        if ($multi) $headers[] = self::SHEET_COLUMN;
        foreach ($out as &$o) {
            $sheet = array_pop($o);
            $grp = array_pop($o);
            if ($keepGroup) $o[] = $grp;
            if ($multi) $o[] = $sheet;
        }
        unset($o);
        return ['headers' => $headers, 'rows' => $out, 'text' => $text, 'sheets' => $info];
    }

    /**
     * Does this table look like a product price list at all?
     * Yes when (a) some column holds prices in most rows — numbers from 1 to
     * 1 crore, not phone-number-like — and (b) a heading mentions prices or
     * products (MRP, NLC, DP, Price, Cost, Rate, Model, Product, Item, Code…).
     * Only used when none of the admin's brand profiles fits the file.
     * @return array{0:bool, 1:string} [looks like a product list, reason if not]
     */
    public static function looksLikeProductList(array $table): array
    {
        $rows = $table['rows'] ?? [];
        if (count($rows) < 1) return [false, 'We couldn’t find any rows of data in it.'];

        $priceWords = ['PRICE', 'MRP', 'DP', 'NLC', 'COST', 'RATE', 'AMOUNT', 'BASIC', 'PAYS', 'DEALER', 'RETAIL', 'SELLING', 'OFFER', 'MARGIN', 'VALUE', 'GST', 'LANDING', 'REALISATION', 'REALIZATION'];
        $productWords = ['MODEL', 'PRODUCT', 'ITEM', 'CODE', 'SKU', 'DESCRIPTION', 'ARTICLE', 'MATERIAL', 'PART'];
        $hasHeadingWord = false;
        foreach ($table['headers'] as $h) {
            if (in_array($h, [self::GROUP_COLUMN, self::SHEET_COLUMN], true)) continue;
            $words = preg_split('/[^A-Z0-9]+/', strtoupper((string) $h), -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect($words, $priceWords) || array_intersect($words, $productWords)) { $hasHeadingWord = true; break; }
        }

        $hasPriceColumn = false;
        $n = count($rows);
        foreach ($table['headers'] as $c => $h) {
            if (in_array($h, [self::GROUP_COLUMN, self::SHEET_COLUMN], true)) continue;
            $nums = 0; $phoneLike = 0;
            foreach ($rows as $r) {
                $v = ProductImport::cleanPrice((string) ($r[$c] ?? ''));
                if ($v === '' || !is_numeric($v)) continue;
                $f = (float) $v;
                if (preg_match('/^\d{10,}$/', $v)) { $phoneLike++; continue; }
                if ($f >= 1 && $f <= 10000000) $nums++;
            }
            if ($nums >= max(1, $n * 0.5) && $phoneLike < $nums) { $hasPriceColumn = true; break; }
        }

        if (!$hasPriceColumn) return [false, 'None of its columns contain prices.'];
        if (!$hasHeadingWord) return [false, 'Its column headings don’t mention products or prices (like Model, Product, MRP, Price or Cost).'];
        return [true, ''];
    }

    /** Drops rows from the sheets the admin chose to leave out. */
    public static function withoutSheets(array $table, array $skip): array
    {
        $col = array_search(self::SHEET_COLUMN, $table['headers'], true);
        if ($col === false || !$skip) return $table;
        $skip = array_flip($skip);
        $table['rows'] = array_values(array_filter($table['rows'], fn($r) => !isset($skip[$r[$col] ?? ''])));
        return $table;
    }

    public static function effectiveDate(string $text): string
    {
        if (preg_match('/(?:effective|w\.?\s*e\.?\s*f\.?)\s*(?:from|date)?\s*[:\-]?\s*(\d{1,2})\s*[,.\-\/ ]\s*([A-Za-z]+|\d{1,2})\s*[,.\-\/ ]\s*(\d{4})/i', $text, $m)) {
            $mon = is_numeric($m[2]) ? (int) $m[2] : (int) date('n', strtotime('1 ' . $m[2] . ' 2000'));
            if ($mon >= 1 && $mon <= 12) return sprintf('%02d-%02d-%04d', (int) $m[1], $mon, (int) $m[3]);
        }
        // "WEF September 1st, 2026", "w.e.f. Sept 1 - 30, 2026"
        if (preg_match('/(?:effective|w\.?\s*e\.?\s*f\.?)\s*(?:from|date)?\s*[:\-]?\s*([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b[^0-9]{0,12}(?:\d{1,2}\s*,?\s*)?(\d{4})/i', $text, $m)) {
            $t = strtotime('1 ' . substr($m[1], 0, 3) . ' 2000');
            if ($t) return sprintf('%02d-%02d-%04d', (int) $m[2], (int) date('n', $t), (int) $m[3]);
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
        foreach ($list as $pk => &$p) {
            if (empty($p['id'])) $p['id'] = (string) $pk;   // saving keeps the same profile, never a copy
            // IFB profiles added before top-load support: same list layout, name now follows PRODUCT
            if (in_array($p['nameTemplate'] ?? '', self::OLD_IFB_TEMPLATES, true)) {
                $p['nameTemplate'] = self::ifbPreset()['nameTemplate'];
            }
            if (!array_key_exists('categoryRules', $p) && strcasecmp((string) $p['brand'], 'Glen') === 0
                && PdfTable::norm((string) ($p['map']['modelNumber'] ?? '')) === 'PRODUCT') {
                $p['categoryRules'] = self::GLEN_CATEGORY_RULES;
            }
            if (in_array($p['categoryRules'] ?? null, [self::GLEN_CATEGORY_RULES_V1, self::GLEN_CATEGORY_RULES_V2], true)) $p['categoryRules'] = self::GLEN_CATEGORY_RULES;
            // Glen group map from the category guide: added once; names you typed yourself are kept
            if (strcasecmp((string) $p['brand'], 'Glen') === 0 && PdfTable::norm((string) ($p['map']['modelNumber'] ?? '')) === 'PRODUCT'
                && (int) ($p['glenMapVersion'] ?? 0) < 1) {
                $cm = is_array($p['categoryMap'] ?? null) ? $p['categoryMap'] : [];
                foreach (self::glenCategoryMap() as $k => $e) {
                    if (trim((string) ($cm[$k]['to'] ?? '')) === '') $cm[$k] = $e;
                }
                $p['categoryMap'] = $cm;
                // unticked headings keep being skipped under their new name, when that name comes from this heading alone
                $uses = array_count_values(array_column(self::GLEN_GROUPS, 1));
                $p['skipCategories'] = array_values(array_unique(array_map(function ($c) use ($cm, $uses) {
                    $to = (string) ($cm[PdfTable::norm((string) $c)]['to'] ?? '');
                    return ($to !== '' && ($uses[$to] ?? 0) === 1 && $to !== self::BY_NAME) ? $to : $c;
                }, (array) ($p['skipCategories'] ?? []))));
                $p['nameCategoryRules'] = $p['nameCategoryRules'] ?? self::GLEN_NAME_RULES;
                $p['nameCategoryDefault'] = $p['nameCategoryDefault'] ?? 'Other';
                $p['glenMapVersion'] = 1;
            }
            // Consolidated category guide: IFB, Voltas Beko, Whirlpool get the new category names once.
            // Only names that are still the old ready-made ones (Refrigerator, Washing Machine) or empty change.
            if ((int) ($p['catGuideVersion'] ?? 0) < 1 && in_array($key = self::presetKeyOf($p), ['ifb', 'voltasbeko', 'whirlpool'], true)) {
                $pr = self::presets()[$key];
                $cm = is_array($p['categoryMap'] ?? null) ? $p['categoryMap'] : [];
                foreach ($pr['categoryMap'] as $k => $e) {
                    $cur = trim((string) ($cm[$k]['to'] ?? ''));
                    if (in_array($cur, ['', 'Refrigerator', 'Washing Machine'], true)) $cm[$k] = $e;
                }
                $p['categoryMap'] = $cm;
                if (!isset($p['splitRules']) && isset($pr['splitRules'])) $p['splitRules'] = $pr['splitRules'];
                $p['catGuideVersion'] = 1;
            }
            // Sunflame category renames: added once; names you typed yourself are kept
            if (strcasecmp((string) $p['brand'], 'Sunflame') === 0 && (int) ($p['sunflameMapVersion'] ?? 0) < 1) {
                $cm = is_array($p['categoryMap'] ?? null) ? $p['categoryMap'] : [];
                foreach (self::sunflameCategoryMap() as $k => $e) {
                    if (trim((string) ($cm[$k]['to'] ?? '')) === '') $cm[$k] = $e;
                }
                $p['categoryMap'] = $cm;
                $p['sunflameMapVersion'] = 1;
                if (trim((string) ($p['label'] ?? '')) === '' && PdfTable::norm((string) ($p['map']['modelNumber'] ?? '')) === 'SAPCODE') $p['label'] = 'Sunflame PDF';
            }
            if (($p['nameTemplate'] ?? '') === self::ifbPreset()['nameTemplate'] && trim((string) ($p['label'] ?? '')) === '') {
                $p['label'] = self::ifbPreset()['label'];
            }
        }
        unset($p);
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

    /**
     * Your own profiles (not ready-made) of the same brand that read the same list layout
     * as this ready-made one — it replaces them, so two profiles don't compete for one file.
     */
    public static function replacedByPreset(array $preset, array $profiles): array
    {
        $ids = [];
        foreach ($profiles as $id => $p) {
            if (isset($p['preset']) || strcasecmp($p['brand'], $preset['brand']) !== 0) continue;
            [$cols, $missing] = self::resolveColumns($p, $preset['headers'] ?? []);
            if (!$missing && isset($cols['modelNumber'], $cols['purchasePrice'])) $ids[] = $id;
        }
        return $ids;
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
            if ($header === '' || $header === null || $header === []) continue;
            if (is_array($header)) {            // several columns joined, e.g. Category + CAP/STAR + COLOR
                $list = [];
                foreach ($header as $h) {
                    $k = PdfTable::norm((string) $h);
                    if (isset($idx[$k])) $list[] = $idx[$k];
                    else $missing[] = (string) $h;
                }
                if ($list) $cols[$field] = $list;
                continue;
            }
            $k = PdfTable::norm($header);
            if (isset($idx[$k])) $cols[$field] = $idx[$k];
            else $missing[] = $header;
        }
        foreach (self::patternColumns((string) ($profile['nameTemplate'] ?? '')) as $h) {
            if (!isset($idx[PdfTable::norm($h)]) && !self::isVirtualToken($h)) $missing[] = $h;
        }
        return [$cols, $missing];
    }

    /** Column names used in a name pattern like "Front Load Washing Machine {KG} Kg {MODEL}". */
    public static function patternColumns(string $tpl): array
    {
        preg_match_all('/\{([^{}]+)\}/', $tpl, $m);
        return array_values(array_unique(array_map(fn($t) => self::patternToken($t)[0], $m[1])));
    }

    /**
     * "{PRODUCT: FL=Front Load, TL=Top Load}" → ['PRODUCT', ['FL'=>'Front Load','TL'=>'Top Load']].
     * Values not in the list are used as they are.
     */
    public static function patternToken(string $token): array
    {
        $parts = explode(':', $token, 2);
        $map = [];
        if (isset($parts[1])) {
            foreach (explode(',', $parts[1]) as $pair) {
                if (!str_contains($pair, '=')) continue;
                [$from, $to] = array_map('trim', explode('=', $pair, 2));
                if ($from !== '') $map[PdfTable::norm($from)] = $to;
            }
        }
        return [trim($parts[0]), $map];
    }

    /** Fills a name pattern with the row's values; tidies spaces. */
    public static function fillPattern(array $profile, array $row, array $headers, string $model = ''): string
    {
        $idx = [];
        foreach ($headers as $i => $h) $idx[PdfTable::norm($h)] = $i;
        $name = preg_replace_callback('/\{([^{}]+)\}/', function ($m) use ($idx, $row, $model) {
            [$col, $map] = self::patternToken($m[1]);
            $i = $idx[PdfTable::norm($col)] ?? null;
            if ($i === null && PdfTable::norm($col) === PdfTable::norm(self::MODEL_TOKEN)) {
                return "\x01"; // put back after normal-casing: model codes keep their capitals
            } elseif ($i === null && PdfTable::norm($col) === PdfTable::norm(self::IFB_KG_TOKEN)) {
                $kg = self::ifbCapacity($model);
                if ($kg === null && isset($idx['KG'])) $kg = (float) str_replace(',', '.', (string) ($row[$idx['KG']] ?? ''));
                $v = $kg ? rtrim(rtrim(number_format($kg, 1, '.', ''), '0'), '.') : '';
            } else {
                $v = SheetReader::normalizeNumber($i === null ? '' : trim((string) ($row[$i] ?? '')));
            }
            return $map[PdfTable::norm($v)] ?? $v;
        }, (string) $profile['nameTemplate']);
        $name = trim(preg_replace('/\s+/u', ' ', $name), " -–—");
        if (!empty($profile['nameTitleCase'])) $name = self::titleCase($name);
        return str_replace("\x01", $model, $name);
    }

    /** Pattern names that aren't columns of the list: {Model number}, {IFB KG}. */
    public static function isVirtualToken(string $h): bool
    {
        return in_array(PdfTable::norm($h), [PdfTable::norm(self::MODEL_TOKEN), PdfTable::norm(self::IFB_KG_TOKEN)], true);
    }

    /**
     * Wash capacity from an IFB model code: the two digits after the letters (TL70 1…, Serena 70 12…).
     * 60–95 → one decimal place: 70 = 7.0 kg, 85 = 8.5 kg.
     * 10–15 → whole kilograms (IFB drops the decimal from 10 kg up): 10 = 10 kg, 12 = 12 kg.
     * Anything else isn't guessed: null, and the list's KG column is used instead.
     */
    public static function ifbCapacity(string $model): ?float
    {
        if (!preg_match('/(?<!\d)(\d\d)\d+/', $model, $m)) return null;
        $n = (int) $m[1];
        if ($n >= 10 && $n <= 15) return (float) $n;
        if ($n >= 60 && $n <= 95) return $n / 10;
        return null;
    }

    /** Profile's "remove these words from model numbers", e.g. "MICRO WAVE OVEN 20BC4" -> "20BC4". */
    public static function stripModel(array $profile, string $model): string
    {
        $words = array_filter(array_map('trim', explode(',', (string) ($profile['modelStrip'] ?? ''))), 'strlen');
        if (!$words) return $model;
        usort($words, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // longest first
        foreach ($words as $w) {
            $re = implode('\s*', array_map(fn($x) => preg_quote($x, '/'), preg_split('/\s+/u', $w)));
            $model = preg_replace('/(?<![\p{L}\p{N}])' . $re . '(?![\p{L}\p{N}])/iu', ' ', $model);
        }
        return trim(preg_replace('/\s+/u', ' ', $model), " -–—");
    }

    /** Name shown for a profile: "IFB Microwave" when a brand has more than one list layout. */
    public static function label(array $p): string
    {
        $l = trim((string) ($p['label'] ?? ''));
        return $l !== '' ? $l : (string) $p['brand'];
    }

    /** Has this ready-made profile already been added? (older profiles have no 'preset' key) */
    public static function presetAdded(string $key, array $preset, array $profiles): bool
    {
        foreach ($profiles as $p) {
            if (($p['preset'] ?? '') === $key) return true;
            if (!isset($p['preset']) && strcasecmp($p['brand'], $preset['brand']) === 0
                && PdfTable::norm((string) ($p['map']['modelNumber'] ?? '')) === PdfTable::norm((string) $preset['map']['modelNumber'])
                && (empty($preset['nameTemplate']) || ($p['nameTemplate'] ?? '') === $preset['nameTemplate'])) return true;
        }
        return false;
    }

    /** Best profile for a file (see detectHow()). */
    public static function detect(array $profiles, array $table): ?string
    {
        return self::detectHow($profiles, $table)[0];
    }

    /**
     * Which profile fits this file, and how it was recognised:
     *  1. 'keyword' — all its columns are present AND its brand word is in the file
     *     (sheet text or file name); best column match wins
     *  2. 'columns' — no brand word found, but exactly one profile has all its
     *     columns in this file (e.g. the file was renamed to "Book1.xlsx")
     * @return array{0:?string, 1:string, 2:int}  [profile id, 'keyword'|'columns'|'none', number of profiles whose columns match]
     */
    public static function detectHow(array $profiles, array $table): array
    {
        $text = strtoupper($table['text'] . ' ' . implode(' ', $table['headers']));
        $best = null;
        $bestScore = 0;
        $byColumns = [];
        foreach ($profiles as $id => $p) {
            [$cols, $missing] = self::resolveColumns($p, $table['headers']);
            if ($missing || !isset($cols['modelNumber'], $cols['purchasePrice'])) continue;
            $byColumns[] = $id;
            $kw = trim(strtoupper((string) ($p['detect'] ?? '')));
            if ($kw !== '' && !str_contains($text, $kw)) continue;
            $score = count($cols) + ($kw !== '' ? 10 : 0);
            if ($score > $bestScore) { $bestScore = $score; $best = $id; }
        }
        if ($best !== null) return [$best, 'keyword', count($byColumns)];
        if (count($byColumns) === 1) return [$byColumns[0], 'columns', 1];
        return [null, 'none', count($byColumns)];
    }

    // ================================================================ Values

    /** "BUILT IN HOB" -> "Built In Hob"; keeps short codes like SS, LPG, OTG upper-case. */
    public static function titleCase(string $s): string
    {
        $keep = ['OTG', 'OFR', 'LED', 'TV', 'AC', 'RO', 'UV', 'LPG', 'PTC', 'SS', 'CT', 'BLDC', 'DX', 'LK', 'SK', 'HD', 'UHD', 'QLED', 'OLED', 'IFB', 'BLDC'];
        $s = trim(preg_replace('/\s+/', ' ', $s));
        return preg_replace_callback('/(?<![0-9A-Za-z])[A-Za-z][A-Za-z\']*/', function ($m) use ($keep) {
            $w = $m[0];
            // already mixed case (e.g. "Kg", "Inox", "iPhone"): leave as written
            if (preg_match('/[a-z]/', $w) && preg_match('/[A-Z]/', $w)) return $w;
            $up = strtoupper($w);
            if (in_array($up, $keep, true)) return $up;
            if (strlen($w) <= 5 && !preg_match('/[AEIOUY]/i', $w)) return $up; // e.g. "CT", "PTC", "SSLC"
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
        // "contains" rules, first match wins: Hob → Gas Stove covers "Hob Tops with DB Burners", "Hobs with …"
        foreach (($profile['categoryRules'] ?? []) as $rule) {
            $w = PdfTable::norm((string) ($rule['contains'] ?? ''));
            $to = trim((string) ($rule['to'] ?? ''));
            if ($w !== '' && $to !== '' && str_contains($k, $w)) return $to;
        }
        $c = !empty($profile['titleCase']) ? self::titleCase($raw) : $raw;
        $ck = strtolower(preg_replace('/[^a-z0-9]/i', '', $c));
        return $catSpelling[$ck] ?? $c;
    }

    /**
     * Product name built from several columns (e.g. Category + CAP/STAR + COLOR):
     * "DIRECT COOL REFRIGERATOR 175L 1★ Inox" -> "Direct Cool Refrigerator 175L 1★ Inox".
     * When the category column is part of the name and the category was renamed,
     * missing words of the new name are added: "FROST FREE" + Refrigerator ->
     * "Frost Free Refrigerator 240L 3★ …"; "MICROWAVE" + Microwave Oven -> "Microwave Oven …".
     */
    public static function builtName(array $profile, array $row, array $cols, string $category): string
    {
        $parts = [];
        foreach ($cols['name'] as $c) {
            $v = trim((string) ($row[$c] ?? ''));
            if ($v === '') continue;
            if (isset($cols['category']) && $c === $cols['category'] && $category !== '') {
                $have = array_map('strtolower', preg_split('/[^A-Za-z0-9]+/', $v, -1, PREG_SPLIT_NO_EMPTY));
                foreach (preg_split('/\s+/', $category) as $w) {
                    $wk = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $w));
                    if ($wk !== '' && !in_array($wk, $have, true)) { $v .= ' ' . $w; $have[] = $wk; }
                }
            }
            $parts[] = $v;
        }
        $name = trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
        return !empty($profile['nameTitleCase']) ? self::titleCase($name) : $name;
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
        $res['categories'] = [];
        $res['catSkipped'] = 0;
        $skipCats = array_flip(array_map(fn($c) => PdfTable::norm((string) $c), (array) ($profile['skipCategories'] ?? [])));
        $fixCats = !empty($profile['fixCategories']);
        $res['mode'] = $useColumn ? 'column' : 'markup';

        $step = (int) ($profile['rounding'] ?? 10);
        $brand = trim((string) $profile['brand']);
        // reuse the store's existing spelling of this brand (e.g. "VOLTAS beko" from the app's brand list)
        $spellings = [];
        foreach ($products as $p) {
            if (strcasecmp(trim($p['brand']), $brand) === 0 && trim($p['brand']) !== $brand) $spellings[trim($p['brand'])] = ($spellings[trim($p['brand'])] ?? 0) + 1;
        }
        if ($spellings) { arsort($spellings); $brand = (string) array_key_first($spellings); }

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
        $get = function (array $r, string $f) use ($cols): string {
            if (!isset($cols[$f])) return '';
            if (is_array($cols[$f])) {
                $parts = [];
                foreach ($cols[$f] as $c) { $v = trim((string) ($r[$c] ?? '')); if ($v !== '') $parts[] = $v; }
                return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
            }
            return trim((string) ($r[$cols[$f]] ?? ''));
        };
        foreach ($table['rows'] as $n => $r) {
            $model = self::stripModel($profile, $get($r, 'modelNumber'));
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
            if (PdfTable::norm($category) === PdfTable::norm(self::BY_NAME)) {
                $category = self::categoryFromName($profile, $name !== '' ? $name : $model);
            }
            $category = self::splitCategory($profile, $category, $model . ' ' . $name);
            if (class_exists('Store')) $category = Store::canonCategory($category);
            $catKey = $category !== '' ? $category : self::NO_CATEGORY;
            $res['categories'][$catKey] = ($res['categories'][$catKey] ?? 0) + 1;
            if (isset($skipCats[PdfTable::norm($catKey)])) {
                unset($seen[$key]);           // shown as "not in this list — left unchanged"
                $res['catSkipped']++;
                continue;
            }
            if (trim((string) ($profile['nameTemplate'] ?? '')) !== '') {
                $name = self::fillPattern($profile, $r, $table['headers'], mb_strtoupper($model));
            } elseif (is_array($cols['name'] ?? null)) {
                $name = self::builtName($profile, $r, $cols, $category);
            }

            // list prices are kept in whole rupees (Glen's Excel stores 4677.4 and shows 4677)
            $buyF = (float) round((float) $buy);
            $sell = $useColumn ? (float) round((float) $listSell) : self::roundUp($buyF * (1 + $markup / 100), $step);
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
                $one['oldCategory'] = $ex['category'];
                $one['finalPrice'] = self::fmt(max(0, $sell - $disc));
                // "fix categories": the store's category differs from the (renamed) list category
                $one['catChange'] = $fixCats && $category !== '' && trim((string) $ex['category']) !== $category;
                $one['priceChange'] = !(abs((float) $one['oldPurchase'] - $buyF) < 0.005 && abs((float) $one['oldSelling'] - $sell) < 0.005);
                $same = !$one['priceChange'] && !$one['catChange'];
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
