<?php
namespace App\Services;

use App\Models\Database;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class OperationsMariaDbTest extends TestCase {
    private Database $db;

    protected function setUp(): void {
        $name = getenv('PROMORA_TEST_DATABASE') ?: '';
        $port = (int)getenv('PROMORA_TEST_MYSQL_PORT');
        if (!preg_match('/^promora_test_[a-z0-9_]+$/D',$name) || $port < 1024 || $port === 3306) {
            self::markTestSkipped('Requires a dedicated local MariaDB test schema and port.');
        }
        require_once dirname(__DIR__,2) . '/config.php';
        \Config::$DB_HOST = '127.0.0.1;port=' . $port;
        \Config::$DB_NAME = $name;
        \Config::$DB_USER = getenv('PROMORA_TEST_USER') ?: 'root';
        \Config::$DB_PASS = getenv('PROMORA_TEST_PASSWORD') ?: '';
        $this->db = Database::getInstance();
        $this->db->setStoreContext('test_' . bin2hex(random_bytes(6)));
    }

    protected function tearDown(): void {
        if (isset($this->db)) {
            $this->db->query('DELETE FROM sync_jobs WHERE store_hash=?',[$this->db->getStoreContext()]);
        }
    }

    public function testSkuListParentFamilyMatchesVariantsAndKeepsStoresSeparate(): void {
        $store = $this->db->getStoreContext();
        $otherStore = $store . '_other';
        $api = $this->createStub(BigCommerceAPI::class);
        $cache = new ProductCacheService($this->db, $api);
        $service = new PromotionService($this->db, $api);
        $matcher = new \ReflectionMethod(PromotionService::class, 'productMatchesFilters');
        $rows = [
            ['parent', $store, 100, null, 'PARENT'],
            ['red', $store, 100, 101, 'RED'],
            ['no_sku', $store, 100, 102, null],
            ['simple', $store, 200, null, 'SIMPLE'],
            ['other', $store, 300, 301, 'PARENT'],
            ['foreign_parent', $otherStore, 100, null, 'FOREIGN'],
            ['foreign_variant', $otherStore, 100, 103, 'FOREIGN-CHILD'],
        ];
        foreach ($rows as [$key, $rowStore, $productId, $variantId, $sku]) {
            $this->db->query('INSERT INTO products_cache
                (id, store_hash, type, product_id, variant_id, name, sku, price, cached_at)
                VALUES (?,?,?,?,?,?,?,?,NOW())', [
                $store . '_' . $key, $rowStore, $variantId === null ? 'product' : 'variant',
                $productId, $variantId, $key, $sku, 100,
            ]);
        }
        $family = ['sku' => 'PARENT', 'include_variants' => true];
        $cases = [
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'sku:in', 'value' => [$family, ['sku' => 'SIMPLE', 'include_variants' => true]]],
            ]]]], ['red', 'no_sku', 'simple', 'other']],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'sku:in', 'value' => ['PARENT', 'RED']],
            ]]]], ['parent', 'red', 'other']],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'sku:in', 'value' => [$family]],
            ]]], 'exclude' => ['sku:in' => ['RED']]], ['no_sku', 'other']],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'sku:in', 'value' => [$family]],
            ]]], 'exclude' => ['sku:in' => [$family]]], []],
        ];
        $check = function (array $filters, array $expected) use ($cache, $service, $matcher, $store): void {
            $sql = $cache->getProductsByFilters($filters);
            $all = $cache->getProductsByFilters();
            $php = array_filter($all, fn(array $row): bool => $matcher->invoke($service, $row, $filters));
            $keys = static function (array $items) use ($store): array {
                $keys = array_map(static fn(array $row): string => substr($row['id'], strlen($store) + 1), $items);
                sort($keys);
                return $keys;
            };
            sort($expected);
            self::assertSame($expected, $keys($sql));
            self::assertSame($expected, $keys($php));
            self::assertCount(count($expected), $sql);
            self::assertSame(count($expected), $cache->countProductsByFilters($filters));
        };
        foreach ($cases as [$filters, $expected]) {
            $check($filters, $expected);
        }
        $this->db->query('INSERT INTO products_cache
            (id, store_hash, type, product_id, variant_id, name, sku, price, cached_at)
            VALUES (?,?,?,?,?,?,?,?,NOW())', [
            $store . '_future', $store, 'variant', 100, 104, 'future', null, 100,
        ]);
        $check($cases[0][0], ['red', 'no_sku', 'simple', 'other', 'future']);
    }

    public function testParentPriceTargetSelectsWholeFamiliesAndAppliesFamilyExclusions(): void {
        $store = $this->db->getStoreContext();
        $other = $store . '_other';
        $this->db->query('INSERT INTO bigcommerce_stores(store_hash,access_token,context,settings,installed_at)
            VALUES (?,?,?,?,NOW())', [$store, 'test', 'stores/' . $store,
                json_encode(['promotion_price_target' => 'parent'])]);
        $rows = [
            ['parent', $store, 110, null, 'PARENT'],
            ['red', $store, 110, 111, 'RED'],
            ['blue', $store, 110, 112, 'BLUE'],
            ['simple', $store, 220, null, 'SIMPLE'],
            ['foreign', $other, 110, 113, 'FOREIGN'],
        ];
        foreach ($rows as [$key, $owner, $productId, $variantId, $sku]) {
            $this->db->query('INSERT INTO products_cache
                (id,store_hash,type,product_id,variant_id,name,sku,price,price_inherited,cached_at)
                VALUES (?,?,?,?,?,?,?,?,?,NOW())', [$store . '_' . $key, $owner,
                    $variantId === null ? 'product' : 'variant', $productId, $variantId,
                    $key, $sku, 100, $variantId === null ? null : 1]);
        }
        $cache = new ProductCacheService($this->db, $this->createStub(BigCommerceAPI::class));
        $filters = ['include_groups' => [['operator' => 'all', 'rules' => [
            ['type' => 'sku:in', 'value' => ['RED']],
        ]]]];
        self::assertSame(['parent'], array_column($cache->getProductsByFilters($filters), 'name'));
        self::assertSame(1, $cache->countProductsByFilters($filters));
        self::assertTrue($cache->parentMatchesFilters(110, $filters));
        self::assertSame(1, $cache->countProductsByFilters($filters, ['search' => 'PARENT']));
        self::assertSame(1, $cache->countProductsByFilters($filters, ['search' => 'RED']));
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        $preview = $service->previewPromotionProducts($filters, 10);
        self::assertSame('parent', $preview['pricing_scope']);
        self::assertSame(1, $preview['total_products']);
        self::assertCount(1, $preview['products']);
        self::assertSame(2, $preview['products'][0]['family_variant_count']);
        $filters['exclude'] = ['sku:in' => ['BLUE']];
        self::assertSame([], $cache->getProductsByFilters($filters));
        self::assertSame(0, $cache->countProductsByFilters($filters));
        self::assertSame(2, $cache->countProductsByFilters());
        $this->db->query('UPDATE products_cache SET variant_roster_verified=0
            WHERE store_hash=? AND product_id=110 AND variant_id IS NULL', [$store]);
        self::assertFalse($cache->parentMatchesFilters(110, ['sku:in' => ['RED']]));
        $api = $this->createStub(BigCommerceAPI::class);
        $api->method('getCompleteVariantIds')->willReturn([112]);
        $cache = new ProductCacheService($this->db, $api);
        self::assertSame(1, $cache->verifyProductVariants(110));
        self::assertFalse($cache->parentMatchesFilters(110, ['sku:in' => ['RED']]));
        self::assertSame(2, $cache->countProductsByFilters());
    }

    public function testParentPriceTargetRejectsVariantOverridesAndVariantCostViolations(): void {
        $store = $this->db->getStoreContext();
        $this->db->query('INSERT INTO bigcommerce_stores(store_hash,access_token,context,settings,installed_at)
            VALUES (?,?,?,?,NOW())', [$store, 'test', 'stores/' . $store,
                json_encode(['promotion_price_target' => 'parent'])]);
        $this->db->query('INSERT INTO products_cache
            (id,store_hash,type,product_id,variant_id,name,sku,price,cost_price,tax_rate,price_inherited,cached_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())', [$store . '_parent', $store, 'product', 311, null,
                'Parent', 'PARENT', 100, 50, 0, null]);
        $this->db->query('INSERT INTO products_cache
            (id,store_hash,type,product_id,variant_id,name,sku,price,cost_price,tax_rate,price_inherited,cached_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())', [$store . '_variant', $store, 'variant', 311, 312,
                'Variant', 'VARIANT', 100, 95, 0, 1]);
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        $candidateMethod = new \ReflectionMethod(PromotionService::class, 'buildPromotionCandidate');
        $parent = $this->db->fetchOne('SELECT * FROM products_cache WHERE store_hash=? AND product_id=311
            AND variant_id IS NULL', [$store]);
        $promotion = ['id' => 1, 'name' => 'Test', 'discount_percent' => 10, 'priority' => 1,
            'start_date' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
            'filters' => ['include_groups' => [], '_block_below_cost_price' => true]];
        $candidate = $candidateMethod->invoke($service, $parent, $promotion);
        self::assertFalse($candidate['will_apply']);
        self::assertContains('below_cost_price', $candidate['promotion_invalid_reasons']);
        $promotion['filters']['_manual_unblocked_items'] = ['p_311'];
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        $candidate = $candidateMethod->invoke($service, $parent, $promotion);
        self::assertTrue($candidate['will_apply']);
        self::assertTrue($candidate['cost_price_overridden']);
        self::assertEquals(-5, $candidate['margin_after_discount']);
        $this->db->query('UPDATE products_cache SET cost_price=50, price_inherited=0
            WHERE store_hash=? AND product_id=311 AND variant_id=312', [$store]);
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        $candidate = $candidateMethod->invoke($service, $parent, $promotion);
        self::assertFalse($candidate['will_apply']);
        self::assertSame('variant_price_override', $candidate['promotion_invalid_reason']);
    }

    public function testParentPriceWriteLogsInheritedVariantEffectivePrice(): void {
        $store = $this->db->getStoreContext();
        $this->db->query('INSERT INTO bigcommerce_stores
            (store_hash,access_token,context,settings,enable_omnibus,currency,installed_at)
            VALUES (?,?,?,?,?,?,NOW())', [$store, 'test', 'stores/' . $store,
                json_encode(['promotion_price_target' => 'parent']), 1, 'USD']);
        foreach ([['parent', null, null], ['variant', 412, 1]] as [$name, $variantId, $inherited]) {
            $this->db->query('INSERT INTO products_cache
                (id,store_hash,type,product_id,variant_id,name,sku,price,price_inherited,cached_at)
                VALUES (?,?,?,?,?,?,?,?,?,NOW())', [$store . '_' . $name, $store,
                    $variantId === null ? 'product' : 'variant', 411, $variantId, $name, strtoupper($name),
                    100, $inherited]);
        }
        $this->db->query("INSERT INTO promotions(store_hash,name,discount_percent,start_date,end_date,filters,status,created_at)
            VALUES (?,'Parent sale',10,NOW()-INTERVAL 1 HOUR,NOW()+INTERVAL 1 HOUR,'{}','active',NOW())", [$store]);
        $promotionId = (int)$this->db->lastInsertId();
        $this->db->query("INSERT INTO promotion_products
            (store_hash,promotion_id,product_id,product_name,original_price,promo_price,prior_price_known,first_applied_at)
            VALUES (?,?,411,'Parent',100,90,1,NOW())", [$store, $promotionId]);
        $cache = new ProductCacheService($this->db, $this->createStub(BigCommerceAPI::class));
        $cache->updatePriceCacheDirectly([['product_id' => 411, 'variant_id' => null, 'sale_price' => 90,
            'recorded_at' => date('Y-m-d H:i:s', time() - 2)]]);
        $variant = $this->db->fetchOne('SELECT sale_price FROM products_cache WHERE store_hash=? AND product_id=411
            AND variant_id=412', [$store]);
        self::assertNull($variant['sale_price']);
        $history = $this->db->fetchOne('SELECT price, parent_promotion_id FROM product_price_history WHERE store_hash=?
            AND product_id=411 AND variant_id=412 ORDER BY id DESC LIMIT 1', [$store]);
        self::assertEquals(90, (float)$history['price']);
        self::assertSame($promotionId, (int)$history['parent_promotion_id']);
        $owner = $this->db->fetchOne('SELECT first_applied_at FROM promotion_products
            WHERE store_hash=? AND promotion_id=? AND product_id=411', [$store, $promotionId]);
        $correction = new PromotionApplicationCorrectionService($this->db);
        $historyMethod = new \ReflectionMethod(PromotionApplicationCorrectionService::class, 'fetchAffectedHistoryRows');
        $active = ['product_id' => 411, 'variant_id' => null, 'promo_price' => 90,
            'promotion_id' => $promotionId, 'first_applied_at' => $owner['first_applied_at']];
        $this->db->query('UPDATE products_cache SET price_inherited=0
            WHERE store_hash=? AND product_id=411 AND variant_id=412', [$store]);
        $selected = $historyMethod->invoke($correction, $store, $active);
        self::assertContains(412, array_map('intval', array_column($selected, 'variant_id')));
        $this->db->query('UPDATE products_cache SET price_inherited=1
            WHERE store_hash=? AND product_id=411 AND variant_id=412', [$store]);
        $cache->updatePriceCacheDirectly([['product_id' => 411, 'variant_id' => null, 'sale_price' => null,
            'recorded_at' => date('Y-m-d H:i:s')]]);
        $history = $this->db->fetchOne('SELECT price FROM product_price_history WHERE store_hash=?
            AND product_id=411 AND variant_id=412 ORDER BY id DESC LIMIT 1', [$store]);
        self::assertEquals(100, (float)$history['price']);
    }

    public function testCatalogCacheKeepsVariantPriceInheritanceEvenWhenValuesMatch(): void {
        $store = $this->db->getStoreContext();
        $this->db->query('INSERT INTO bigcommerce_stores
            (store_hash,access_token,context,enable_omnibus,currency,installed_at)
            VALUES (?,?,?,1,?,NOW())', [$store, 'test', 'stores/' . $store, 'USD']);
        $cache = new ProductCacheService($this->db, $this->createStub(BigCommerceAPI::class));
        $cache->batchCacheProducts([[
            'id' => 511, 'name' => 'Parent', 'sku' => 'PARENT', 'price' => 100, 'sale_price' => 90, 'weight' => 0,
            'variants' => [
                ['id' => 512, 'sku' => 'INHERITED', 'price' => null,
                    'option_values' => [['label' => 'Red']]],
                ['id' => 513, 'sku' => 'EXPLICIT', 'price' => 100,
                    'option_values' => [['label' => 'Blue']]],
            ],
        ]]);
        $rows = $this->db->fetchAll('SELECT variant_id, price_inherited FROM products_cache
            WHERE store_hash=? AND product_id=511 AND variant_id IS NOT NULL ORDER BY variant_id', [$store]);
        self::assertSame([512, 513], array_map('intval', array_column($rows, 'variant_id')));
        self::assertSame([1, 0], array_map('intval', array_column($rows, 'price_inherited')));
        $prices = $this->db->fetchAll('SELECT variant_id,price FROM product_price_history
            WHERE store_hash=? AND product_id=511 AND variant_id IS NOT NULL
            ORDER BY variant_id,recorded_at DESC,id DESC', [$store]);
        $latest = [];
        foreach ($prices as $price) $latest[(int)$price['variant_id']] ??= (float)$price['price'];
        self::assertSame([512 => 90.0, 513 => 100.0], $latest);
    }

    public function testParentModeCatalogRefreshLogsInheritedVariantSale(): void {
        $store = $this->db->getStoreContext();
        $this->db->query('INSERT INTO bigcommerce_stores
            (store_hash,access_token,context,settings,enable_omnibus,currency,installed_at)
            VALUES (?,?,?,?,?,?,NOW())', [$store, 'test', 'stores/' . $store,
                json_encode(['promotion_price_target' => 'parent']), 1, 'USD']);
        $cache = new ProductCacheService($this->db, $this->createStub(BigCommerceAPI::class));
        $cache->batchCacheProducts([[
            'id' => 611, 'name' => 'Parent', 'sku' => 'PARENT', 'price' => 100,
            'sale_price' => 90, 'weight' => 0,
            'variants' => [
                ['id' => 612, 'sku' => 'VARIANT', 'price' => null,
                    'sale_price' => null, 'option_values' => [['label' => 'Red']]],
                ['id' => 613, 'sku' => 'ZERO', 'price' => null,
                    'sale_price' => 0, 'option_values' => [['label' => 'Blue']]],
                ['id' => 614, 'sku' => 'OWN', 'price' => 100,
                    'sale_price' => null, 'option_values' => [['label' => 'Green']]],
            ],
        ]]);
        $variant = $this->db->fetchOne('SELECT sale_price,price_inherited FROM products_cache
            WHERE store_hash=? AND product_id=611 AND variant_id=612', [$store]);
        self::assertNull($variant['sale_price']);
        self::assertSame(1, (int)$variant['price_inherited']);
        $history = $this->db->fetchOne('SELECT price FROM product_price_history WHERE store_hash=?
            AND product_id=611 AND variant_id=612 ORDER BY recorded_at DESC,id DESC LIMIT 1', [$store]);
        self::assertEquals(90, (float)$history['price']);
        $zeroHistory = $this->db->fetchOne('SELECT price FROM product_price_history WHERE store_hash=?
            AND product_id=611 AND variant_id=613 ORDER BY recorded_at DESC,id DESC LIMIT 1', [$store]);
        self::assertEquals(90, (float)$zeroHistory['price']);
        $ownHistory = $this->db->fetchOne('SELECT price FROM product_price_history WHERE store_hash=?
            AND product_id=611 AND variant_id=614 ORDER BY recorded_at DESC,id DESC LIMIT 1', [$store]);
        self::assertEquals(100, (float)$ownHistory['price']);
    }

    public function testNewVariantMustPassOmnibusBeforeInheritingExistingPromotion(): void {
        $store = $this->db->getStoreContext();
        $this->db->query('INSERT INTO bigcommerce_stores
            (store_hash,access_token,context,settings,enable_omnibus,currency,installed_at)
            VALUES (?,?,?,?,1,?,NOW())', [$store, 'test', 'stores/' . $store,
                json_encode(['promotion_price_target' => 'parent']), 'USD']);
        $this->db->query("INSERT INTO promotions
            (store_hash,name,discount_percent,start_date,end_date,filters,status,created_at,omnibus_terms_updated_at)
            VALUES (?,'Test',10,NOW()-INTERVAL 2 DAY,NOW()+INTERVAL 2 DAY,'{}','active',
                NOW()-INTERVAL 2 DAY,NOW()-INTERVAL 2 DAY)", [$store]);
        $promotionId = (int)$this->db->lastInsertId();
        $this->db->query("INSERT INTO promotion_products
            (store_hash,promotion_id,product_id,product_name,original_price,promo_price,
                prior_price_known,first_applied_at,synced_at)
            VALUES (?,?,811,'Parent',100,90,1,NOW()-INTERVAL 1 DAY,NOW())", [$store, $promotionId]);
        foreach ([['product', null], ['variant', 812]] as [$type, $variantId]) {
            $this->db->query('INSERT INTO products_cache
                (id,store_hash,type,product_id,variant_id,name,price,price_inherited,cached_at)
                VALUES (?,?,?,811,?,?,100,?,NOW())', [$store . $type, $store, $type,
                    $variantId, $type, $variantId === null ? null : 1]);
        }
        $this->db->query("INSERT INTO product_price_history
            (store_hash,product_id,variant_id,price,currency,recorded_at)
            VALUES (?,811,812,70,'USD',NOW()-INTERVAL 5 DAY)", [$store]);
        $parent = $this->db->fetchOne('SELECT * FROM products_cache WHERE store_hash=? AND product_id=811
            AND variant_id IS NULL', [$store]);
        $promotion = $this->db->fetchOne('SELECT * FROM promotions WHERE store_hash=? AND id=?',
            [$store, $promotionId]);
        $method = new \ReflectionMethod(PromotionService::class, 'buildPromotionCandidate');
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        self::assertFalse($method->invoke($service, $parent, $promotion)['will_apply']);
        $this->db->query('INSERT INTO promotion_inherited_variants
            (store_hash,promotion_id,product_id,variant_id,first_applied_at)
            SELECT store_hash,promotion_id,product_id,812,first_applied_at FROM promotion_products
            WHERE store_hash=? AND promotion_id=? AND product_id=811', [$store, $promotionId]);
        $service = new PromotionService($this->db, $this->createStub(BigCommerceAPI::class));
        self::assertTrue($method->invoke($service, $parent, $promotion)['will_apply']);
    }

    public function testGroupedFiltersSelectTheSameCacheRowsInSqlAndPhp(): void {
        $store = $this->db->getStoreContext();
        $api = $this->createStub(BigCommerceAPI::class);
        $cache = new ProductCacheService($this->db, $api);
        $service = new PromotionService($this->db, $api);
        $indexProperty = new \ReflectionProperty(ProductCacheService::class, 'categoryIndex');
        $index = $indexProperty->getValue($cache);
        $categoryIndex = new \ReflectionProperty(ProductCategoryIndex::class, 'available');
        $matcher = new \ReflectionMethod(PromotionService::class, 'productMatchesFilters');
        $ids = [];

        foreach ([
            ['parent', 1, null, 'Parent', 'Parent', 2, 408, 1, 0],
            ['variant', 1, 11, 'Variant', 'VAR', 2, 408, 1, 0],
            ['alternate', 2, null, 'Écharpe', 'ALT', 3, 409, 1, 0],
            ['hidden', 3, null, 'Hidden', 'HIDDEN', 2, 408, 0, 1],
            ['without_sku', 4, null, 'No SKU', null, null, 410, 1, 0],
        ] as [$key, $productId, $variantId, $name, $sku, $brand, $category, $visible, $featured]) {
            $id = $ids[$key] = $store . '_' . $key;
            $fields = $key === 'alternate' ? [['name' => 'Matérial', 'value' => 'Wool']] : [];
            $this->db->query(
                "INSERT INTO products_cache
                    (id, store_hash, type, product_id, variant_id, name, sku, brand_id, categories, is_visible, is_featured, custom_fields, price, cached_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,100,NOW())",
                [$id, $store, $variantId === null ? 'product' : 'variant', $productId, $variantId, $name, $sku,
                    $brand, json_encode([$category]), $visible, $featured, json_encode($fields)]
            );
            $this->db->query(
                "INSERT INTO product_category_index (store_hash, cache_row_id, product_id, category_id) VALUES (?,?,?,?)",
                [$store, $id, $productId, $category]
            );
        }
        $this->db->query(
            "INSERT INTO product_custom_field_index (store_hash, product_id, field_name, field_value)
             VALUES (?,2,'Matérial','Wool'),(?,1,'Matérial','Wool')",
            [$store, $store . '_other']
        );
        $this->db->query(
            "INSERT INTO product_category_index (store_hash, cache_row_id, product_id, category_id) VALUES (?,?,4,408)",
            [$store . '_other', $ids['without_sku']]
        );
        $this->db->query(
            "INSERT INTO products_cache (id, store_hash, product_id, sku, price, cached_at)
             VALUES (?,?,9,'ALT',100,NOW())",
            [$store . '_foreign', $store . '_other']
        );

        $legacy = [
            'categories:in' => [408, 409],
            'brand_id' => '2,3',
            'is_visible' => true,
            'sku:in' => [],
            'exclude' => ['sku:in' => ['alt']],
        ];
        $grouped = [
            'include_groups' => [
                ['operator' => 'any', 'rules' => [
                    ['type' => 'sku:in', 'value' => ['alt', 'missing']],
                    ['type' => 'categories:in', 'value' => [408]],
                ]],
                ['operator' => 'all', 'rules' => [['type' => 'is_visible', 'value' => true]]],
                ['operator' => 'any', 'rules' => [
                    ['type' => 'categories:in', 'value' => [409]],
                    ['type' => 'brand_id', 'value' => [2]],
                ]],
            ],
            'exclude' => ['sku:in' => ['var', 'unused'], 'is_featured' => true],
        ];
        $rows = $cache->getProductsByFilters();
        $cases = [
            [$legacy, [$ids['parent'], $ids['variant']]],
            [PromotionFilters::from($legacy)->forStorage(), [$ids['parent'], $ids['variant']]],
            [$grouped, [$ids['parent'], $ids['alternate']]],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'is_visible', 'value' => false],
                ['type' => 'is_featured', 'value' => true],
            ]]]], [$ids['hidden']]],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'custom_field:Material', 'value' => ['wool', 'cotton']],
                ['type' => 'name:like', 'value' => 'ech_r'],
            ]]]], [$ids['alternate']]],
            [['include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'categories:in', 'value' => [408]],
            ]]]], [$ids['parent'], $ids['variant'], $ids['hidden']]],
            [['include_groups' => [], 'exclude' => ['sku:in' => ['ALT'], 'brand_id' => [2]]], [$ids['without_sku']]],
        ];

        $this->db->query('UPDATE products_cache SET category_index_ready=1 WHERE store_hash=?', [$store]);
        foreach ([true, false] as $useCategoryIndex) {
            $categoryIndex->setValue($index, $useCategoryIndex);
            foreach ($cases as [$filters, $expected]) {
                $sqlMatches = $cache->getProductsByFilters($filters);
                $phpMatches = array_filter($rows, fn(array $row): bool => $matcher->invoke($service, $row, $filters));
                self::assertSame($expected, array_column($sqlMatches, 'id'));
                self::assertSame($expected, array_column($phpMatches, 'id'));
                self::assertSame(count($expected), $cache->countProductsByFilters($filters));
                self::assertSame(count($expected), $cache->getFilterStats($filters)['total_products']);
            }
        }
    }

    public function testLegacyConversionKeepsPreviewCursorAndDoesNotQueueAnActiveSync(): void {
        $store = $this->db->getStoreContext();
        $api = $this->createStub(BigCommerceAPI::class);
        $service = new PromotionService($this->db, $api);
        $startDate = date('Y-m-d H:i:s', time() - 3600);
        $endDate = date('Y-m-d H:i:s', time() + 3600);
        $termsUpdatedAt = '2026-01-02 00:00:00';
        $legacy = '{"brand_id":[2,3],"sku:in":"","is_visible":true}';
        $this->db->query(
            "INSERT INTO promotions (store_hash,name,custom_field_value,discount_percent,start_date,end_date,filters,status,created_at,omnibus_terms_updated_at)
             VALUES (?,'Legacy','Legacy',20,?,?,?,'active',?,?)",
            [$store, $startDate, $endDate, $legacy, $termsUpdatedAt, $termsUpdatedAt]
        );
        $id = (int)$this->db->lastInsertId();
        $values = $params = [];
        foreach (range(1, 101) as $productId) {
            $values[] = '(?,?,?,\'Fixture product\',2,100,NOW())';
            array_push($params, $store . '_' . $productId, $store, $productId);
        }
        $this->db->query(
            'INSERT INTO products_cache (id,store_hash,product_id,name,brand_id,price,cached_at) VALUES ' . implode(',', $values),
            $params
        );
        $grouped = ['include_groups' => [['operator' => 'all', 'rules' => [
            ['type' => 'is_visible', 'value' => true],
            ['type' => 'brand_id', 'value' => [3, 2]],
        ]]]];
        $page = $service->previewPromotionProducts($legacy, 20);
        self::assertTrue($page['has_more']);
        self::assertFalse($page['no_inclusion_filters']);
        self::assertCount(100, $page['products']);
        $next = $service->previewPromotionProducts($grouped, 20, null, ['cursor' => $page['next_cursor']]);
        self::assertSame([101], array_column($next['products'], 'product_id'));
        self::assertFalse($next['has_more']);
        $unfiltered = $service->previewPromotionProducts(['include_groups' => []], 20);
        self::assertTrue($unfiltered['no_inclusion_filters']);

        $query = 'SELECT filters, omnibus_terms_updated_at FROM promotions WHERE store_hash = ? AND id = ?';
        self::assertSame($legacy, $this->db->fetchOne($query, [$store, $id])['filters']);
        $form = ['discount_percent' => 20, 'start_date' => $startDate, 'end_date' => $endDate, 'filters' => $grouped];
        $service->updatePromotion($id, $form);
        $saved = $this->db->fetchOne($query, [$store, $id]);
        self::assertSame($grouped, json_decode($saved['filters'], true));
        self::assertSame($termsUpdatedAt, $saved['omnibus_terms_updated_at']);
        $jobs = 'SELECT COUNT(*) AS total FROM sync_jobs WHERE store_hash = ? AND promotion_id = ?';
        self::assertSame(0, (int)$this->db->fetchOne($jobs, [$store, $id])['total']);

        $form['filters']['include_groups'][0]['operator'] = 'any';
        $service->updatePromotion($id, $form);
        self::assertSame(1, (int)$this->db->fetchOne($jobs, [$store, $id])['total']);
        self::assertSame($termsUpdatedAt, $this->db->fetchOne($query, [$store, $id])['omnibus_terms_updated_at']);

        $unknown = '{"unrecognized_legacy_key":"some value"}';
        $this->db->query('UPDATE promotions SET filters = ? WHERE store_hash = ? AND id = ?', [$unknown, $store, $id]);
        try {
            $service->updatePromotion($id, $form);
            self::fail('The unrecognized legacy filter was overwritten.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('unrecognized_legacy_key', $e->getMessage());
        }
        self::assertSame($unknown, $this->db->fetchOne($query, [$store, $id])['filters']);
    }

    public function testManualPriceRequiresDecisionAndRestoresApprovedPriorPrice(): void {
        $store = $this->db->getStoreContext();
        $this->db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at)
            VALUES (?,'fixture','fixture',NOW())",[$store]);
        $this->db->query("INSERT INTO promotions(store_hash,name,discount_percent,start_date,end_date,filters,status,created_at)
            VALUES (?,'Sample',20,NOW()-INTERVAL 1 HOUR,NOW()+INTERVAL 1 HOUR,'{}','active',NOW())",[$store]);
        $promotion = (int)$this->db->lastInsertId();
        $this->db->query("INSERT INTO products_cache(id,store_hash,product_id,name,price,sale_price,cached_at)
            VALUES (?,?,81,'Sample item',100,73,NOW())", [$store . '_81',$store]);
        $api = new class extends BigCommerceAPI {
            public ?float $sale = 73;
            public int $writes = 0;
            public function __construct() {}
            protected function request($method,$endpoint,$data=null) {
                if ($method !== 'GET' || $endpoint !== 'catalog/products/81') {
                    throw new \LogicException('Unexpected fixture request');
                }
                return ['status'=>200,'body'=>['data'=>['id'=>81,'sale_price'=>$this->sale]]];
            }
            public function batchUpdateProducts($updates) {
                $this->writes++;
                $this->sale = $updates[0]['sale_price'] !== null ? (float)$updates[0]['sale_price'] : null;
                return [['success'=>true,'product_id'=>81]];
            }
            public function multiRequest(array $requests): array {
                $results = [];
                foreach ($requests as $key=>$request) {
                    $results[$key] = ['status'=>200,'body'=>['data'=>$request['method'] === 'GET' ? [] : ['id'=>12]]];
                }
                return $results;
            }
        };
        \Config::$CUSTOM_FIELD_NAME = 'Promotion';
        $service = new PromotionService($this->db,$api);
        $service->syncProduct(81);
        self::assertSame(0,$api->writes);
        $conflict = $this->db->fetchOne("SELECT * FROM price_conflicts WHERE store_hash=? AND decision='open'",[$store]);
        self::assertSame('73.0000',$conflict['observed_price']);
        self::assertFalse($service->decidePriceConflict($conflict['id'],$conflict['revision']+1,'apply','tester'));
        self::assertTrue($service->decidePriceConflict($conflict['id'],$conflict['revision'],'apply','tester'));
        $result = $service->syncSinglePromotion($promotion);
        self::assertSame(0,$result['errors'],json_encode($result));
        self::assertSame(80.0,$api->sale);
        $service->syncSinglePromotion($promotion);
        self::assertSame(1,$api->writes);
        self::assertSame('73.0000',$this->db->fetchOne('SELECT previous_sale_price FROM promotion_products WHERE store_hash=?',[$store])['previous_sale_price']);
        // Neither a previously scheduled global nor a single cleanup can touch the new active price.
        $service->cleanupOwnersPage(null,50,0);
        $service->cleanupOwnersPage($promotion,50,0);
        self::assertSame(1,$api->writes);
        $this->db->query("UPDATE promotions SET status='expired',end_date=NOW()-INTERVAL 1 SECOND WHERE store_hash=? AND id=?",[$store,$promotion]);
        $api->sale = 71.0;
        $service->cleanupOwnersPage($promotion,50,0);
        self::assertSame(71.0,$api->sale);
        $conflict = $this->db->fetchOne("SELECT * FROM price_conflicts WHERE store_hash=? AND decision='open'",[$store]);
        self::assertSame('71.0000',$conflict['observed_price']);
        self::assertTrue($service->decidePriceConflict($conflict['id'],$conflict['revision'],'apply','tester'));
        $service->cleanupOwnersPage($promotion,50,0);
        self::assertSame(73.0,$api->sale);
        self::assertFalse($this->db->fetchOne('SELECT id FROM promotion_products WHERE store_hash=?',[$store]));
    }

    public function testCorrectionResumesAfterLostResponseAndLocalCommitFailure(): void {
        $db = $this->db;
        $store = $db->getStoreContext();
        $db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at)
            VALUES (?,'fixture','fixture',NOW())",[$store]);
        $db->query("INSERT INTO promotions(store_hash,name,discount_percent,start_date,end_date,filters,status,created_at)
            VALUES (?,'Correction fixture',20,NOW()-INTERVAL 1 HOUR,NOW()+INTERVAL 1 HOUR,'{}','active',NOW())",[$store]);
        $id = (int)$db->lastInsertId();
        $db->query("INSERT INTO products_cache(id,store_hash,product_id,name,sku,price,sale_price,cached_at)
            VALUES (?,?,71,'Fixture','TEST',100,80,NOW())",[$store . '_71',$store]);
        $db->query("INSERT INTO promotion_products(store_hash,promotion_id,product_id,product_name,original_price,promo_price,
            previous_sale_price,prior_price_known,first_applied_at,omnibus_reference_at)
            VALUES (?,?,71,'Fixture',100,80,65,1,NOW(),NOW())",[$store,$id]);
        $api = new class extends BigCommerceAPI {
            public float $sale = 80.0;
            public int $writes = 0;
            public function __construct() {}
            protected function request($method,$endpoint,$data=null) {
                if ($method !== 'GET' || $endpoint !== 'catalog/products/71') {
                    throw new \LogicException('Unexpected fixture request');
                }
                return ['status'=>200,'body'=>['data'=>['id'=>71,'sale_price'=>$this->sale]]];
            }
            public function batchUpdateProducts($updates) {
                $this->writes++;
                $this->sale = (float)$updates[0]['sale_price'];
                throw new \RuntimeException('Fixture lost response');
            }
            public function multiRequest(array $requests): array {
                return array_map(fn() => ['status'=>200,'body'=>['data'=>[]]],$requests);
            }
        };
        $service = new PromotionApplicationCorrectionService($db,new PromotionService($db,$api));
        try {
            $service->applyVoidCorrection($store,71,null,$id,'Fixture review',['actor_user_id'=>'tester'],true,'fixture');
            self::fail('Expected lost response');
        } catch (\RuntimeException $e) {
            self::assertSame('Fixture lost response',$e->getMessage());
        }
        $key = (int)$db->fetchOne("SELECT id FROM promotion_application_corrections WHERE store_hash=?",[$store])['id'];
        $trigger = 'fixture_failure_' . bin2hex(random_bytes(4));
        $db->query("CREATE TRIGGER $trigger BEFORE UPDATE ON promotion_application_corrections FOR EACH ROW
            BEGIN IF @simulate_failure=1 AND NEW.status='applied' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture finalization failure'; END IF; END");
        try {
            $db->query('SET @simulate_failure=1');
            try {
                $service->resume($store,$key);
                self::fail('Expected finalization failure');
            } catch (\Exception $e) {
                self::assertStringContainsString('fixture finalization failure',$e->getMessage());
            }
            $db->query('SET @simulate_failure=0');
            $journal = $db->fetchOne('SELECT status,after_state FROM promotion_application_corrections WHERE store_hash=? AND id=?',[$store,$key]);
            self::assertSame('pending',$journal['status']);
            self::assertSame('restored',json_decode($journal['after_state'],true)['promotion_result']['status']);
            $service->resume($store,$key);
            $service->resume($store,$key);
            self::assertSame(1,$api->writes);
            self::assertSame(65.0,$api->sale);
            self::assertSame('applied',$db->fetchOne('SELECT status FROM promotion_application_corrections WHERE store_hash=? AND id=?',[$store,$key])['status']);
        } finally {
            $db->query("DROP TRIGGER $trigger");
        }
    }

    public function testQuickRefreshAdvancesOnlyAfterCompletePagination(): void {
        $store = $this->db->getStoreContext();
        $this->db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at,catalog_synced_until)
            VALUES (?,'fixture','fixture',NOW(),'2024-04-03 12:00:00')",[$store]);
        $api = new class extends BigCommerceAPI {
            public bool $fail = true;
            public array $filters;
            public function __construct() {}
            public function getTaxSettings(): array { return []; }
            protected function request($method,$endpoint,$data=null) {
                throw new \LogicException('Unexpected fixture request');
            }
            public function eachProductPage(array $filters,callable $callback): void {
                $this->filters = $filters;
                $callback([['id'=>11,'name'=>'Fixture','price'=>100,'variants'=>[]]]);
                if ($this->fail) { throw new \RuntimeException('Fixture interruption'); }
                $callback([['id'=>12,'name'=>'Another fixture','price'=>50,'variants'=>[]]]);
            }
        };
        $cache = new ProductCacheService($this->db,$api);
        try {
            $cache->syncModifiedProducts();
            self::fail('Expected interruption');
        } catch (\RuntimeException $e) {
            self::assertSame('Fixture interruption',$e->getMessage());
        }
        self::assertSame('2024-04-03 12:00:00',$this->db->fetchOne('SELECT catalog_synced_until FROM bigcommerce_stores WHERE store_hash=?',[$store])['catalog_synced_until']);
        $api->fail = false;
        $result = $cache->syncModifiedProducts();
        self::assertSame('2024-04-03T11:50:00+00:00',$api->filters['date_modified:min']);
        self::assertSame(2,$result['updated']);
        self::assertEquals(2,$this->db->fetchOne('SELECT COUNT(*) AS n FROM products_cache WHERE store_hash=?',[$store])['n']);
    }

    public function testGroupedHistoryPreservesCurrencyAndReferenceCutoffs(): void {
        $store = $this->db->getStoreContext();
        foreach ([['2024-01-01',120,'EUR'],['2024-02-05',99,'EUR'],['2024-02-10',80,'EUR'],['2024-02-10',10,'USD']] as [$at,$price,$currency]) {
            $this->db->query('INSERT INTO product_price_history(store_hash,product_id,price,currency,recorded_at)
                VALUES (?,15,?,?,?)',[$store,$price,$currency,$at]);
        }
        $pricing = new OmnibusPricingService($this->db);
        $args = [$store,15,null,'EUR',99,new \DateTimeImmutable('2024-02-06')];
        $before = $pricing->getDisplayData(...$args);
        $pricing->prefetchHistory($store,[15,16]);
        self::assertSame($before,$pricing->getDisplayData(...$args));
    }

    public function testClaimRecoveryFencesOldWorkerAcrossConnections(): void {
        // The fixture schema belongs exclusively to this test run.
        $store = $this->db->getStoreContext();
        $first = new QueueService($store,$this->db);
        $id = $first->createJob('sync_promotion',null,2);
        $job = $first->claim();
        self::assertEquals($id,$job['id']);
        $other = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(Database::class,'__construct'))->invoke($other);
        $second = new QueueService($store,$other);
        self::assertNull($second->claim());
        $first->checkpoint($job,['processed'=>1,'cursor'=>81]);
        $this->db->query('UPDATE sync_jobs SET lease_until=NOW()-INTERVAL 1 SECOND WHERE store_hash=? AND id=?',[$store,$id]);
        $recovered = $second->claim();
        self::assertNotSame($job['lease_token'],$recovered['lease_token']);
        self::assertSame(81,json_decode($recovered['checkpoint'],true)['cursor']);
        $first->failClaim($job,'expired worker');
        $second->checkpoint($recovered,['processed'=>2],'completed','success');
        $this->expectExceptionMessage('Job reservation expired');
        $first->checkpoint($job,['processed'=>0]);
    }

    public function testWorkerResumesDeferredWebhookBatchAndCommitsOnePartialSummary(): void {
        $db = $this->db;
        $store = $db->getStoreContext();
        $db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at)
            VALUES (?,'fixture','fixture',NOW())",[$store]);
        // Neither fixture event can enter a catalog API path.
        $db->query("INSERT INTO webhook_events(store_hash,scope,resource_id,resource_type,payload,processed)
            VALUES (?,'test',1,'product','{}',1)",[$store]);
        $first = (int)$db->lastInsertId();
        $db->query("INSERT INTO webhook_events(store_hash,scope,resource_id,resource_type,payload)
            VALUES (?,'test',2,'product','{}')",[$store]);
        $second = (int)$db->lastInsertId();
        $db->query("INSERT INTO sync_jobs(store_hash,job_type,status,total_items,payload,attempts,created_at)
            VALUES (?,'webhook_event','pending',2,?,2,NOW())",[$store,json_encode(['webhook_event_ids'=>[$first,$second]])]);
        $job = (int)$db->lastInsertId();
        $worker = <<<'PHP'
require 'config.php';
$n = getenv('PROMORA_TEST_DATABASE');
$port = (int)getenv('PROMORA_TEST_MYSQL_PORT');
if (!preg_match('/^promora_test_[a-z0-9_]+$/D',$n) || $port < 1024 || $port === 3306) exit(2);
Config::$DB_HOST='127.0.0.1;port='.$port;
Config::$DB_NAME=$n;
Config::$DB_USER=getenv('PROMORA_TEST_USER') ?: 'root';
Config::$DB_PASS=getenv('PROMORA_TEST_PASSWORD') ?: '';
$_ENV['PROMORA_WORKER_STORES']=$argv[1];
$_ENV['PROMORA_LOG_DIR']=$argv[2];
putenv('WEBHOOK_EVENT_BATCH_LIMIT=1');
require 'bin/worker.php';
PHP;
        $dir = sys_get_temp_dir() . '/promora-worker-' . bin2hex(random_bytes(6));
        try {
            for ($i=0;$i<2;$i++) {
                $proc = proc_open([PHP_BINARY,'-r',$worker,$store,$dir],[1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__,2));
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0,proc_close($proc),$output);
                if ($i === 0) {
                    self::assertSame('pending',$db->fetchOne('SELECT status FROM sync_jobs WHERE store_hash=? AND id=?',[$store,$job])['status']);
                    self::assertEquals(0,$db->fetchOne('SELECT COUNT(*) AS n FROM sync_log WHERE store_hash=?',[$store])['n']);
                    $db->query('UPDATE sync_jobs SET next_run_at=NOW() WHERE store_hash=? AND id=?',[$store,$job]);
                }
            }
            $row = $db->fetchOne('SELECT outcome,processed_items FROM sync_jobs WHERE store_hash=? AND id=?',[$store,$job]);
            self::assertSame('partial',$row['outcome']);
            self::assertEquals(2,$row['processed_items']);
            self::assertNotNull($db->fetchOne('SELECT terminal_at FROM webhook_events WHERE store_hash=? AND id=?',[$store,$second])['terminal_at']);
            self::assertEquals(1,$db->fetchOne('SELECT COUNT(*) AS n FROM sync_log WHERE store_hash=? AND errors=1',[$store])['n']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) { unlink($file); }
            if (is_dir($dir)) { rmdir($dir); }
        }
    }

    public function testRetentionSupportsLegacyTimeColumnAndIsolatesStores(): void {
        $db = $this->db;
        $db->query('CREATE TEMPORARY TABLE webhook_events(id INT PRIMARY KEY,store_hash VARCHAR(20),received_at DATETIME,
            terminal_at DATETIME,processed TINYINT)');
        $db->query("INSERT INTO webhook_events VALUES (1,'a',NOW()-INTERVAL 100 DAY,NULL,1),
            (2,'b',NOW()-INTERVAL 100 DAY,NULL,1),(3,'a',NOW()-INTERVAL 100 DAY,NULL,0),
            (4,'a',NOW()-INTERVAL 100 DAY,NOW()-INTERVAL 95 DAY,0)");
        $maintenance = new OperationalRetention($db);
        $before = $maintenance->run('a',false);
        self::assertEquals(1,$before['processed_webhooks']['remaining']);
        self::assertSame(0,$before['processed_webhooks']['deleted']);
        $after = $maintenance->run('a',true);
        self::assertSame(1,$after['failed_webhooks']['deleted']);
        self::assertSame([2,3],array_column($db->fetchAll('SELECT id FROM webhook_events ORDER BY id'),'id'));
    }

    public function testPartialCategoryBackfillDoesNotHideRowsAndResumes(): void {
        $store = $this->db->getStoreContext();
        $other = $store . '_other';
        $this->db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at)
            VALUES (?,'fixture','fixture',NOW()),(?,'fixture','fixture',NOW())", [$store,$other]);
        $values = [];
        for ($id = 1; $id <= 501; $id++) {
            $values[] = [$store . '_' . $id, $store, $id, $id === 501 ? '["408"]' : '[408]'];
        }
        $values[] = [$other . '_1',$other,1,'[408]'];
        $marks = implode(',', array_fill(0, count($values), "(?,?,?,'Fixture',10,?,NOW())"));
        $this->db->query("INSERT INTO products_cache(id,store_hash,product_id,name,price,categories,cached_at)
            VALUES $marks", array_merge(...$values));
        $this->db->query("INSERT INTO product_category_index(store_hash,cache_row_id,product_id,category_id)
            VALUES (?,?,1,408)", [$store,$store . '_1']);

        $api = new class extends BigCommerceAPI {
            public function __construct() {}
        };
        $cache = new ProductCacheService($this->db,$api);
        $index = new ProductCategoryIndex($this->db,$store);
        $filters = ['categories:in'=>[408]];
        self::assertSame(501,$cache->countProductsByFilters($filters));
        self::assertSame(500,$index->rebuildBatch());
        self::assertSame(501,$cache->countProductsByFilters($filters));
        self::assertSame(1,$index->rebuildBatch());
        self::assertSame(501,$cache->countProductsByFilters($filters));
        self::assertSame(0,$index->rebuildBatch());

        $service = new PromotionService($this->db, $api);
        $preview = $service->previewPromotionProducts($filters, 10, null, ['include_total'=>false]);
        self::assertSame(501, $preview['total_products']);
        $cursor = $preview['next_cursor'];
        self::assertNotEmpty($cursor);
        $before = $this->db->getQueryCount();
        $withoutCount = $service->previewPromotionProducts($filters, 10, null, ['cursor'=>$cursor, 'include_total'=>false]);
        $withoutQueries = $this->db->getQueryCount() - $before;
        $before = $this->db->getQueryCount();
        $withCount = $service->previewPromotionProducts($filters, 10, null, ['cursor'=>$cursor]);
        self::assertSame($withoutQueries + 1, $this->db->getQueryCount() - $before);
        self::assertNull($withoutCount['total_products']);
        self::assertSame($withCount['products'], $withoutCount['products']);

        self::assertSame(0,(int)$this->db->fetchOne(
            'SELECT category_index_ready FROM products_cache WHERE store_hash=?', [$other]
        )['category_index_ready']);
    }

    public function testChangingRulesStartsFreshAndZeroPriceDoesNotBlockNextItem(): void {
        $store = $this->db->getStoreContext();
        $this->db->query("INSERT INTO bigcommerce_stores(store_hash,access_token,context,installed_at)
            VALUES (?,'fixture','fixture',NOW())", [$store]);
        $this->db->query("INSERT INTO products_cache(id,store_hash,product_id,name,price,cached_at)
            VALUES (?,?,1,'Small price',1,NOW()),(?,?,2,'Large price',100,NOW())",
            [$store . '_1',$store,$store . '_2',$store]);

        $other = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(Database::class,'__construct'))->invoke($other);
        $api = new class($other, $store) extends BigCommerceAPI {
            public array $writes = [];
            public function __construct(private Database $other, private string $store) {}
            protected function request($method,$endpoint,$data=null) {
                if ($method !== 'GET' || $endpoint !== 'catalog/products/2') {
                    throw new \LogicException('Unexpected fixture request');
                }
                return ['status'=>200,'body'=>['data'=>['id'=>2,'sale_price'=>null]]];
            }
            public function batchUpdateProducts($updates) {
                $lock = $this->other->fetchOne('SELECT GET_LOCK(?,0) AS acquired', ['promotion_rules:' . sha1($this->store)]);
                TestCase::assertSame(0,(int)$lock['acquired']);
                $this->writes = array_merge($this->writes,$updates);
                return [['success'=>true,'product_id'=>2]];
            }
            public function multiRequest(array $requests): array {
                $results = [];
                foreach ($requests as $key=>$request) {
                    $results[$key] = ['status'=>200,'body'=>['data'=>$request['method']==='GET' ? [] : ['id'=>12]]];
                }
                return $results;
            }
        };
        \Config::$CUSTOM_FIELD_NAME = 'Promotion';
        $service = new PromotionService($this->db,$api);
        $data = [
            'name'=>'Sample','discount_percent'=>20,'start_date'=>date('Y-m-d H:i:s',time()-3600),
            'end_date'=>date('Y-m-d H:i:s',time()+3600),'filters'=>['product_id'=>2],
        ];
        $promotion = (int)$service->createPromotion($data);
        $queue = new QueueService($store,$this->db);
        $oldJob = $queue->claim();
        self::assertSame($promotion,(int)$oldJob['promotion_id']);
        $queue->checkpoint($oldJob,['processed'=>1,'cursor'=>['product_id'=>2,'variant_sort_id'=>0,'id'=>$store.'_2']], 'pending');
        $data['discount_percent'] = 99.99;
        $data['filters'] = [];
        $service->updatePromotion($promotion,$data);

        $fresh = $this->db->fetchOne("SELECT id,checkpoint FROM sync_jobs WHERE store_hash=? AND promotion_id=?
            AND status='pending' AND checkpoint IS NULL", [$store,$promotion]);
        self::assertNotSame((int)$oldJob['id'], (int)$fresh['id']);
        $this->db->query("UPDATE sync_jobs SET status='completed' WHERE store_hash=? AND id=?", [$store,$oldJob['id']]);
        self::assertSame((int)$fresh['id'],(int)$queue->claim()['id']);
        $preview = $service->previewPromotionProducts([],99.99);
        self::assertFalse($preview['products'][0]['will_apply']);
        self::assertSame('non_positive_promotion_price',$preview['products'][0]['promotion_invalid_reason']);
        $batch = $service->syncSinglePromotionBatch($promotion,10);
        self::assertSame(1,$batch['zero_price_skipped']);
        self::assertSame(1,$batch['processed']);
        self::assertSame(0,$batch['errors']);
        self::assertSame([2],array_column($api->writes,'product_id'));
        self::assertEquals(0.01,$api->writes[0]['sale_price']);
    }

    public function testArrivalDuringClaimKeepsBothWebhookPayloads(): void {
        $store = $this->db->getStoreContext();
        $workerDb = (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(Database::class,'__construct'))->invoke($workerDb);
        $worker = new QueueService($store,$workerDb);
        $incoming = new class($worker) extends Database {
            public ?array $claimed = null;
            public bool $claimOnLookup = false;
            public function __construct(private QueueService $worker) {
                (new \ReflectionMethod(Database::class,'__construct'))->invoke($this);
            }
            public function fetchOne($sql,$params = []) {
                $result = parent::fetchOne($sql,$params);
                if ($this->claimOnLookup && str_contains($sql,'checkpoint IS NULL AND attempts=0')) {
                    $this->claimOnLookup = false;
                    $this->claimed = $this->worker->claim();
                }
                return $result;
            }
        };
        $producer = new QueueService($store,$incoming);
        $first = $producer->createWebhookEventJob(1001);
        $incoming->claimOnLookup = true;
        $second = $producer->createWebhookEventJob(1002);
        self::assertSame('claimed_during_merge',$second['reason']);
        self::assertEquals($first['job_id'],$incoming->claimed['id']);
        self::assertSame([1001],$worker->extractWebhookEventIdsFromPayload($incoming->claimed['payload']));
        $next = $worker->claim();
        self::assertEquals($second['job_id'],$next['id']);
        self::assertSame([1002],$worker->extractWebhookEventIdsFromPayload($next['payload']));
        $worker->deferForPromotionRules($next);
        $deferred = $workerDb->fetchOne("SELECT status,attempts,checkpoint,next_run_at FROM sync_jobs WHERE store_hash=? AND id=?", [$store,$next['id']]);
        self::assertSame('pending',$deferred['status']);
        self::assertSame(0,(int)$deferred['attempts']);
        self::assertNull($deferred['checkpoint']);
        self::assertNotNull($deferred['next_run_at']);
    }
}
