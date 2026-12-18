<?php
declare(strict_types=1);

/**
 * All reads/writes for one store, mirroring the app's FirebaseProductService
 * and CatalogService. Uses the signed-in user's token, so firestore.rules apply.
 */
class Store
{
    /** Same fallback lists as CatalogService in the app (used if defaults can't be read). */
    public const FALLBACK_BRANDS = [
        'Whirlpool', 'Samsung', 'LG', 'Voltas', 'VOLTAS beko', 'Daikin', 'Blue Star', 'Lloyd', 'Hitachi',
        'Godrej', 'Haier', 'Bosch', 'IFB', 'Panasonic', 'Sony', 'Bajaj', 'Havells', 'Crompton', 'Philips',
        'AO Smith', 'SunFlame',
    ];
    public const FALLBACK_CATEGORIES = [
        'Air Conditioner (AC)', 'Air Cooler', 'Refrigerator', 'Washing Machine', 'LED / Smart TV',
        'Microwave Oven', 'Water Purifier (RO/UV)', 'Kitchen Chimney', 'Built In Hob', 'Geyser / Water Heater',
    ];
    public const PRODUCT_FIELDS = [
        'modelNumber', 'name', 'brand', 'category', 'description', 'purchaseDate', 'purchasePrice',
        'sellingPrice', 'discount', 'finalPrice', 'warrantyPeriod', 'remarks',
    ];
    private const CACHE_TTL = 60; // seconds

    private FirebaseClient $fb;
    private string $storeId;
    /** @var callable():string */
    private $token;
    private string $cacheDir;
    private ?array $productsMemo = null;

    public function __construct(FirebaseClient $fb, string $storeId, callable $token, string $cacheDir)
    {
        $this->fb = $fb;
        $this->storeId = $storeId;
        $this->token = $token;
        $this->cacheDir = $cacheDir;
    }

    public function id(): string
    {
        return $this->storeId;
    }

    private function tok(): string
    {
        return ($this->token)();
    }

    private function base(): string
    {
        return 'stores/' . rawurlencode($this->storeId);
    }

    private function docPath(string $sub, string $id = ''): string
    {
        return 'stores/' . $this->storeId . '/' . $sub . ($id !== '' ? '/' . $id : '');
    }

    // ============================================================ Products

    /**
     * All products of the store: [docId => fields], newest first
     * (same order as the app: UpdatedAt ?? createdAt, descending).
     * Cached for 60 s per store to save Firestore reads; any write clears it.
     */
    public function products(bool $fresh = false): array
    {
        if ($this->productsMemo !== null && !$fresh) {
            return $this->productsMemo;
        }
        $cacheFile = $this->cacheFile();
        if (!$fresh && $cacheFile && is_file($cacheFile) && time() - filemtime($cacheFile) < self::CACHE_TTL) {
            $data = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($data)) {
                return $this->productsMemo = $data;
            }
        }
        $docs = $this->fb->listDocuments($this->base() . '/products', $this->tok());
        $out = [];
        foreach ($docs as $id => $d) {
            $id = (string) $id;
            $p = ['id' => $id];
            foreach (self::PRODUCT_FIELDS as $f) {
                $p[$f] = trim((string) ($d[$f] ?? ''));
            }
            $p['added'] = (string) ($d['added'] ?? 'manually');
            $p['createdAt'] = (string) ($d['createdAt'] ?? '');
            $p['updatedAt'] = (string) ($d['UpdatedAt'] ?? '');
            $out[$id] = $p;
        }
        uasort($out, fn($a, $b) => strcmp($b['updatedAt'] ?: $b['createdAt'], $a['updatedAt'] ?: $a['createdAt']));
        if ($cacheFile) {
            @file_put_contents($cacheFile . '.tmp', json_encode($out, JSON_UNESCAPED_UNICODE));
            @rename($cacheFile . '.tmp', $cacheFile);
        }
        return $this->productsMemo = $out;
    }

    public function product(string $id): ?array
    {
        if ($id === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $id)) {
            return null;
        }
        $d = $this->fb->getDocument($this->base() . '/products/' . rawurlencode($id), $this->tok());
        if ($d === null) {
            return null;
        }
        $p = ['id' => $id];
        foreach (self::PRODUCT_FIELDS as $f) {
            $p[$f] = trim((string) ($d[$f] ?? ''));
        }
        $p['added'] = (string) ($d['added'] ?? 'manually');
        $p['createdAt'] = (string) ($d['createdAt'] ?? '');
        $p['updatedAt'] = (string) ($d['UpdatedAt'] ?? '');
        return $p;
    }

    /** Like the app's isModelNumberTaken(): compares normalized model numbers. */
    public function findByModel(string $model, string $excludeId = ''): ?array
    {
        $key = ProductImport::normalizeDocId($model);
        foreach ($this->products(true) as $id => $p) {
            if ((string) $id !== $excludeId && ProductImport::normalizeDocId($p['modelNumber']) === $key) {
                return $p;
            }
        }
        return null;
    }

    /** QR codes contain "<storeId>_<docId>" (app) — or a model number. */
    public function findByQr(string $raw): ?array
    {
        $key = trim($raw);
        $prefix = $this->storeId . '_';
        if (str_starts_with($key, $prefix)) {
            $key = substr($key, strlen($prefix));
        }
        if ($key === '') return null;
        if (preg_match('/^[A-Za-z0-9_\-]+$/', $key) && ($p = $this->product($key))) {
            return $p;
        }
        return $this->findByModel($key);
    }

    /** Adds a product the same way as the app's addProduct(): random id, upper-case model. */
    /**
     * Category spellings that mean the same thing → the one name to save and show.
     * Keys: letters and digits only, upper case (so "Build-in Hob", "BUILT IN HOBS" all match).
     */
    public const CATEGORY_ALIASES = [
        'BUILDINHOB'  => 'Built In Hob',
        'BUILDINHOBS' => 'Built In Hob',
        'BUILTINHOB'  => 'Built In Hob',
        'BUILTINHOBS' => 'Built In Hob',
    ];

    /** The one name for a category ("Build In Hob", "Built-in Hob" → "Built In Hob"); others unchanged. */
    public static function canonCategory(string $c): string
    {
        $c = trim($c);
        $k = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $c));
        return self::CATEGORY_ALIASES[$k] ?? $c;
    }

    /** Lower-case key for grouping and filtering categories (aliases count as one). */
    public static function categoryKey(string $c): string
    {
        return mb_strtolower(self::canonCategory($c));
    }

    /** A category list with aliases merged, order kept. */
    public static function mergeCategories(array $list): array
    {
        $out = [];
        foreach ($list as $c) {
            $c = self::canonCategory((string) $c);
            if ($c !== '' && !isset($out[mb_strtolower($c)])) $out[mb_strtolower($c)] = $c;
        }
        return array_values($out);
    }

    public function createProduct(array $data): string
    {
        if (isset($data['category'])) $data['category'] = self::canonCategory((string) $data['category']);
        $id = self::randomId();
        $fields = ['id' => $id, 'storeId' => $this->storeId] + $data + ['added' => 'manually'];
        $this->fb->commit([[
            'update' => ['name' => $this->fb->docName($this->docPath('products', $id)), 'fields' => FirebaseClient::encodeFields($fields)],
            'updateTransforms' => [
                ['fieldPath' => 'createdAt', 'setToServerValue' => 'REQUEST_TIME'],
                ['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME'],
            ],
            'currentDocument' => ['exists' => false],
        ]], $this->tok());
        $this->clearCache();
        return $id;
    }

    /** Like the app's updateProduct(): only product fields + UpdatedAt change. */
    public function updateProduct(string $id, array $data): void
    {
        if (isset($data['category'])) $data['category'] = self::canonCategory((string) $data['category']);
        $this->fb->commit([[
            'update' => ['name' => $this->fb->docName($this->docPath('products', $id)), 'fields' => FirebaseClient::encodeFields($data)],
            'updateMask' => ['fieldPaths' => array_keys($data)],
            'updateTransforms' => [['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
            'currentDocument' => ['exists' => true],
        ]], $this->tok());
        $this->clearCache();
    }

    /** Deletes products in batches of 400. Returns number deleted. */
    public function deleteProducts(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn($i) => preg_match('/^[A-Za-z0-9_\-]+$/', $i))));
        $n = 0;
        foreach (array_chunk($ids, 400) as $chunk) {
            $writes = array_map(fn($id) => ['delete' => $this->fb->docName($this->docPath('products', $id))], $chunk);
            $this->fb->commit($writes, $this->tok());
            $n += count($chunk);
        }
        $this->clearCache();
        return $n;
    }

    /**
     * Applies a price-list plan: creates new products and updates purchase /
     * selling / final price of existing ones. Batches of 200; returns counts.
     * @return array{created:int, updated:int, error:?string}
     */
    public function applyPriceList(array $new, array $changed): array
    {
        $created = 0; $updated = 0; $error = null;
        try {
            foreach (array_chunk($new, 200) as $chunk) {
                $writes = [];
                foreach ($chunk as $it) {
                    $p = ['docId' => ProductImport::normalizeDocId($it['modelNumber'])];
                    foreach (ProductImport::FIELDS as $f) $p[$f] = (string) ($it[$f] ?? '');
                    $writes[] = ProductImport::createWrite($this->fb, $this->storeId, $p);
                }
                $this->fb->commit($writes, $this->tok());
                $created += count($chunk);
            }
            foreach (array_chunk($changed, 200) as $chunk) {
                $writes = [];
                foreach ($chunk as $it) {
                    $data = ['purchasePrice' => $it['purchasePrice'], 'sellingPrice' => $it['sellingPrice'], 'finalPrice' => $it['finalPrice']];
                    if (!empty($it['catChange']) && trim((string) $it['category']) !== '') $data['category'] = (string) $it['category'];
                    $writes[] = [
                        'update' => ['name' => $this->fb->docName($this->docPath('products', $it['id'])), 'fields' => FirebaseClient::encodeFields($data)],
                        'updateMask' => ['fieldPaths' => array_keys($data)],
                        'updateTransforms' => [['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
                        'currentDocument' => ['exists' => true],
                    ];
                }
                $this->fb->commit($writes, $this->tok());
                $updated += count($chunk);
            }
        } catch (FirebaseException $e) {
            $error = $e->fbCode === 'PERMISSION_DENIED' ? 'Permission denied by Firebase.' : $e->getMessage();
        }
        $this->clearCache();
        return ['created' => $created, 'updated' => $updated, 'error' => $error];
    }

    /**
     * Renames the store. Writes only:
     *  - storeName
     *  - originalName  = the old name, but ONLY if originalName is missing or empty
     *                    (so it always keeps the name the super admin created)
     *  - StoreNameUpdatedAt = server time
     * The store is read fresh from Firebase, and the write only succeeds if the
     * store hasn't changed since that read (retried once).
     * @return bool false when the name is already the same (nothing written)
     */
    public function updateStoreName(string $name): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $doc = $this->fb->getDocumentWithMeta('stores/' . rawurlencode($this->storeId), $this->tok());
            if ($doc === null) throw new RuntimeException('Store not found.');
            $current = trim((string) ($doc['fields']['storeName'] ?? ''));
            $original = trim((string) ($doc['fields']['originalName'] ?? ''));
            if ($current === $name) return false;

            $data = ['storeName' => $name];
            if ($original === '' && $current !== '') $data['originalName'] = $current;

            $write = [
                'update' => [
                    'name' => $this->fb->docName('stores/' . $this->storeId),
                    'fields' => FirebaseClient::encodeFields($data),
                ],
                'updateMask' => ['fieldPaths' => array_keys($data)],
                'updateTransforms' => [['fieldPath' => 'StoreNameUpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
                'currentDocument' => $doc['updateTime'] !== '' ? ['updateTime' => $doc['updateTime']] : ['exists' => true],
            ];
            try {
                $this->fb->commit([$write], $this->tok());
                return true;
            } catch (FirebaseException $e) {
                // someone else changed the store between our read and write: read again once
                if ($attempt === 0 && in_array($e->fbCode, ['FAILED_PRECONDITION', 'ABORTED'], true)) continue;
                throw $e;
            }
        }
        return false;
    }

    // ===================================================== Brands/Categories

    /**
     * Catalog for 'brands' or 'categories', like the app's Manage Brands/Categories screens.
     * Returns defaults (with enabled flag), custom items, the merged enabled list, and
     * whether Firebase allowed reading each part.
     */
    public function catalog(string $type): array
    {
        $type = $type === 'categories' ? 'categories' : 'brands';
        $tok = $this->tok();
        $warnings = [];

        $defaults = [];
        try {
            $docs = $this->fb->listDocuments($type === 'brands' ? 'defaultBrands' : 'defaultCategories', $tok);
            foreach ($docs as $id => $d) {
                $n = trim((string) ($d['name'] ?? $id));
                if ($n !== '') $defaults[strtolower($n)] = $n;
            }
        } catch (FirebaseException $e) {
            $warnings[] = 'default list';
        }
        if (!$defaults) {
            foreach ($type === 'brands' ? self::FALLBACK_BRANDS : self::FALLBACK_CATEGORIES as $n) {
                $defaults[strtolower($n)] = $n;
            }
        }

        $disabled = [];
        try {
            $pref = $this->fb->getDocument($this->base() . '/catalogPreferences/' . $type, $tok);
            foreach ((array) ($pref['disabledDefaults'] ?? []) as $d) {
                $disabled[strtolower(trim((string) $d))] = true;
            }
        } catch (FirebaseException $e) {
            $warnings[] = 'on/off settings';
        }

        $custom = [];
        try {
            foreach ($this->fb->listDocuments($this->base() . '/' . $type, $tok) as $id => $d) {
                $n = trim((string) ($d['name'] ?? ''));
                if ($n === '') continue;
                $custom[] = ['id' => (string) $id, 'name' => $n, 'enabled' => ($d['isEnabled'] ?? true) !== false];
            }
        } catch (FirebaseException $e) {
            $warnings[] = 'custom items';
        }
        usort($custom, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        $defaultList = [];
        foreach ($defaults as $lower => $n) {
            $defaultList[] = ['name' => $n, 'enabled' => !isset($disabled[$lower])];
        }
        usort($defaultList, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        // mergeEnabledWithDefaults()
        $seen = [];
        $merged = [];
        foreach ($defaultList as $d) {
            if ($d['enabled'] && !isset($seen[strtolower($d['name'])])) { $seen[strtolower($d['name'])] = 1; $merged[] = $d['name']; }
        }
        foreach ($custom as $c) {
            if ($c['enabled'] && !isset($seen[strtolower($c['name'])])) { $seen[strtolower($c['name'])] = 1; $merged[] = $c['name']; }
        }
        usort($merged, 'strcasecmp');

        return ['defaults' => $defaultList, 'custom' => $custom, 'enabled' => $merged, 'warnings' => $warnings];
    }

    /** Turn a default brand/category on or off for this store (catalogPreferences.disabledDefaults). */
    public function setDefaultEnabled(string $type, string $name, bool $enabled, array $currentDisabledLower): void
    {
        $lower = strtolower(trim($name));
        $set = array_fill_keys($currentDisabledLower, true);
        if ($enabled) unset($set[$lower]); else $set[$lower] = true;
        $this->writePrefs($type, array_keys($set));
    }

    public function writePrefs(string $type, array $disabledLower): void
    {
        $this->fb->commit([[
            'update' => [
                'name' => $this->fb->docName($this->docPath('catalogPreferences', $type)),
                'fields' => FirebaseClient::encodeFields(['disabledDefaults' => array_values($disabledLower)]),
            ],
            'updateMask' => ['fieldPaths' => ['disabledDefaults']],
            'updateTransforms' => [['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
        ]], $this->tok());
    }

    public function addCustom(string $type, string $name): void
    {
        $this->fb->commit([[
            'update' => [
                'name' => $this->fb->docName($this->docPath($type, self::randomId())),
                'fields' => FirebaseClient::encodeFields(['name' => $name, 'isEnabled' => true]),
            ],
            'updateTransforms' => [
                ['fieldPath' => 'createdAt', 'setToServerValue' => 'REQUEST_TIME'],
                ['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME'],
            ],
            'currentDocument' => ['exists' => false],
        ]], $this->tok());
    }

    public function updateCustom(string $type, string $id, array $data): void
    {
        $this->fb->commit([[
            'update' => ['name' => $this->fb->docName($this->docPath($type, $id)), 'fields' => FirebaseClient::encodeFields($data)],
            'updateMask' => ['fieldPaths' => array_keys($data)],
            'updateTransforms' => [['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
            'currentDocument' => ['exists' => true],
        ]], $this->tok());
    }

    public function deleteCustom(string $type, string $id): void
    {
        $this->fb->commit([['delete' => $this->fb->docName($this->docPath($type, $id))]], $this->tok());
    }

    /**
     * One-off clean-up (temporary button on Brands & categories): every spelling in CATEGORY_ALIASES
     * becomes its one name, e.g. "Build In Hob" / "Built-in Hob" → "Built In Hob".
     *  - products: category rewritten (only that field + UpdatedAt), read fresh from Firebase
     *  - this store's own categories: renamed, or deleted when the right name already exists
     *  - a default category with another spelling: switched off for this store, and the right
     *    name added as a store category, so the app's lists show it too
     * Returns counts.
     */
    public function fixCategorySpellings(): array
    {
        $res = ['products' => 0, 'renamed' => 0, 'deleted' => 0, 'defaultsOff' => 0, 'added' => 0, 'enabled' => 0];

        // 1. products
        $writes = [];
        foreach ($this->products(true) as $p) {
            $raw = (string) $p['category'];
            $canon = self::canonCategory($raw);
            if ($canon === $raw || $raw === '') continue;
            $writes[] = [
                'update' => ['name' => $this->fb->docName($this->docPath('products', (string) $p['id'])), 'fields' => FirebaseClient::encodeFields(['category' => $canon])],
                'updateMask' => ['fieldPaths' => ['category']],
                'updateTransforms' => [['fieldPath' => 'UpdatedAt', 'setToServerValue' => 'REQUEST_TIME']],
                'currentDocument' => ['exists' => true],
            ];
        }
        foreach (array_chunk($writes, 200) as $chunk) {
            $this->fb->commit($chunk, $this->tok());
            $res['products'] += count($chunk);
        }

        // 2. + 3. categories
        $cat = $this->catalog('categories');
        $targets = array_values(array_unique(self::CATEGORY_ALIASES));
        $disabled = array_map(fn($d) => mb_strtolower($d['name']), array_filter($cat['defaults'], fn($d) => !$d['enabled']));
        $prefsChanged = false;
        foreach ($targets as $name) {
            $exactDefault = null; $exactCustom = null;
            foreach ($cat['defaults'] as $d) if ($d['name'] === $name) $exactDefault = $d;
            foreach ($cat['custom'] as $c) if ($c['name'] === $name) $exactCustom = $c;
            // store's own categories with another spelling
            foreach ($cat['custom'] as $c) {
                if ($c['name'] === $name || self::canonCategory($c['name']) !== $name) continue;
                if ($exactCustom) {
                    $this->deleteCustom('categories', $c['id']);
                    $res['deleted']++;
                } else {
                    $this->updateCustom('categories', $c['id'], ['name' => $name, 'isEnabled' => true]);
                    $exactCustom = ['id' => $c['id'], 'name' => $name, 'enabled' => true];
                    $res['renamed']++;
                }
            }
            // default categories with another spelling
            $hadWrongDefault = false;
            foreach ($cat['defaults'] as $d) {
                if ($d['name'] === $name || self::canonCategory($d['name']) !== $name) continue;
                if ($d['enabled']) {
                    $hadWrongDefault = true;
                    $disabled[] = mb_strtolower($d['name']);
                    $prefsChanged = true;
                    $res['defaultsOff']++;
                }
            }
            $shown = ($exactDefault && $exactDefault['enabled']) || ($exactCustom && $exactCustom['enabled']);
            if ($hadWrongDefault && !$shown) {
                if ($exactCustom) {
                    $this->updateCustom('categories', $exactCustom['id'], ['isEnabled' => true]);
                    $res['enabled']++;
                } else {
                    $this->addCustom('categories', $name);
                    $res['added']++;
                }
            }
        }
        if ($prefsChanged) $this->writePrefs('categories', array_values(array_unique($disabled)));
        $this->clearCache();
        return $res;
    }

    // ============================================================ Helpers

    /** 20-char id like Firestore's auto ids (.doc()). */
    public static function randomId(): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $id = '';
        for ($i = 0; $i < 20; $i++) {
            $id .= $chars[random_int(0, 61)];
        }
        return $id;
    }

    private function cacheFile(): ?string
    {
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0700, true)) {
            return null;
        }
        if (!is_writable($this->cacheDir)) {
            return null;
        }
        return $this->cacheDir . '/products_' . sha1($this->storeId) . '.json';
    }

    public function clearCache(): void
    {
        $this->productsMemo = null;
        $f = $this->cacheFile();
        if ($f && is_file($f)) @unlink($f);
    }

    /** "1234.5" -> "₹1,234.50", "₹25,490" stays readable. */
    public static function money(string $v): string
    {
        $n = ProductImport::cleanPrice($v);
        if ($n === '' || !is_numeric($n)) return $v === '' ? '–' : $v;
        $f = (float) $n;
        return '₹' . self::inr($f, $f == floor($f) ? 0 : 2);
    }

    /** Indian digit grouping: 1234567 -> 12,34,567 */
    public static function inr(float $f, int $dec = 0): string
    {
        $neg = $f < 0; $f = abs($f);
        $s = number_format($f, $dec, '.', '');
        [$int, $frac] = array_pad(explode('.', $s), 2, '');
        if (strlen($int) > 3) {
            $last3 = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest . ',' . $last3;
        }
        return ($neg ? '-' : '') . $int . ($frac !== '' ? '.' . $frac : '');
    }

    public static function numeric(string $v): float
    {
        $n = ProductImport::cleanPrice($v);
        return is_numeric($n) ? (float) $n : 0.0;
    }
}
