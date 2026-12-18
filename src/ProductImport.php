<?php
declare(strict_types=1);

/**
 * Turns spreadsheet rows into product records using the SAME rules as the
 * app's "Import Products (.xlsx)" screen (lib/BulkImport/ImportProductsExcelScreen.dart):
 *  - required columns: modelNumber, name, brand, category, sellingPrice
 *  - doc id = modelNumber upper-cased, anything not A-Z 0-9 _ - replaced by _
 *  - prices: ₹, commas and spaces removed; trailing .0 / .00 dropped
 *  - discount defaults to 0; finalPrice = sellingPrice - discount when not given
 *  - duplicates inside the file: first one wins
 */
class ProductImport
{
    public const FIELDS = [
        'modelNumber', 'name', 'brand', 'category', 'description', 'purchaseDate',
        'purchasePrice', 'sellingPrice', 'discount', 'finalPrice', 'warrantyPeriod', 'remarks',
    ];
    public const REQUIRED = ['modelNumber', 'name', 'brand', 'category', 'sellingPrice'];
    public const TEMPLATE_HEADERS = [
        'modelNumber', 'name', 'brand', 'category', 'description', 'purchaseDate',
        'purchasePrice', 'sellingPrice', 'discount', 'warrantyPeriod', 'remarks',
    ];

    public static function normalizeDocId(string $modelNumber): string
    {
        return preg_replace('/[^A-Z0-9_-]/', '_', strtoupper(trim($modelNumber)));
    }

    public static function cleanPrice(string $raw): string
    {
        $c = trim(preg_replace('/[₹,\s]/u', '', $raw));
        if (str_ends_with($c, '.00')) return substr($c, 0, -3);
        if (str_ends_with($c, '.0')) return substr($c, 0, -2);
        return $c;
    }

    public static function computeFinalPrice(string $selling, string $discount): string
    {
        if (!is_numeric($selling)) return $selling;
        $d = is_numeric($discount) ? (float) $discount : 0.0;
        $v = max(0.0, (float) $selling - $d);
        return $v == round($v) ? (string) (int) round($v) : number_format($v, 2, '.', '');
    }

    /** Header text -> canonical key: "Model Number", "model_number", "modelNumber" all match. */
    private static function headerKey(string $h): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $h));
    }

    /** Excel stores dates as serial numbers (e.g. 46357). Convert to YYYY-MM-DD. */
    private static function normalizeDate(string $v): string
    {
        if (preg_match('/^\d{5}(\.\d+)?$/', $v)) {
            $serial = (int) floor((float) $v);
            if ($serial > 20000 && $serial < 80000) {
                return gmdate('Y-m-d', ($serial - 25569) * 86400);
            }
        }
        return $v;
    }

    /**
     * @param array<int,array<int,string>> $rows  rows[0] is the header row
     * @return array{products:array, errors:array, duplicates:array, missingHeaders:array, skippedEmpty:int}
     */
    public static function parse(array $rows, int $maxRows): array
    {
        $result = ['products' => [], 'errors' => [], 'duplicates' => [], 'missingHeaders' => [], 'skippedEmpty' => 0];

        // first non-empty row is the header
        $headerRowIdx = null;
        foreach ($rows as $i => $r) {
            if (implode('', $r) !== '') { $headerRowIdx = $i; break; }
        }
        if ($headerRowIdx === null) {
            $result['errors'][] = ['row' => 0, 'msg' => 'The file is empty.'];
            return $result;
        }

        $wanted = [];
        foreach (self::FIELDS as $f) $wanted[self::headerKey($f)] = $f;
        $index = [];
        foreach ($rows[$headerRowIdx] as $col => $h) {
            $k = self::headerKey((string) $h);
            if (isset($wanted[$k]) && !isset($index[$wanted[$k]])) {
                $index[$wanted[$k]] = $col;
            }
        }
        foreach (self::REQUIRED as $req) {
            if (!isset($index[$req])) $result['missingHeaders'][] = $req;
        }
        if ($result['missingHeaders']) {
            return $result;
        }

        $seen = [];
        $dataRows = array_slice($rows, $headerRowIdx + 1, null, true);
        if (count($dataRows) > $maxRows) {
            $result['errors'][] = ['row' => 0, 'msg' => "Too many rows. Maximum is $maxRows per upload — split the file and upload in parts."];
            return $result;
        }

        foreach ($dataRows as $i => $r) {
            $excelRow = $i + 1;
            $get = function (string $field) use ($r, $index): string {
                return isset($index[$field]) ? trim((string) ($r[$index[$field]] ?? '')) : '';
            };

            $model = $get('modelNumber');
            $name = $get('name');
            $selling = self::cleanPrice($get('sellingPrice'));

            if ($model === '' && $name === '' && $selling === '') {
                if (implode('', $r) !== '') $result['skippedEmpty']++;
                continue;
            }

            $missing = [];
            foreach (self::REQUIRED as $req) {
                $val = $req === 'sellingPrice' ? $selling : $get($req);
                if ($val === '') $missing[] = $req;
            }
            if ($missing) {
                $result['errors'][] = ['row' => $excelRow, 'model' => $model, 'msg' => 'Missing ' . implode(', ', $missing)];
                continue;
            }

            $purchase = self::cleanPrice($get('purchasePrice'));
            $discountRaw = self::cleanPrice($get('discount'));
            $discount = $discountRaw === '' ? '0' : $discountRaw;
            $bad = [];
            if (!is_numeric($selling)) $bad[] = "sellingPrice \"$selling\"";
            if ($purchase !== '' && !is_numeric($purchase)) $bad[] = "purchasePrice \"$purchase\"";
            if (!is_numeric($discount)) $bad[] = "discount \"$discount\"";
            if ($bad) {
                $result['errors'][] = ['row' => $excelRow, 'model' => $model, 'msg' => 'Not a number: ' . implode(', ', $bad)];
                continue;
            }

            $docId = self::normalizeDocId($model);
            if ($docId === '' || trim($docId, '_') === '') {
                $result['errors'][] = ['row' => $excelRow, 'model' => $model, 'msg' => 'Invalid modelNumber'];
                continue;
            }
            if (isset($seen[$docId])) {
                $result['duplicates'][] = ['row' => $excelRow, 'model' => $model, 'firstRow' => $seen[$docId]];
                continue;
            }
            $seen[$docId] = $excelRow;

            $finalRaw = self::cleanPrice($get('finalPrice'));
            $result['products'][] = [
                'row'            => $excelRow,
                'docId'          => $docId,
                'modelNumber'    => $model,
                'name'           => $name,
                'brand'          => $get('brand'),
                'category'       => $get('category'),
                'description'    => $get('description'),
                'purchaseDate'   => self::normalizeDate($get('purchaseDate')),
                'purchasePrice'  => $purchase,
                'sellingPrice'   => $selling,
                'discount'       => $discount,
                'finalPrice'     => $finalRaw !== '' ? $finalRaw : self::computeFinalPrice($selling, $discount),
                'warrantyPeriod' => $get('warrantyPeriod'),
                'remarks'        => $get('remarks'),
            ];
        }
        return $result;
    }

    /** Fields written to Firestore — identical to the app's toFirestoreMap(). */
    public static function firestoreData(array $p, string $storeId, bool $isNew): array
    {
        $data = ['storeId' => $storeId];
        foreach (self::FIELDS as $f) {
            $data[$f] = (string) ($p[$f] ?? '');
        }
        if (isset($data['category']) && class_exists('Store')) $data['category'] = Store::canonCategory($data['category']);
        if ($isNew) {
            $data['added'] = 'auto';
        }
        return $data;
    }

    /** Firestore commit write for a NEW product (fails if the doc already exists). */
    public static function createWrite(FirebaseClient $fb, string $storeId, array $p): array
    {
        return [
            'update' => [
                'name' => $fb->docName('stores/' . $storeId . '/products/' . $p['docId']),
                'fields' => FirebaseClient::encodeFields(self::firestoreData($p, $storeId, true)),
            ],
            // firestore.rules require createdAt == request.time and UpdatedAt == request.time
            'updateTransforms' => [
                ['fieldPath' => 'createdAt', 'setToServerValue' => 'REQUEST_TIME'],
                ['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME'],
            ],
            'currentDocument' => ['exists' => false],
        ];
    }

    /**
     * Firestore commit write that UPDATES an existing product in place.
     * Targets the existing doc's real id (manually added products have random ids)
     * and leaves createdAt / added untouched.
     */
    public static function updateWrite(FirebaseClient $fb, string $storeId, string $existingDocId, array $p): array
    {
        $data = self::firestoreData($p, $storeId, false);
        unset($data['storeId']); // rules forbid changing storeId; never touch it on update
        return [
            'update' => [
                'name' => $fb->docName('stores/' . $storeId . '/products/' . $existingDocId),
                'fields' => FirebaseClient::encodeFields($data),
            ],
            'updateMask' => ['fieldPaths' => array_keys($data)],
            'updateTransforms' => [
                ['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME'],
            ],
            'currentDocument' => ['exists' => true],
        ];
    }
}
