<?php
namespace App\Services;

use App\Models\Database;
use App\Support\StorePriceTarget;

class ProductCacheService {
    private $db;
    private $api;
    private $storeHash;
    private $verificationQueue;
    private $taxRatesByClass = null;
    private $taxRatesLoaded = false;
    private ?ProductCategoryIndex $categoryIndex = null;
    private $productsCacheHasVariantSortId = null;
    private ?string $promotionPriceTarget = null;
    
    // Konstanta za veličinu batch-a. MySQL obično odlično rukuje sa 1000-5000.
    private const DB_BATCH_SIZE = 100;
    private const CUSTOM_FIELD_INDEX_BACKFILL_BATCH_SIZE = 500;
    
    public function __construct(Database $db = null, ?BigCommerceAPI $api = null) {
        $this->db = $db ?? Database::getInstance();
        
        // Store hash se sada dobija iz deljene DB instance
        $this->storeHash = $this->db->getStoreContext();
        
        if (!$this->storeHash) {
            throw new \Exception("Store context required for ProductCacheService");
        }
        $this->ensureProductsCacheSchema();
        $this->ensureCustomFieldFilterIndexSchema();
        $this->ensureCustomFieldFilterIndexData();
        $this->categoryIndex = new ProductCategoryIndex($this->db, $this->storeHash);
        $this->api = $api ?? new BigCommerceAPI();
    }
    
    public function fullSync() {
        $started = microtime(true);
        $report = $this->refreshCatalog(true);
        echo "Catalog refresh complete. Updated {$report['updated']} items in {$report['pages_fetched']} pages.\n";
        return ['total'=>$report['updated'],'success'=>$report['updated'],'errors'=>0,'duration'=>round(microtime(true)-$started,2)];
    }

    /**
     * Keširanje proizvoda masovnim unosom (Batch Insertion)
     * * @param array $products Array proizvoda iz BigCommerce API-ja
     */
    public function batchCacheProducts($products) {
        if (empty($products)) {
            return;
        }

        $sqlTemplate = "INSERT INTO products_cache 
            (id, store_hash, product_id, variant_id, type, name, sku, price, sale_price, price_inherited, cost_price, retail_price, tax_class_id, tax_rate, weight,
             inventory_level, inventory_warning_level, brand_id, brand_name, 
             categories, is_visible, is_featured, availability, `condition`, 
             option_values, date_created, date_modified, custom_fields, images, cached_at)
             VALUES ";
             
        $rowPlaceholders = '(' . implode(',',array_fill(0,30,'?')) . ')';
        $params = [];
        $now = date('Y-m-d H:i:s');
        
        // Inicijalizacija PriceLogger-a i provera da li je Omnibus modul aktivan
        $priceLogger = new PriceLogger($this->db);
        $storeConfig = $this->db->fetchOne("SELECT enable_omnibus, currency FROM bigcommerce_stores WHERE store_hash = ?", [$this->storeHash]);
        
        // Niz za grupno logovanje cena
        $pricesToLog = [];
        $initialPricesToSeed = [];
        $taxRatesByClass = $this->getStoreTaxRatesByClass();
        $parentPricing = $this->usesParentPromotionPricing();
        
        foreach ($products as $product) {
            $parentProvenance = $parentPricing && (float)($product['sale_price'] ?? 0) > 0
                ? $this->parentPromotionProvenance((int)$product['id'], $product['sale_price']) : [];
            // --- 1. Keširanje osnovnog proizvoda ---
            $compositeId = $this->generateCompositeId($product['id'], null);
            $taxClassId = $this->normalizeTaxClassId($product['tax_class_id'] ?? null);
            $taxRate = $this->resolveProductTaxRate($taxRatesByClass, $taxClassId);

            
            // Priprema parametara za jedan red (mora biti striktan redosled)
            $paramsRow = [
                $compositeId,
                $this->storeHash,
                $product['id'],
                null, // variant_id je NULL za osnovni proizvod
                'product', // type
                $product['name'],
                $product['sku'] ?? null,
                $product['price'] ?? null,
                $product['sale_price'] ?? null,
                null,
                $product['cost_price'] ?? null,
                $product['retail_price'] ?? null,
                $taxClassId,
                $taxRate,
                $product['weight'] ?? null,
                $product['inventory_level'] ?? 0,
                $product['inventory_warning_level'] ?? 0,
                $product['brand_id'] ?? null,
                $product['brand_name'] ?? null,
                json_encode($product['categories'] ?? []),
                (int)($product['is_visible'] ?? false),
                (int)($product['is_featured'] ?? false),
                $product['availability'] ?? 'available',
                $product['condition'] ?? 'new',
                null, // option_values su samo za varijante
                $this->catalogTimestamp($product['date_created'] ?? null),
                $this->catalogTimestamp($product['date_modified'] ?? null),
                json_encode($product['custom_fields'] ?? []),
                json_encode($product['images'] ?? []),
                $now // Postavljamo cached_at na trenutno vreme
            ];
            array_push($params, ...$paramsRow);

            // Priprema cene osnovnog proizvoda za grupno logovanje
            $effectiveProductPrice = $this->getEffectivePrice($product['price'] ?? null, $product['sale_price'] ?? null);
            if ($storeConfig && $storeConfig['enable_omnibus'] && $effectiveProductPrice !== null && $effectiveProductPrice > 0) {
                $initialProductPrice = $this->getInitialHistoryPrice($product['price'] ?? null, $product['sale_price'] ?? null);
                if ($initialProductPrice !== null && $initialProductPrice > 0) {
                    $initialPricesToSeed[] = [
                        'product_id' => (int)$product['id'],
                        'variant_id' => null,
                        'price' => $initialProductPrice,
                        'currency' => $storeConfig['currency'] ?? 'USD',
                        'recorded_at' => $this->buildInitialHistoryRecordedAt($now),
                    ];
                }

                $pricesToLog[] = [
                    'product_id' => (int)$product['id'],
                    'variant_id' => null,
                    'price' => $effectiveProductPrice,
                    'currency' => $storeConfig['currency'] ?? 'USD'
                ] + $parentProvenance;
            }

            // --- 2. Keširanje varijanti (ako postoje) ---
            if (!empty($product['variants'])) {
                // --- ISPRAVKA: Logika za preskakanje "lažnih" varijanti ---
                // Ako proizvod ima samo jednu varijantu i ta varijanta nema 'option_values',
                // to znači da je u pitanju jednostavan proizvod bez opcija. BigCommerce ga i dalje
                // vraća unutar 'variants' niza. Preskačemo obradu da ne bismo upisali dupli
                // red u bazu, jer su osnovni podaci već obrađeni u koraku #1.
                $isSimpleProduct = count($product['variants']) === 1 && empty($product['variants'][0]['option_values']);

                if (!$isSimpleProduct) {
                    foreach ($product['variants'] as $variant) {
                        $compositeId = $this->generateCompositeId($product['id'], $variant['id']);

                        
                        // Varijanta može imati svoju cenu, ili nasleđuje cenu od osnovnog proizvoda
                        $variantPrice = $variant['price'] ?? $product['price'];
                        $inheritedSalePrice = !isset($variant['price']) && empty($variant['sale_price'])
                            ? ($product['sale_price'] ?? null) : null;
                        $effectiveVariantPrice = $this->getEffectivePrice($variantPrice,
                            $inheritedSalePrice ?? ($variant['sale_price'] ?? null));

                        // Konstrukcija imena varijante, npr. "Majica (Boja: Plava, Veličina: L)"
                        $variantName = $product['name'];
                        $optionStrings = [];
                        if (!empty($variant['option_values'])) {
                            foreach ($variant['option_values'] as $option) {
                                $optionStrings[] = $option['label'];
                            }
                        }
                        if(!empty($optionStrings)) {
                            $variantName .= ' (' . implode(', ', $optionStrings) . ')';
                        }

                        $paramsRow = [
                            $compositeId,
                            $this->storeHash,
                            $product['id'],
                            $variant['id'],
                            'variant', // type
                            $variantName,
                            $variant['sku'] ?? null,
                            $variantPrice,
                            $variant['sale_price'] ?? null,
                            !isset($variant['price']) ? 1 : 0,
                            $variant['cost_price'] ?? null,
                            $variant['retail_price'] ?? null,
                            $taxClassId,
                            $taxRate,
                            $variant['weight'] ?? $product['weight'],
                            $variant['inventory_level'] ?? 0,
                            $variant['inventory_warning_level'] ?? 0,
                            $product['brand_id'] ?? null,
                            $product['brand_name'] ?? null,
                            json_encode($product['categories'] ?? []),
                            (int)($product['is_visible'] ?? false),
                            (int)($product['is_featured'] ?? false),
                            $product['availability'] ?? 'available',
                            $product['condition'] ?? 'new',
                            json_encode($variant['option_values'] ?? []),
                            $this->catalogTimestamp($product['date_created'] ?? null),
                            $this->catalogTimestamp($product['date_modified'] ?? null),
                            json_encode($product['custom_fields'] ?? []), // Varijante dele custom fields sa parentom
                            json_encode(isset($variant['image_url']) && !empty($variant['image_url']) ? [['url_standard' => $variant['image_url']]] : $product['images'] ?? []),
                            $now
                        ];
                        array_push($params, ...$paramsRow);

                        // Priprema cene varijante za grupno logovanje
                        if ($storeConfig && $storeConfig['enable_omnibus'] && $effectiveVariantPrice !== null && $effectiveVariantPrice > 0) {
                            $initialVariantPrice = $this->getInitialHistoryPrice($variantPrice,
                                $inheritedSalePrice ?? ($variant['sale_price'] ?? null));
                            if ($initialVariantPrice !== null && $initialVariantPrice > 0) {
                                $initialPricesToSeed[] = [
                                    'product_id' => (int)$product['id'],
                                    'variant_id' => (int)$variant['id'],
                                    'price' => $initialVariantPrice,
                                    'currency' => $storeConfig['currency'] ?? 'USD',
                                    'recorded_at' => $this->buildInitialHistoryRecordedAt($now),
                                ];
                            }

                            $pricesToLog[] = [
                                'product_id' => (int)$product['id'],
                                'variant_id' => (int)$variant['id'],
                                'price' => $effectiveVariantPrice,
                                'currency' => $storeConfig['currency'] ?? 'USD'
                                ] + ($inheritedSalePrice !== null ? $parentProvenance : []);
                        }
                    }
                }
            }
        }

        foreach (array_chunk($params, 250 * 30) as $chunk) {
            $rows = intdiv(count($chunk), 30);
            $sql = $sqlTemplate . implode(', ', array_fill(0, $rows, $rowPlaceholders)) . "
             ON DUPLICATE KEY UPDATE
             name = VALUES(name),
             sku = VALUES(sku),
             price = VALUES(price),
             sale_price = VALUES(sale_price),
             price_inherited = VALUES(price_inherited),
             cost_price = VALUES(cost_price),
             retail_price = VALUES(retail_price),
             tax_class_id = VALUES(tax_class_id),
             tax_rate = VALUES(tax_rate),
             weight = VALUES(weight),
             inventory_level = VALUES(inventory_level),
             inventory_warning_level = VALUES(inventory_warning_level),
             brand_id = VALUES(brand_id),
             brand_name = VALUES(brand_name),
             categories = VALUES(categories),
             is_visible = VALUES(is_visible),
             is_featured = VALUES(is_featured),
             availability = VALUES(availability),
             `condition` = VALUES(`condition`),
             option_values = VALUES(option_values),
             date_created = VALUES(date_created),
             date_modified = VALUES(date_modified),
             custom_fields = VALUES(custom_fields),
             images = VALUES(images),
             cached_at = NOW()";
            if ($this->categoryIndex && $this->categoryIndex->available()) {
                $cacheIds = array_column(array_chunk($chunk, 30), 0);
                $this->db->transaction(function () use ($sql, $chunk, $cacheIds): void {
                    $this->db->query($sql, $chunk);
                    $this->categoryIndex->refreshRows($cacheIds);
                });
            } else {
                $this->db->query($sql, $chunk);
            }
        }
        $this->syncCustomFieldFilterIndex($products);

        if ($storeConfig && $storeConfig['enable_omnibus'] && !empty($initialPricesToSeed)) {
            foreach (array_chunk($initialPricesToSeed, 250) as $chunk) {
                $priceLogger->seedInitialPriceHistoryBatch($this->storeHash, $chunk);
            }
        }

        // --- 3. Grupni upis svih prikupljenih cena ---
        if ($storeConfig && $storeConfig['enable_omnibus'] && !empty($pricesToLog)) {
            foreach (array_chunk($pricesToLog, 250) as $chunk) {
                $priceLogger->logPricesBatch($this->storeHash, $chunk);
            }
        }
        $this->queueMissingVariantChecks($products);
    }
    
    private function catalogTimestamp(?string $value): ?string {
        if (!$value) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        return (new \DateTimeImmutable($value,$utc))->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    private function queueMissingVariantChecks(array $products): void {
        $observed = [];
        foreach ($products as $product) {
            if (isset($product['variants']) && is_array($product['variants'])) {
                $observed[$product['id']] = array_fill_keys(array_column($product['variants'], 'id'), true);
            }
        }
        if (!$observed) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($observed), '?'));
        $rows = $this->db->fetchAll(
            "SELECT product_id, variant_id FROM products_cache WHERE store_hash = ? AND type = 'variant'
             AND product_id IN ($placeholders)", array_merge([$this->storeHash], array_keys($observed))
        );
        $suspect = [];
        foreach ($rows as $row) {
            if (!isset($observed[$row['product_id']][$row['variant_id']])) {
                $suspect[$row['product_id']] = true;
            }
        }
        if ($suspect) {
            $queue = $this->verificationQueue ??= new QueueService($this->storeHash);
            foreach (array_keys($suspect) as $id) {
                if ($this->usesParentPromotionPricing()) {
                    $this->db->query('UPDATE products_cache SET variant_roster_verified=0
                        WHERE store_hash=? AND product_id=? AND variant_id IS NULL', [$this->storeHash, $id]);
                }
                $queue->queueVariantVerification($id);
            }
        }
    }

    public function verifyProductVariants(int $productId): int {
        $scope = [$this->storeHash, $productId];
        // Snapshot the candidates before the GET; a concurrently added row is not a deletion candidate.
        $local = $this->db->fetchAll(
            "SELECT variant_id FROM products_cache WHERE store_hash = ? AND product_id = ? AND type = 'variant'
             UNION SELECT variant_id FROM promotion_products WHERE store_hash = ? AND product_id = ? AND variant_id IS NOT NULL",
            array_merge($scope, $scope)
        );
        if (!$local && !$this->usesParentPromotionPricing()) {
            return 0;
        }
        $remoteIds = $this->api->getCompleteVariantIds($productId);
        $localIds = array_map('intval', array_column($local, 'variant_id'));
        if ($this->usesParentPromotionPricing() && array_diff($remoteIds, $localIds)) {
            throw new \RuntimeException("Missing cached variants for product {$productId}");
        }
        $missing = array_diff($localIds, $remoteIds);
        if (!$missing) {
            if ($this->usesParentPromotionPricing()) {
                $this->db->query('UPDATE products_cache SET variant_roster_verified=1
                    WHERE store_hash=? AND product_id=? AND variant_id IS NULL', [$this->storeHash, $productId]);
            }
            return 0;
        }

        $archive = new PromotionArchiveService($this->db, $this->storeHash);
        $removed = 0;
        $affectedPromotions = [];
        sort($missing, SORT_NUMERIC);
        $this->db->beginTransaction();
        try {
            foreach ($missing as $variantId) {
                $params = [$this->storeHash, $productId, $variantId];
                $key = 'store_hash = ? AND product_id = ? AND variant_id = ?';
                $cache = $this->db->fetchOne("SELECT id AS cache_id, name, sku, price, sale_price FROM products_cache
                    WHERE $key AND type = 'variant' FOR UPDATE", $params);
                $owners = $this->db->fetchAll("SELECT * FROM promotion_products WHERE $key FOR UPDATE", $params);
                foreach ($owners as $owner) {
                    $affectedPromotions[(int)$owner['promotion_id']] = true;
                    $archive->recordRemovedItems((int)$owner['promotion_id'], [$owner + ($cache ?: [])], 'variant_removed_from_catalog');
                }
                if ($owners) {
                    $this->db->query("DELETE FROM promotion_products WHERE $key", $params);
                }
                if ($cache) {
                    $this->db->query("DELETE FROM products_cache WHERE $key AND type = 'variant'", $params);
                    $this->categoryIndex?->deleteRow($cache['cache_id']);
                }
                if ($owners || $cache) {
                    $removed++;
                }
            }
            foreach (array_keys($affectedPromotions) as $promotionId) {
                $archive->markCleanupCompleted($promotionId);
            }
            if ($this->usesParentPromotionPricing()) {
                $this->db->query('UPDATE products_cache SET variant_roster_verified=1
                    WHERE store_hash=? AND product_id=? AND variant_id IS NULL', [$this->storeHash, $productId]);
            }
            // Verification only reads the catalog. Schedule field cleanup atomically with the last removal.
            if ($affectedPromotions) {
                $this->db->query(
                    "INSERT INTO sync_jobs (store_hash, job_type, payload, total_items, status, attempts, created_at)
                     SELECT ?, 'cleanup_promotion_field', ?, 1, 'pending', 0, NOW()
                     WHERE NOT EXISTS (SELECT 1 FROM promotion_products WHERE store_hash = ? AND product_id = ?)",
                    [$this->storeHash, json_encode(['product_ids' => [$productId]]), $this->storeHash, $productId]
                );
            }
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
        return $removed;
    }

    /**
     * Direktno ažurira app-managed sale_price u lokalnom kešu bez API poziva.
     * Catalog price ostaje vrednost koju je keš poslednji put dobio od BigCommerce-a.
     */
    public function updatePriceCacheDirectly(array $updates) {
        if (empty($updates)) return;

        $storeConfig = $this->db->fetchOne(
            "SELECT enable_omnibus, currency FROM bigcommerce_stores WHERE store_hash = ?",
            [$this->storeHash]
        );
        $regularPricesByKey = $storeConfig && $storeConfig['enable_omnibus']
            ? $this->getRegularPricesForCacheUpdates($updates)
            : [];

        // IZMENA: Ažuriranje se sada radi na osnovu product_id i variant_id
        foreach ($updates as $update) {
            // Ako je sale_price null, u bazu upisujemo NULL (ili 0 zavisno od strukture, ovde NULL)
            // Ali pazi: products_cache tabela treba da dozvoli NULL za sale_price.
            // Ako API update šalje 0 za brisanje, ovde možemo staviti 0 ili NULL.
            $salePrice = $update['sale_price'] ?? null;
            if ($salePrice === 0 || $salePrice === 0.0) $salePrice = null;
            $observedAt = $this->normalizeObservedAt($update['recorded_at'] ?? ($update['observed_at'] ?? null));

            if ($observedAt !== null) {
                $this->db->query(
                    "UPDATE products_cache SET sale_price = ?, cached_at = ?
                     WHERE product_id = ? AND variant_id <=> ? AND store_hash = ?",
                    [
                        $salePrice,
                        $observedAt,
                        $update['product_id'],
                        $update['variant_id'] ?? null,
                        $this->storeHash
                    ]
                );
                continue;
            }

            $this->db->query(
                "UPDATE products_cache SET sale_price = ?, cached_at = NOW()
                 WHERE product_id = ? AND variant_id <=> ? AND store_hash = ?",
                [
                    $salePrice,           // Nova akcijska cena (ili null)
                    $update['product_id'],
                    $update['variant_id'] ?? null, // Koristimo <=> pa je null bezbedno
                    $this->storeHash
                ]
            );
        }

        if (!$storeConfig || !$storeConfig['enable_omnibus']) {
            return;
        }

        $pricesToLog = [];
        foreach ($updates as $update) {
            $key = $this->buildCacheUpdateKey(
                (int)$update['product_id'],
                $update['variant_id'] ?? null
            );
            $regularPrice = $regularPricesByKey[$key]
                ?? (isset($update['price']) && is_numeric($update['price']) ? (float)$update['price'] : null);
            $effectivePrice = $this->getEffectivePrice($regularPrice, $update['sale_price'] ?? null);
            if ($effectivePrice === null || $effectivePrice <= 0) {
                continue;
            }

            $logRow = [
                'product_id' => (int)$update['product_id'],
                'variant_id' => $this->normalizeVariantId($update['variant_id'] ?? null),
                'price' => $effectivePrice,
                'currency' => $storeConfig['currency'] ?? 'USD',
            ];
            if (($update['variant_id'] ?? null) === null && $this->usesParentPromotionPricing()) {
                $logRow += $this->parentPromotionProvenance((int)$update['product_id'], $update['sale_price'] ?? null);
            }

            $observedAt = $this->normalizeObservedAt($update['recorded_at'] ?? ($update['observed_at'] ?? null));
            if ($observedAt !== null) {
                $logRow['recorded_at'] = $observedAt;
            }

            $pricesToLog[] = $logRow;
        }

        if ($this->usesParentPromotionPricing()) {
            foreach ($updates as $update) {
                if (($update['variant_id'] ?? null) !== null) continue;
                $variants = $this->db->fetchAll('SELECT variant_id, price FROM products_cache
                    WHERE store_hash=? AND product_id=? AND variant_id IS NOT NULL
                    AND price_inherited=1 AND (sale_price IS NULL OR sale_price<=0)',
                    [$this->storeHash, (int)$update['product_id']]);
                $provenance = $this->parentPromotionProvenance((int)$update['product_id'], $update['sale_price'] ?? null);
                $observedAt = $this->normalizeObservedAt($update['recorded_at'] ?? ($update['observed_at'] ?? null));
                if ($observedAt !== null) {
                    $this->db->query('UPDATE products_cache SET cached_at=? WHERE store_hash=? AND product_id=?
                        AND variant_id IS NOT NULL AND price_inherited=1 AND (sale_price IS NULL OR sale_price<=0)',
                        [$observedAt, $this->storeHash, (int)$update['product_id']]);
                } else {
                    $this->db->query('UPDATE products_cache SET cached_at=NOW() WHERE store_hash=? AND product_id=?
                        AND variant_id IS NOT NULL AND price_inherited=1 AND (sale_price IS NULL OR sale_price<=0)',
                        [$this->storeHash, (int)$update['product_id']]);
                }
                foreach ($variants as $variant) {
                    $price = $this->getEffectivePrice($variant['price'], $update['sale_price'] ?? null);
                    if ($price === null || $price <= 0) continue;
                    $log = [
                        'product_id' => (int)$update['product_id'],
                        'variant_id' => (int)$variant['variant_id'],
                        'price' => $price,
                        'currency' => $storeConfig['currency'] ?? 'USD',
                    ] + $provenance;
                    if ($observedAt !== null) $log['recorded_at'] = $observedAt;
                    $pricesToLog[] = $log;
                }
            }
        }

        if (!empty($pricesToLog)) {
            $priceLogger = new PriceLogger($this->db);
            $priceLogger->logPricesBatch($this->storeHash, $pricesToLog);
        }
    }
    
    // --------------------------------------------------------------------------------------------------
    // OSTATAK KODA JE ISTI KAO PRETHODNO
    // --------------------------------------------------------------------------------------------------

    public function getProductsByFilters($filters = [], $limit = null, $offset = 0, array $options = []) {
        if ($this->usesParentPromotionPricing()) {
            $params = [];
            $sql = 'SELECT parent.* FROM products_cache parent WHERE ' . $this->buildParentPromotionPredicate(
                $filters, (string)($options['search'] ?? ''), $params
            );
            $cursor = $this->normalizeCursor($options['cursor'] ?? null);
            if ($cursor !== null) {
                $sql .= ' AND parent.product_id > ?';
                $params[] = $cursor['product_id'];
            }
            $sql .= ' ORDER BY parent.product_id ASC';
            if ($limit !== null) {
                $sql .= ' LIMIT ' . (int)$limit;
                if ($offset > 0 && $cursor === null) $sql .= ' OFFSET ' . (int)$offset;
            }
            return $this->db->fetchAll($sql, $params);
        }
        $sql = "SELECT pc.* FROM products_cache pc WHERE pc.store_hash = ?";
        $params = [$this->storeHash];

        $sql .= $this->buildFilterQuery($filters, $params);

        $sql .= $this->buildSearchFilter((string)($options['search'] ?? ''), $params);

        $cursor = $this->normalizeCursor($options['cursor'] ?? null);
        if ($cursor !== null) {
            $sortExpression = $this->variantSortExpression();
            $sql .= " AND (
                pc.product_id > ?
                OR (pc.product_id = ? AND {$sortExpression} > ?)
                OR (pc.product_id = ? AND {$sortExpression} = ? AND pc.id > ?)
            )";
            $params[] = $cursor['product_id'];
            $params[] = $cursor['product_id'];
            $params[] = $cursor['variant_sort_id'];
            $params[] = $cursor['product_id'];
            $params[] = $cursor['variant_sort_id'];
            $params[] = $cursor['id'];
        }

        $sql .= " ORDER BY pc.product_id ASC, " . $this->variantSortExpression() . " ASC, pc.id ASC";

        if ($limit !== null) {
            $sql .= " LIMIT " . (int)$limit;
            if ($offset > 0 && $cursor === null) {
                $sql .= " OFFSET " . (int)$offset;
            }
        }
        
        $started = microtime(true);
        $rows = $this->db->fetchAll($sql, $params);
        $elapsed = microtime(true) - $started;
        if ($elapsed >= 2) {
            \App\Support\OperationalLog::write('slow', [
                'operation' => 'product_filters', 'store_hash' => $this->storeHash,
                'duration_ms' => round($elapsed * 1000), 'rows' => count($rows),
                'filters' => count((array)$filters),
            ]);
        }
        return $rows;
    }

    public function getCacheStats() {
        return [
            'total_products' => $this->db->fetchOne(
                "SELECT COUNT(*) as cnt FROM products_cache WHERE store_hash = ?", 
                [$this->storeHash]
            )['cnt'],
            'visible_products' => $this->db->fetchOne(
                "SELECT COUNT(*) as cnt FROM products_cache WHERE store_hash = ? AND is_visible = 1", 
                [$this->storeHash]
            )['cnt'],
            'last_cached' => $this->db->fetchOne(
                "SELECT MAX(cached_at) as last FROM products_cache WHERE store_hash = ?", 
                [$this->storeHash]
            )['last']
        ];
    }

    public function getFilterStats($filters = []): array {
        if ($this->usesParentPromotionPricing()) {
            $params = [];
            $where = $this->buildParentPromotionPredicate($filters, '', $params);
            $row = $this->db->fetchOne("SELECT COUNT(*) AS total_products,
                COALESCE(SUM(parent.inventory_level),0) AS total_inventory,
                COALESCE(SUM(parent.price),0) AS total_value,
                COALESCE(AVG(parent.price),0) AS average_price,
                SUM(CASE WHEN parent.is_visible=1 THEN 1 ELSE 0 END) AS visible_products,
                SUM(CASE WHEN parent.is_featured=1 THEN 1 ELSE 0 END) AS featured_products
                FROM products_cache parent WHERE $where", $params) ?: [];
            return [
                'total_products' => (int)($row['total_products'] ?? 0),
                'total_inventory' => (int)($row['total_inventory'] ?? 0),
                'total_value' => round((float)($row['total_value'] ?? 0), 2),
                'average_price' => round((float)($row['average_price'] ?? 0), 2),
                'visible_products' => (int)($row['visible_products'] ?? 0),
                'featured_products' => (int)($row['featured_products'] ?? 0),
            ];
        }
        $filters = PromotionFilters::from($filters);
        $forceIndex = $filters->groups() === [] && $filters->exclusions() === []
            ? " FORCE INDEX (idx_store_filter_stats)"
            : "";
        $sql = "SELECT COUNT(*) AS total_products,
                       COALESCE(SUM(pc.inventory_level), 0) AS total_inventory,
                       COALESCE(SUM(pc.price), 0) AS total_value,
                       COALESCE(AVG(pc.price), 0) AS average_price,
                       SUM(CASE WHEN pc.is_visible = 1 THEN 1 ELSE 0 END) AS visible_products,
                       SUM(CASE WHEN pc.is_featured = 1 THEN 1 ELSE 0 END) AS featured_products
                FROM products_cache pc{$forceIndex}
                WHERE pc.store_hash = ?";
        $params = [$this->storeHash];
        $sql .= $this->buildFilterQuery($filters, $params);

        $row = $this->db->fetchOne($sql, $params) ?: [];

        return [
            'total_products' => (int)($row['total_products'] ?? 0),
            'total_inventory' => (int)($row['total_inventory'] ?? 0),
            'total_value' => round((float)($row['total_value'] ?? 0), 2),
            'average_price' => round((float)($row['average_price'] ?? 0), 2),
            'visible_products' => (int)($row['visible_products'] ?? 0),
            'featured_products' => (int)($row['featured_products'] ?? 0),
        ];
    }
    
    public function syncModifiedProducts(): array {
        return $this->refreshCatalog(false);
    }

    private function refreshCatalog(bool $full): array {
        $lock = 'catalog:' . sha1($this->storeHash);
        if (empty($this->db->fetchOne("SELECT GET_LOCK(?, 0) AS acquired", [$lock])['acquired'])) {
            throw new \RuntimeException('Catalog refresh already running.');
        }
        try {
            $state = $this->db->fetchOne("SELECT catalog_synced_until, UTC_TIMESTAMP() AS upper_bound
                FROM bigcommerce_stores WHERE store_hash=?", [$this->storeHash]);
            if (!$state) {
                throw new \RuntimeException('Store not found');
            }
            $utc = new \DateTimeZone('UTC');
            $end = new \DateTimeImmutable($state['upper_bound'], $utc);
            $start = !$full && $state['catalog_synced_until']
                ? (new \DateTimeImmutable($state['catalog_synced_until'], $utc))->modify('-10 minutes') : null;
            $filters = ['include' => 'variants,images,custom_fields', 'date_modified:max' => $end->format(DATE_ATOM)];
            if ($start) {
                $filters['date_modified:min'] = $start->format(DATE_ATOM);
            }
            $pages = $count = 0;
            $this->api->eachProductPage($filters, function (array $products) use (&$pages, &$count, $full) {
                $pages++;
                foreach (array_chunk($products, self::DB_BATCH_SIZE) as $chunk) {
                    $this->batchCacheProducts($chunk);
                    $count += count($chunk);
                }
                if ($full) {
                    echo "Page {$pages} complete. Cached {$count} products.\n";
                }
            });
            $this->db->query('UPDATE bigcommerce_stores SET catalog_synced_until=? WHERE store_hash=?',
                [$state['upper_bound'], $this->storeHash]);
            return ['updated' => $count, 'pages_fetched' => $pages, 'errors' => 0,
                'window_start' => $start?->format(DATE_ATOM), 'window_end' => $end->format(DATE_ATOM)];
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function clearCache() {
        $lock = 'catalog:' . sha1($this->storeHash);
        if (empty($this->db->fetchOne('SELECT GET_LOCK(?,0) AS acquired',[$lock])['acquired'])) {
            throw new \RuntimeException('Catalog refresh already running.');
        }
        try {
            $categoryIndex = $this->categoryIndex?->available();
            $this->db->beginTransaction();
            try {
                $this->db->query('UPDATE bigcommerce_stores SET catalog_synced_until=NULL WHERE store_hash=?', [$this->storeHash]);
                $this->db->query("DELETE FROM products_cache WHERE store_hash = ?", [$this->storeHash]);
                $this->db->query("DELETE FROM product_custom_field_index WHERE store_hash = ?", [$this->storeHash]);
                if ($categoryIndex) {
                    $this->db->query("DELETE FROM product_category_index WHERE store_hash = ?", [$this->storeHash]);
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollback();
                throw $e;
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)',[$lock]);
        }
        return true;
    }

    private function getStoreTaxRatesByClass(): ?array {
        if ($this->taxRatesLoaded) {
            return $this->taxRatesByClass;
        }

        $this->taxRatesLoaded = true;

        try {
            $settings = $this->api->getTaxSettings();
            $taxZoneId = $settings['store_tax_zone_id']
                ?? $settings['guest_shopper_tax_zone_id']
                ?? null;

            if (!$taxZoneId) {
                $this->taxRatesByClass = null;
                return $this->taxRatesByClass;
            }

            $taxRates = $this->api->getTaxRates(['tax_zone_id:in' => (int)$taxZoneId]);
            $this->taxRatesByClass = $this->buildTaxRatesByClass($taxRates);
        } catch (\Exception $e) {
            error_log("Unable to fetch BigCommerce tax rates for store {$this->storeHash}: " . $e->getMessage());
            $this->taxRatesByClass = null;
        }

        return $this->taxRatesByClass;
    }

    private function buildTaxRatesByClass(array $taxRates): array {
        $ratesByClass = [];

        foreach ($taxRates as $taxRate) {
            if (isset($taxRate['enabled']) && !$taxRate['enabled']) {
                continue;
            }

            foreach ($taxRate['class_rates'] ?? [] as $classRate) {
                if (!isset($classRate['tax_class_id']) || !isset($classRate['rate']) || !is_numeric($classRate['rate'])) {
                    continue;
                }

                $taxClassId = (int)$classRate['tax_class_id'];
                $ratesByClass[$taxClassId] = round(($ratesByClass[$taxClassId] ?? 0.0) + (float)$classRate['rate'], 4);
            }
        }

        return $ratesByClass;
    }

    private function normalizeTaxClassId($taxClassId): int {
        return is_numeric($taxClassId) ? (int)$taxClassId : 0;
    }

    private function resolveProductTaxRate(?array $taxRatesByClass, int $taxClassId): ?float {
        if ($taxRatesByClass === null) {
            return null;
        }

        return $taxRatesByClass[$taxClassId] ?? 0.0;
    }
    
    private function generateCompositeId($productId, $variantId = null) {
        // IZMENA: Generiše jedinstveni string ID koji uključuje i store_hash i variant_id
        if ($variantId) {
            return "{$this->storeHash}_{$productId}_{$variantId}";
        }
        return "{$this->storeHash}_{$productId}_base";
    }

    private function ensureProductsCacheSchema(): void {
        $columns = $this->db->fetchAll(
            "SELECT COLUMN_NAME, DATA_TYPE
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products_cache'"
        );

        if (empty($columns)) {
            throw new \Exception("products_cache tabela ne postoji.");
        }

        $columnMap = [];
        foreach ($columns as $column) {
            $columnMap[$column['COLUMN_NAME']] = strtolower($column['DATA_TYPE']);
        }

        $indexes = $this->db->fetchAll(
            "SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
             FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products_cache'
             ORDER BY INDEX_NAME, SEQ_IN_INDEX"
        );

        $indexMap = [];
        foreach ($indexes as $index) {
            $indexMap[$index['INDEX_NAME']][] = $index['COLUMN_NAME'];
        }

        $isCompatible =
            (($columnMap['id'] ?? null) === 'varchar') &&
            isset($columnMap['type'], $columnMap['variant_id'], $columnMap['option_values'], $columnMap['tax_class_id'], $columnMap['tax_rate']) &&
            isset($indexMap['store_product_variant']) &&
            $indexMap['store_product_variant'] === ['store_hash', 'product_id', 'variant_id'];

        if ($isCompatible) {
            return;
        }

        $this->db->query("ALTER TABLE products_cache MODIFY COLUMN id VARCHAR(255) NOT NULL");

        if (!isset($columnMap['type'])) {
            $this->db->query("ALTER TABLE products_cache ADD COLUMN type ENUM('product','variant') NOT NULL DEFAULT 'product' AFTER store_hash");
        }

        if (!isset($columnMap['variant_id'])) {
            $this->db->query("ALTER TABLE products_cache ADD COLUMN variant_id INT UNSIGNED NULL AFTER product_id");
        }

        if (!isset($columnMap['option_values'])) {
            $this->db->query("ALTER TABLE products_cache ADD COLUMN option_values JSON NULL AFTER `condition`");
        }

        if (!isset($columnMap['tax_class_id'])) {
            $this->db->query("ALTER TABLE products_cache ADD COLUMN tax_class_id INT UNSIGNED NULL AFTER retail_price");
        }

        if (!isset($columnMap['tax_rate'])) {
            $this->db->query("ALTER TABLE products_cache ADD COLUMN tax_rate DECIMAL(10, 4) NULL AFTER tax_class_id");
        }

        if (isset($indexMap['unique_store_product'])) {
            $this->db->query("ALTER TABLE products_cache DROP INDEX unique_store_product");
        }

        if (!isset($indexMap['store_product_variant'])) {
            $this->db->query("ALTER TABLE products_cache ADD UNIQUE KEY store_product_variant (store_hash, product_id, variant_id)");
        }

        if (!isset($indexMap['idx_type'])) {
            $this->db->query("ALTER TABLE products_cache ADD INDEX idx_type (type)");
        }
    }

    private function buildSearchFilter(string $search, array &$params): string {
        $search = trim($this->normalizeEscapedUnicodeString($search));
        if ($search === '') {
            return '';
        }

        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';

        return " AND (pc.name LIKE ? OR pc.sku LIKE ?)";
    }

    private function normalizeCursor($cursor): ?array {
        if (!is_array($cursor)) {
            return null;
        }

        $productId = (int)($cursor['product_id'] ?? 0);
        $variantSortId = (int)($cursor['variant_sort_id'] ?? 0);
        $id = trim((string)($cursor['id'] ?? ''));

        if ($productId <= 0 || $id === '') {
            return null;
        }

        return [
            'product_id' => $productId,
            'variant_sort_id' => max(0, $variantSortId),
            'id' => $id,
        ];
    }

    private function variantSortExpression(): string {
        return $this->productsCacheHasVariantSortId()
            ? 'pc.variant_sort_id'
            : 'COALESCE(pc.variant_id, 0)';
    }

    private function productsCacheHasVariantSortId(): bool {
        if ($this->productsCacheHasVariantSortId !== null) {
            return (bool)$this->productsCacheHasVariantSortId;
        }

        try {
            $column = $this->db->fetchOne("SHOW COLUMNS FROM products_cache LIKE 'variant_sort_id'");
            $this->productsCacheHasVariantSortId = !empty($column);
        } catch (\Throwable $e) {
            $this->productsCacheHasVariantSortId = false;
        }

        return (bool)$this->productsCacheHasVariantSortId;
    }

    private function getEffectivePrice($price, $salePrice): ?float {
        $basePrice = is_numeric($price) ? (float)$price : null;
        $discountedPrice = is_numeric($salePrice) ? (float)$salePrice : null;

        if ($discountedPrice !== null && $discountedPrice > 0) {
            return $discountedPrice;
        }

        return $basePrice;
    }

    private function getInitialHistoryPrice($price, $salePrice): ?float {
        $basePrice = is_numeric($price) ? (float)$price : null;
        $discountedPrice = is_numeric($salePrice) ? (float)$salePrice : null;

        if ($discountedPrice !== null && $discountedPrice > 0) {
            return $basePrice !== null && $basePrice > 0 ? $basePrice : $discountedPrice;
        }

        return $basePrice;
    }

    private function buildInitialHistoryRecordedAt(string $observedAt): string {
        try {
            $dateTime = new \DateTimeImmutable($observedAt);
        } catch (\Throwable $e) {
            $dateTime = new \DateTimeImmutable('now');
        }

        return $dateTime->sub(new \DateInterval('P30D'))->format('Y-m-d H:i:s');
    }

    private function normalizeObservedAt($observedAt): ?string {
        if ($observedAt === null || $observedAt === '') {
            return null;
        }

        if ($observedAt instanceof \DateTimeInterface) {
            return $observedAt->format('Y-m-d H:i:s');
        }

        try {
            return (new \DateTimeImmutable((string)$observedAt))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getRegularPricesForCacheUpdates(array $updates): array {
        $pairs = [];

        foreach ($updates as $update) {
            $productId = isset($update['product_id']) ? (int)$update['product_id'] : 0;
            if ($productId <= 0) {
                continue;
            }

            $variantId = $this->normalizeVariantId($update['variant_id'] ?? null);
            $key = $this->buildCacheUpdateKey($productId, $variantId);
            $pairs[$key] = [$productId, $variantId];
        }

        if (empty($pairs)) {
            return [];
        }

        $prices = [];
        foreach (array_chunk($pairs, 200, true) as $chunk) {
            $conditions = [];
            $params = [$this->storeHash];

            foreach ($chunk as [$productId, $variantId]) {
                $conditions[] = "(product_id = ? AND variant_id <=> ?)";
                $params[] = $productId;
                $params[] = $variantId;
            }

            $rows = $this->db->fetchAll(
                "SELECT product_id, variant_id, price
                 FROM products_cache
                 WHERE store_hash = ?
                   AND (" . implode(' OR ', $conditions) . ")",
                $params
            );

            foreach ($rows as $row) {
                if (!isset($row['product_id']) || !is_numeric($row['price'] ?? null)) {
                    continue;
                }

                $prices[$this->buildCacheUpdateKey(
                    (int)$row['product_id'],
                    $this->normalizeVariantId($row['variant_id'] ?? null)
                )] = (float)$row['price'];
            }
        }

        return $prices;
    }

    private function buildCacheUpdateKey(int $productId, $variantId): string {
        $variantId = $this->normalizeVariantId($variantId);
        return $productId . ':' . ($variantId === null ? 'parent' : (string)$variantId);
    }

    private function normalizeVariantId($variantId): ?int {
        if ($variantId === null || $variantId === '') {
            return null;
        }

        return (int)$variantId;
    }

    public function countProductsByFilters($filters = [], array $options = []) {
        if ($this->usesParentPromotionPricing()) {
            $params = [];
            $where = $this->buildParentPromotionPredicate($filters, (string)($options['search'] ?? ''), $params);
            $row = $this->db->fetchOne("SELECT COUNT(*) AS total FROM products_cache parent WHERE $where", $params);
            return (int)($row['total'] ?? 0);
        }
        $sql = "SELECT COUNT(*) as total FROM products_cache pc WHERE pc.store_hash = ?";
        $params = [$this->storeHash];
        
        $sql .= $this->buildFilterQuery($filters, $params);
        $sql .= $this->buildSearchFilter((string)($options['search'] ?? ''), $params);

        $result = $this->db->fetchOne($sql, $params);
        return (int)$result['total'];
    }

    public function parentMatchesFilters(int $productId, $filters): bool {
        return in_array($productId, $this->matchingParentIds($filters, [$productId]), true);
    }

    public function matchingParentIds($filters, array $productIds): array {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0)));
        if ($productIds === []) return [];
        $params = [];
        $where = $this->buildParentPromotionPredicate($filters, '', $params);
        $marks = implode(',', array_fill(0, count($productIds), '?'));
        $rows = $this->db->fetchAll("SELECT parent.product_id FROM products_cache parent WHERE $where
            AND parent.product_id IN ($marks)", [...$params, ...$productIds]);
        return array_map('intval', array_column($rows, 'product_id'));
    }

    private function usesParentPromotionPricing(): bool {
        return ($this->promotionPriceTarget ??= StorePriceTarget::load($this->db, $this->storeHash)) === StorePriceTarget::PARENT;
    }

    private function parentPromotionProvenance(int $productId, $salePrice): array {
        if (!is_numeric($salePrice) || (float)$salePrice <= 0) return [];
        $owner = $this->db->fetchOne('SELECT promotion_id, promo_price, first_applied_at
            FROM promotion_products WHERE store_hash=? AND product_id=? AND variant_id IS NULL',
            [$this->storeHash, $productId]);
        if (!$owner || round((float)$owner['promo_price'], 4) !== round((float)$salePrice, 4)) return [];
        return ['parent_promotion_id' => (int)$owner['promotion_id'],
            'parent_promotion_started_at' => $owner['first_applied_at']];
    }

    private function buildParentPromotionPredicate($filters, string $search, array &$params): string {
        $filters = PromotionFilters::from($filters);
        $params[] = $this->storeHash;
        $sql = 'parent.store_hash=? AND parent.variant_id IS NULL AND parent.variant_roster_verified=1';
        $include = '';
        foreach ($filters->groups() as $group) {
            $predicates = [];
            foreach ($group['rules'] as $rule) {
                $predicates[] = $this->buildFilterPredicate($rule['type'], $rule['value'], $params);
            }
            $include .= ' AND (' . implode($group['operator'] === 'any' ? ' OR ' : ' AND ', $predicates) . ')';
        }
        $sql .= ' AND EXISTS (SELECT 1 FROM products_cache pc WHERE pc.store_hash=parent.store_hash
            AND pc.product_id=parent.product_id' . $include . ')';
        if (trim($search) !== '') {
            $term = '%' . trim($this->normalizeEscapedUnicodeString($search)) . '%';
            array_push($params, $term, $term, $term, $term);
            $sql .= ' AND (parent.name LIKE ? OR parent.sku LIKE ? OR EXISTS (
                SELECT 1 FROM products_cache searched WHERE searched.store_hash=parent.store_hash
                AND searched.product_id=parent.product_id AND (searched.name LIKE ? OR searched.sku LIKE ?)))';
        }
        if ($filters->exclusions() !== []) {
            $excluded = [];
            foreach ($filters->exclusions() as $type => $value) {
                $excluded[] = $this->buildFilterPredicate($type, $value, $params);
            }
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM products_cache pc WHERE pc.store_hash=parent.store_hash
                AND pc.product_id=parent.product_id AND (' . implode(' OR ', $excluded) . '))';
        }
        return $sql;
    }

    private function buildFilterQuery($filters, array &$params): string {
        $filters = PromotionFilters::from($filters);
        $sql = '';

        foreach ($filters->groups() as $group) {
            $predicates = [];
            foreach ($group['rules'] as $rule) {
                $predicates[] = $this->buildFilterPredicate($rule['type'], $rule['value'], $params);
            }
            $operator = $group['operator'] === 'any' ? ' OR ' : ' AND ';
            $sql .= ' AND (' . implode($operator, $predicates) . ')';
        }

        foreach ($filters->exclusions() as $type => $value) {
            $predicate = $this->buildFilterPredicate($type, $value, $params);
            $sql .= " AND NOT COALESCE(($predicate), 0)";
        }

        return $sql;
    }

    private function buildFilterPredicate(string $type, $value, array &$params): string {
        if (strncmp($type, 'custom_field:', 13) === 0) {
            $placeholders = implode(',', array_fill(0, count($value), '?'));
            array_push($params, $this->storeHash, substr($type, 13), ...$value);
            return "EXISTS (
                SELECT 1
                FROM product_custom_field_index pcfi
                WHERE pcfi.store_hash = ?
                  AND pcfi.product_id = pc.product_id
                  AND pcfi.field_name = ?
                  AND pcfi.field_value IN ($placeholders)
            )";
        }

        switch ($type) {
            case 'categories:in':
                $index = $this->categoryIndex ?? new ProductCategoryIndex($this->db, $this->storeHash);
                return substr($index->predicate($value, $params), strlen(' AND '));

            case 'brand_id':
                $placeholders = implode(',', array_fill(0, count($value), '?'));
                array_push($params, ...$value);
                return "pc.brand_id IN ($placeholders)";

            case 'sku:in':
                [$exact, $families] = PromotionFilters::splitSkuValues($value);
                $parts = [];
                if ($exact !== []) {
                    $placeholders = implode(',', array_fill(0, count($exact), '?'));
                    array_push($params, ...$exact);
                    $parts[] = "pc.sku IN ($placeholders)";
                }
                if ($families !== []) {
                    $placeholders = implode(',', array_fill(0, count($families), '?'));
                    array_push($params, ...$families);
                    $parts[] = "(pc.sku IN ($placeholders) AND (pc.variant_id IS NOT NULL OR NOT EXISTS (
                        SELECT 1 FROM products_cache sku_child
                        WHERE sku_child.store_hash = pc.store_hash
                          AND sku_child.product_id = pc.product_id
                          AND sku_child.variant_id IS NOT NULL
                    )))";
                    array_push($params, ...$families);
                    $parts[] = "(pc.variant_id IS NOT NULL AND EXISTS (
                        SELECT 1 FROM products_cache sku_parent
                        WHERE sku_parent.store_hash = pc.store_hash
                          AND sku_parent.product_id = pc.product_id
                          AND sku_parent.variant_id IS NULL
                          AND sku_parent.sku IN ($placeholders)
                    ))";
                }
                return '(' . implode(' OR ', $parts) . ')';

            case 'product_id':
            case 'sku':
            case 'is_visible':
            case 'is_featured':
                $params[] = is_bool($value) ? (int)$value : $value;
                return "pc.$type = ?";

            case 'price:min':
                $params[] = $value;
                return 'pc.price >= ?';

            case 'price:max':
                $params[] = $value;
                return 'pc.price <= ?';

            case 'inventory_level:min':
                $params[] = $value;
                return 'pc.inventory_level >= ?';

            case 'name:like':
                $params[] = '%' . $value . '%';
                return 'pc.name LIKE ?';
        }

        throw new \LogicException('Missing SQL predicate for promotion filter ' . $type);
    }

    public function getSkuFamilyContext(array $productIds): array {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0)));
        if ($productIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $rows = $this->db->fetchAll("SELECT product_id,
                MAX(CASE WHEN variant_id IS NULL THEN sku ELSE NULL END) AS parent_sku,
                MAX(CASE WHEN variant_id IS NOT NULL THEN 1 ELSE 0 END) AS has_variants
            FROM products_cache
            WHERE store_hash = ? AND product_id IN ($placeholders)
            GROUP BY product_id", [$this->storeHash, ...$productIds]);
        $context = [];
        foreach ($rows as $row) {
            $context[(int)$row['product_id']] = [
                'parent_sku' => $row['parent_sku'],
                'has_variants' => (bool)$row['has_variants'],
            ];
        }
        return $context;
    }

    public function getCustomFieldFilterValues(string $fieldName, string $search = '', int $limit = 50): array {
        $fieldName = $this->normalizeEscapedUnicodeString($fieldName);
        $search = $this->normalizeEscapedUnicodeString($search);
        $limit = max(1, min(100, $limit));

        if ($fieldName === '') {
            return [];
        }

        $rows = $this->fetchIndexedCustomFieldFilterValueRows($fieldName, $search, $limit);

        if (empty($rows) && !$this->hasIndexedCustomFieldRows($fieldName)) {
            $this->rebuildCustomFieldFilterIndexFromCache();
            $rows = $this->fetchIndexedCustomFieldFilterValueRows($fieldName, $search, $limit);
        }

        if (empty($rows)) {
            $rows = $this->fetchCustomFieldFilterValueRowsFromCache($fieldName, $search, $limit);
        }

        return array_map(function($row) {
            return [
                'value' => $row['field_value'],
                'label' => $row['field_value'],
                'count' => (int)($row['product_count'] ?? 0),
            ];
        }, $rows);
    }

    public function getCustomFieldFilterNames(): array {
        $rows = $this->db->fetchAll(
            "SELECT field_name, COUNT(DISTINCT product_id) AS product_count
             FROM product_custom_field_index
             WHERE store_hash = ?
             GROUP BY field_name
             ORDER BY field_name ASC",
            [$this->storeHash]
        );

        if (empty($rows)) {
            $this->rebuildCustomFieldFilterIndexFromCache();
            $rows = $this->db->fetchAll(
                "SELECT field_name, COUNT(DISTINCT product_id) AS product_count
                 FROM product_custom_field_index
                 WHERE store_hash = ?
                 GROUP BY field_name
                 ORDER BY field_name ASC",
                [$this->storeHash]
            );
        }

        return array_map(function($row) {
            return [
                'name' => (string)$row['field_name'],
                'product_count' => (int)($row['product_count'] ?? 0),
            ];
        }, $rows);
    }

    public function getProductFilterOptions(string $search = '', int $limit = 50): array {
        $search = $this->normalizeEscapedUnicodeString($search);
        $limit = max(1, min(100, $limit));
        $searchTerms = $this->parseProductSearchTerms($search);
        $parentSelectAllPrefix = '__promotion_select_all_parent_variants__:';

        $sql = "SELECT product_id, variant_id, type, name, sku, price, sale_price
                FROM products_cache
                WHERE store_hash = ?
                  AND sku IS NOT NULL
                  AND TRIM(sku) <> ''";
        $params = [$this->storeHash];

        if ($search !== '') {
            $searchLike = '%' . $search . '%';
            $searchConditions = [
                "sku LIKE ?",
                "name LIKE ?",
            ];
            $params[] = $searchLike;
            $params[] = $searchLike;

            if (count($searchTerms) > 1) {
                $placeholders = implode(',', array_fill(0, count($searchTerms), '?'));
                $searchConditions[] = "sku IN ($placeholders)";
                foreach ($searchTerms as $term) {
                    $params[] = $term;
                }

                foreach ($searchTerms as $term) {
                    $searchConditions[] = "sku LIKE ?";
                    $params[] = $term . '%';
                }
            }

            $sql .= " AND (" . implode(' OR ', $searchConditions) . ")";

            $sql .= " ORDER BY
                        CASE
                            WHEN sku = ? THEN 0
                            " . (count($searchTerms) > 1 ? "WHEN sku IN (" . implode(',', array_fill(0, count($searchTerms), '?')) . ") THEN 1" : "") . "
                            WHEN sku LIKE ? THEN 1
                            WHEN name LIKE ? THEN 2
                            ELSE 3
                        END,
                        name ASC,
                        sku ASC";
            $params[] = $search;
            if (count($searchTerms) > 1) {
                foreach ($searchTerms as $term) {
                    $params[] = $term;
                }
            }
            $params[] = $search . '%';
            $params[] = $searchLike;
        } else {
            $sql .= " ORDER BY name ASC, sku ASC";
        }

        $sql .= " LIMIT " . (int)$limit;

        $rows = $this->db->fetchAll($sql, $params);

        if (empty($rows)) {
            return [];
        }

        $productIds = array_values(array_unique(array_map(function($row) {
            return (int)($row['product_id'] ?? 0);
        }, $rows)));
        $productIds = array_values(array_filter($productIds, fn($productId) => $productId > 0));

        $parentNamesByProductId = [];
        $variantRowsByProductId = [];

        if (!empty($productIds)) {
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $groupRows = $this->db->fetchAll(
                "SELECT product_id, variant_id, type, name, sku, price, sale_price
                 FROM products_cache
                 WHERE store_hash = ?
                   AND product_id IN ($placeholders)
                 ORDER BY product_id ASC, variant_id IS NULL DESC, name ASC, sku ASC",
                array_merge([$this->storeHash], $productIds)
            );

            foreach ($groupRows as $groupRow) {
                $productId = (int)($groupRow['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                if (empty($groupRow['variant_id'])) {
                    $parentNamesByProductId[$productId] = (string)($groupRow['name'] ?? '');
                    continue;
                }

                if (empty($groupRow['sku']) || trim((string)$groupRow['sku']) === '') {
                    continue;
                }

                if (!isset($variantRowsByProductId[$productId])) {
                    $variantRowsByProductId[$productId] = [];
                }

                $variantRowsByProductId[$productId][] = $groupRow;
            }
        }

        $options = [];
        $emittedProductGroups = [];
        $emittedValues = [];

        foreach ($rows as $row) {
            $productId = (int)($row['product_id'] ?? 0);
            $productVariantRows = $variantRowsByProductId[$productId] ?? [];

            if (!empty($productVariantRows)) {
                if (isset($emittedProductGroups[$productId])) {
                    continue;
                }

                $emittedProductGroups[$productId] = true;
                $parentName = $parentNamesByProductId[$productId] ?: (string)($row['name'] ?? '');
                $variantValues = array_values(array_unique(array_filter(array_map(function($variantRow) {
                    return (string)($variantRow['sku'] ?? '');
                }, $productVariantRows), function($sku) {
                    return trim($sku) !== '';
                })));

                $options[] = [
                    'value' => $parentSelectAllPrefix . $productId,
                    'label' => $parentName,
                    'name' => $parentName,
                    'sku' => '',
                    'regular_price' => null,
                    'sale_price' => null,
                    'product_id' => $productId,
                    'variant_id' => null,
                    'type' => 'parent_variant_group',
                    'is_parent_select_all' => true,
                    'variant_values' => $variantValues,
                    'variant_count' => count($variantValues),
                ];

                foreach ($productVariantRows as $variantRow) {
                    $variantOption = $this->mapProductFilterOptionRow($variantRow);
                    $variantOption['parent_name'] = $parentName;
                    $variantOption['is_variant'] = true;
                    $variantOption['parent_variant_values'] = $variantValues;
                    $variantOption['parent_variant_count'] = count($variantValues);

                    if (isset($emittedValues[$variantOption['value']])) {
                        continue;
                    }

                    $emittedValues[$variantOption['value']] = true;
                    $options[] = $variantOption;
                }

                continue;
            }

            $option = $this->mapProductFilterOptionRow($row);
            if (isset($emittedValues[$option['value']])) {
                continue;
            }

            $emittedValues[$option['value']] = true;
            $options[] = $option;
        }

        return $options;
    }

    public function getProductFilterPage(string $search = '', int $page = 1, int $perPage = 50): array {
        $search = $this->normalizeEscapedUnicodeString($search);
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $searchFilter = $this->buildProductFilterSearchFilter($search);
        $where = $searchFilter['where'];
        $matchParams = $searchFilter['params'];

        $countRow = $this->db->fetchOne(
            "SELECT COUNT(DISTINCT product_id) AS total
             FROM products_cache
             WHERE {$where}",
            $matchParams
        );

        $total = (int)($countRow['total'] ?? 0);
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $groupRows = $this->db->fetchAll(
            "SELECT
                product_id,
                COALESCE(MAX(CASE WHEN variant_id IS NULL THEN name END), MIN(name)) AS sort_name,
                COALESCE(MAX(CASE WHEN variant_id IS NULL THEN sku END), MIN(sku)) AS sort_sku
             FROM products_cache
             WHERE {$where}
             GROUP BY product_id
             ORDER BY sort_name ASC, sort_sku ASC, product_id ASC
             LIMIT " . (int)$perPage . " OFFSET " . (int)$offset,
            $matchParams
        );

        $productIds = array_values(array_filter(array_map(function($row) {
            return (int)($row['product_id'] ?? 0);
        }, $groupRows), function($productId) {
            return $productId > 0;
        }));

        $groups = [];
        $flatProducts = [];

        if (!empty($productIds)) {
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $detailRows = $this->db->fetchAll(
                "SELECT product_id, variant_id, type, name, sku, price, sale_price, option_values, images
                 FROM products_cache
                 WHERE store_hash = ?
                   AND product_id IN ($placeholders)
                   AND (
                        variant_id IS NULL
                        OR (sku IS NOT NULL AND TRIM(sku) <> '')
                   )
                 ORDER BY product_id ASC, variant_id IS NULL DESC, name ASC, sku ASC",
                array_merge([$this->storeHash], $productIds)
            );

            $rowsByProductId = [];
            foreach ($detailRows as $detailRow) {
                $productId = (int)($detailRow['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                if (!isset($rowsByProductId[$productId])) {
                    $rowsByProductId[$productId] = [];
                }

                $rowsByProductId[$productId][] = $detailRow;
            }

            foreach ($productIds as $productId) {
                $rows = $rowsByProductId[$productId] ?? [];
                if (empty($rows)) {
                    continue;
                }

                $parentRow = null;
                $variantRows = [];

                foreach ($rows as $row) {
                    if (empty($row['variant_id'])) {
                        $parentRow = $row;
                        continue;
                    }

                    if (!empty($row['sku']) && trim((string)$row['sku']) !== '') {
                        $variantRows[] = $row;
                    }
                }

                if ($parentRow === null && !empty($variantRows)) {
                    $parentRow = $this->buildSyntheticParentFilterRow($productId, $variantRows[0]);
                }

                $variants = array_map(function($row) use ($parentRow) {
                    $variant = $this->mapProductFilterOptionRow($row);
                    $variant['is_parent'] = false;
                    $variant['parent_name'] = (string)($parentRow['name'] ?? '');
                    $variant['is_selectable'] = trim((string)($variant['sku'] ?? '')) !== '';
                    return $variant;
                }, $variantRows);

                $parent = $parentRow ? $this->mapProductFilterOptionRow($parentRow) : null;
                if ($parent) {
                    $parent['is_parent'] = true;
                    $parent['has_variants'] = !empty($variants);
                    $parent['variant_count'] = count($variants);
                    $parent['is_selectable'] = trim((string)($parent['sku'] ?? '')) !== '';
                }

                $groupSkus = [];
                if ($parent && !empty($parent['is_selectable'])) {
                    $groupSkus[] = (string)$parent['sku'];
                    $flatProducts[] = $parent;
                }

                foreach ($variants as $variant) {
                    if (!empty($variant['is_selectable'])) {
                        $groupSkus[] = (string)$variant['sku'];
                        $flatProducts[] = $variant;
                    }
                }

                $groups[] = [
                    'product_id' => $productId,
                    'parent' => $parent,
                    'variants' => $variants,
                    'has_variants' => !empty($variants),
                    'variant_count' => count($variants),
                    'skus' => array_values(array_unique($groupSkus)),
                ];
            }
        }

        return [
            'groups' => $groups,
            'products' => $flatProducts,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    public function getProductFilterSkusForSearch(string $search = ''): array {
        $search = $this->normalizeEscapedUnicodeString($search);
        $searchFilter = $this->buildProductFilterSearchFilter($search);

        $rows = $this->db->fetchAll(
            "SELECT DISTINCT pc.sku
             FROM products_cache pc
             WHERE pc.store_hash = ?
               AND pc.product_id IN (
                    SELECT DISTINCT product_id
                    FROM products_cache
                    WHERE {$searchFilter['where']}
               )
               AND pc.sku IS NOT NULL
               AND TRIM(pc.sku) <> ''
             ORDER BY pc.sku ASC",
            array_merge([$this->storeHash], $searchFilter['params'])
        );

        $skus = array_values(array_filter(array_map(function($row) {
            return trim((string)($row['sku'] ?? ''));
        }, $rows), function($sku) {
            return $sku !== '';
        }));

        return [
            'skus' => $skus,
            'count' => count($skus),
        ];
    }

    private function mapProductFilterOptionRow(array $row): array {
        $salePrice = $row['sale_price'];
        $hasSalePrice = is_numeric($salePrice) && (float)$salePrice > 0;

        return [
            'value' => (string)$row['sku'],
            'label' => (string)$row['name'],
            'name' => (string)$row['name'],
            'sku' => (string)$row['sku'],
            'regular_price' => is_numeric($row['price']) ? (float)$row['price'] : null,
            'sale_price' => $hasSalePrice ? (float)$salePrice : null,
            'product_id' => isset($row['product_id']) ? (int)$row['product_id'] : null,
            'variant_id' => isset($row['variant_id']) ? (int)$row['variant_id'] : null,
            'type' => (string)($row['type'] ?? 'product'),
            'image_url' => $this->extractProductImageUrl($row['images'] ?? null),
            'option_label' => $this->extractProductOptionLabel($row['option_values'] ?? null),
            'is_variant' => !empty($row['variant_id']),
            'is_selectable' => trim((string)($row['sku'] ?? '')) !== '',
        ];
    }

    private function buildSyntheticParentFilterRow(int $productId, array $variantRow): array {
        return [
            'product_id' => $productId,
            'variant_id' => null,
            'type' => 'product',
            'name' => (string)($variantRow['name'] ?? ''),
            'sku' => '',
            'price' => null,
            'sale_price' => null,
            'option_values' => null,
            'images' => $variantRow['images'] ?? null,
        ];
    }

    private function buildProductFilterSearchFilter(string $search): array {
        $search = $this->normalizeEscapedUnicodeString($search);
        $searchTerms = $this->parseProductSearchTerms($search);
        $where = "store_hash = ?
                  AND sku IS NOT NULL
                  AND TRIM(sku) <> ''";
        $params = [$this->storeHash];

        if ($search !== '') {
            $searchLike = '%' . $search . '%';
            $searchConditions = [
                "sku LIKE ?",
                "name LIKE ?",
            ];
            $params[] = $searchLike;
            $params[] = $searchLike;

            if (count($searchTerms) > 1) {
                $placeholders = implode(',', array_fill(0, count($searchTerms), '?'));
                $searchConditions[] = "sku IN ($placeholders)";
                foreach ($searchTerms as $term) {
                    $params[] = $term;
                }

                foreach ($searchTerms as $term) {
                    $searchConditions[] = "sku LIKE ?";
                    $params[] = $term . '%';
                }
            }

            $where .= " AND (" . implode(' OR ', $searchConditions) . ")";
        }

        return [
            'where' => $where,
            'params' => $params,
        ];
    }

    private function extractProductImageUrl($images): string {
        if (is_string($images)) {
            $decodedImages = json_decode($images, true);
            $images = is_array($decodedImages) ? $decodedImages : [];
        }

        if (!is_array($images) || empty($images)) {
            return '';
        }

        foreach ($images as $image) {
            if (is_string($image) && trim($image) !== '') {
                return trim($image);
            }

            if (!is_array($image)) {
                continue;
            }

            foreach (['url_thumbnail', 'url_standard', 'url_tiny', 'url_zoom', 'image_url', 'url'] as $key) {
                if (!empty($image[$key])) {
                    return (string)$image[$key];
                }
            }
        }

        return '';
    }

    private function extractProductOptionLabel($optionValues): string {
        if (is_string($optionValues)) {
            $decodedValues = json_decode($optionValues, true);
            $optionValues = is_array($decodedValues) ? $decodedValues : [];
        }

        if (!is_array($optionValues) || empty($optionValues)) {
            return '';
        }

        $labels = [];
        foreach ($optionValues as $optionValue) {
            if (!is_array($optionValue)) {
                continue;
            }

            $displayName = trim((string)($optionValue['option_display_name'] ?? $optionValue['display_name'] ?? $optionValue['option_name'] ?? ''));
            $label = trim((string)($optionValue['label'] ?? $optionValue['value'] ?? ''));

            if ($label === '') {
                continue;
            }

            $labels[] = $displayName !== '' ? "{$displayName}: {$label}" : $label;
        }

        return implode(', ', $labels);
    }

    private function parseProductSearchTerms(string $search): array {
        if ($search === '') {
            return [];
        }

        $terms = preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($terms)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(function($term) {
            return trim($this->normalizeEscapedUnicodeString((string)$term));
        }, $terms), function($term) {
            return $term !== '';
        })));
    }

    private function fetchIndexedCustomFieldFilterValueRows(string $fieldName, string $search, int $limit): array {
        $sql = "SELECT field_value, COUNT(DISTINCT product_id) AS product_count
                FROM product_custom_field_index
                WHERE store_hash = ?
                  AND field_name = ?";
        $params = [$this->storeHash, $fieldName];

        if ($search !== '') {
            $sql .= " AND field_value LIKE ?";
            $params[] = '%' . $search . '%';
        }

        $sql .= " GROUP BY field_value
                  ORDER BY product_count DESC, field_value ASC
                  LIMIT " . (int)$limit;

        return $this->db->fetchAll($sql, $params);
    }

    private function hasIndexedCustomFieldRows(string $fieldName): bool {
        $row = $this->db->fetchOne(
            "SELECT 1
             FROM product_custom_field_index
             WHERE store_hash = ?
               AND field_name = ?
             LIMIT 1",
            [$this->storeHash, $fieldName]
        );

        return !empty($row);
    }

    private function fetchCustomFieldFilterValueRowsFromCache(string $fieldName, string $search, int $limit): array {
        $rows = $this->db->fetchAll(
            "SELECT product_id, custom_fields
             FROM products_cache
             WHERE store_hash = ?
               AND variant_id IS NULL
               AND custom_fields IS NOT NULL",
            [$this->storeHash]
        );

        $counts = [];

        foreach ($rows as $row) {
            $productId = (int)($row['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            $productFieldRows = $this->extractCustomFieldIndexRows($productId, $row['custom_fields'] ?? []);
            foreach ($productFieldRows as $productFieldRow) {
                if ($productFieldRow['field_name'] !== $fieldName) {
                    continue;
                }

                if ($search !== '' && mb_stripos($productFieldRow['field_value'], $search, 0, 'UTF-8') === false) {
                    continue;
                }

                if (!isset($counts[$productFieldRow['field_value']])) {
                    $counts[$productFieldRow['field_value']] = 0;
                }

                $counts[$productFieldRow['field_value']]++;
            }
        }

        $resultRows = [];
        foreach ($counts as $fieldValue => $productCount) {
            $resultRows[] = [
                'field_value' => $fieldValue,
                'product_count' => $productCount,
            ];
        }

        usort($resultRows, function($left, $right) {
            if ($left['product_count'] === $right['product_count']) {
                return strcmp($left['field_value'], $right['field_value']);
            }

            return $right['product_count'] <=> $left['product_count'];
        });

        return array_slice($resultRows, 0, $limit);
    }

    private function ensureCustomFieldFilterIndexSchema(): void {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `product_custom_field_index` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `store_hash` VARCHAR(255) NOT NULL,
                `product_id` INT UNSIGNED NOT NULL,
                `field_name` VARCHAR(255) NOT NULL,
                `field_value` VARCHAR(255) NOT NULL,
                UNIQUE KEY `uniq_store_product_field_value` (`store_hash`, `product_id`, `field_name`, `field_value`),
                INDEX `idx_store_field_name_value` (`store_hash`, `field_name`, `field_value`),
                INDEX `idx_store_product` (`store_hash`, `product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private function ensureCustomFieldFilterIndexData(): void {
        $existingIndexRow = $this->db->fetchOne(
            "SELECT id
             FROM product_custom_field_index
             WHERE store_hash = ?
             LIMIT 1",
            [$this->storeHash]
        );

        if ($existingIndexRow) {
            return;
        }

        $existingCacheRow = $this->db->fetchOne(
            "SELECT product_id
             FROM products_cache
             WHERE store_hash = ?
               AND variant_id IS NULL
             LIMIT 1",
            [$this->storeHash]
        );

        if (!$existingCacheRow) {
            return;
        }

        $this->rebuildCustomFieldFilterIndexFromCache();
    }

    private function rebuildCustomFieldFilterIndexFromCache(): void {
        $this->db->query(
            "DELETE FROM product_custom_field_index WHERE store_hash = ?",
            [$this->storeHash]
        );

        $lastProductId = 0;

        do {
            $rows = $this->db->fetchAll(
                "SELECT product_id, custom_fields
                 FROM products_cache
                 WHERE store_hash = ?
                   AND variant_id IS NULL
                   AND product_id > ?
                 ORDER BY product_id ASC
                 LIMIT " . self::CUSTOM_FIELD_INDEX_BACKFILL_BATCH_SIZE,
                [$this->storeHash, $lastProductId]
            );

            if (empty($rows)) {
                break;
            }

            $indexRows = [];
            foreach ($rows as $row) {
                $indexRows = array_merge(
                    $indexRows,
                    $this->extractCustomFieldIndexRows((int)$row['product_id'], $row['custom_fields'] ?? [])
                );
            }

            $this->insertCustomFieldIndexRows($indexRows);
            $lastProductId = (int)end($rows)['product_id'];
        } while (count($rows) === self::CUSTOM_FIELD_INDEX_BACKFILL_BATCH_SIZE);
    }

    private function syncCustomFieldFilterIndex(array $products): void {
        if (empty($products)) {
            return;
        }

        $productIds = [];
        $indexRows = [];

        foreach ($products as $product) {
            $productId = (int)($product['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            $productIds[$productId] = $productId;
            $indexRows = array_merge(
                $indexRows,
                $this->extractCustomFieldIndexRows($productId, $product['custom_fields'] ?? [])
            );
        }

        if (empty($productIds)) {
            return;
        }

        $this->deleteCustomFieldIndexRowsByProductIds(array_values($productIds));
        $this->insertCustomFieldIndexRows($indexRows);
    }

    private function extractCustomFieldIndexRows(int $productId, $customFields): array {
        if (is_string($customFields)) {
            $customFields = json_decode($customFields, true);
        }

        if (!is_array($customFields)) {
            return [];
        }

        $rows = [];
        $seen = [];

        foreach ($customFields as $field) {
            $fieldName = $this->normalizeEscapedUnicodeString((string)($field['name'] ?? ''));
            $fieldValue = $this->normalizeEscapedUnicodeString((string)($field['value'] ?? ''));

            if ($fieldName === '' || $fieldValue === '') {
                continue;
            }

            $dedupeKey = $productId . '|' . $fieldName . '|' . $fieldValue;
            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            $rows[] = [
                'product_id' => $productId,
                'field_name' => $fieldName,
                'field_value' => $fieldValue,
            ];
        }

        return $rows;
    }

    private function deleteCustomFieldIndexRowsByProductIds(array $productIds): void {
        if (empty($productIds)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $params = array_merge([$this->storeHash], array_map('intval', $productIds));

        $this->db->query(
            "DELETE FROM product_custom_field_index
             WHERE store_hash = ?
               AND product_id IN ($placeholders)",
            $params
        );
    }

    private function insertCustomFieldIndexRows(array $rows): void {
        if (empty($rows)) {
            return;
        }

        $placeholders = [];
        $params = [];

        foreach ($rows as $row) {
            $placeholders[] = '(?, ?, ?, ?)';
            $params[] = $this->storeHash;
            $params[] = (int)$row['product_id'];
            $params[] = $row['field_name'];
            $params[] = $row['field_value'];
        }

        $this->db->query(
            "INSERT INTO product_custom_field_index
             (store_hash, product_id, field_name, field_value)
             VALUES " . implode(', ', $placeholders) . "
             ON DUPLICATE KEY UPDATE field_value = VALUES(field_value)",
            $params
        );
    }

    public function deleteProductCustomFieldIndex(int $productId): void {
        $this->deleteCustomFieldIndexRowsByProductIds([$productId]);
    }

    private function normalizeEscapedUnicodeString(string $value): string {
        return preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function($matches) {
            return json_decode('"\\u' . $matches[1] . '"');
        }, trim($value));
    }

}
