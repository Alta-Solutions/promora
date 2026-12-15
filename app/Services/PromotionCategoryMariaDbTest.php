<?php
namespace App\Services;

use App\Models\Database;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class PromotionCategoryMariaDbTest extends TestCase {
    public function testOverlappingPromotionsAndPreexistingMembership(): void {
        $name = getenv('PROMORA_TEST_DATABASE') ?: '';
        $port = (int)getenv('PROMORA_TEST_MYSQL_PORT');
        if (!preg_match('/^promora_test_[a-z0-9_]+$/D', $name) || $port < 1024 || $port === 3306) {
            self::markTestSkipped('Requires a dedicated MariaDB test schema and port.');
        }
        require_once dirname(__DIR__, 2) . '/config.php';
        \Config::$DB_HOST = '127.0.0.1;port=' . $port;
        \Config::$DB_NAME = $name;
        \Config::$DB_USER = getenv('PROMORA_TEST_USER') ?: 'root';
        \Config::$DB_PASS = getenv('PROMORA_TEST_PASSWORD') ?: '';
        $db = Database::getInstance();
        $store = 'test_cat_' . bin2hex(random_bytes(6));
        $db->setStoreContext($store);
        $promotions = [];
        foreach ([1, 2] as $number) {
            $db->query("INSERT INTO promotions
                (store_hash,name,discount_percent,start_date,end_date,filters,status,created_at,
                 category_assignment_enabled,promotion_category_id)
                VALUES (?,?,20,NOW()-INTERVAL 1 HOUR,NOW()+INTERVAL 1 HOUR,'{}','active',NOW(),1,55)",
                [$store, 'Promo ' . $number]);
            $promotions[] = (int)$db->lastInsertId();
        }
        foreach ([
            [81, null, '[]'], [81, 811, '[]'], [81, 812, '[]'], [82, null, '[7,55]'],
        ] as [$productId, $variantId, $categories]) {
            $db->query('INSERT INTO products_cache
                (id,store_hash,type,product_id,variant_id,categories,price,cached_at)
                VALUES (?,?,?,?,?,?,100,NOW())', [
                $store . '_' . $productId . '_' . ($variantId ?? 'parent'), $store,
                $variantId === null ? 'product' : 'variant', $productId, $variantId, $categories,
            ]);
        }
        $db->query('INSERT INTO products_cache
            (id,store_hash,product_id,categories,price,cached_at) VALUES (?,?,81,?,100,NOW())',
            [$store . '_foreign', $store . '_other', '[99]']);
        foreach ([[$promotions[0], 81, 811], [$promotions[1], 81, 812], [$promotions[0], 82, null]] as [$promo, $productId, $variantId]) {
            $db->query('INSERT INTO promotion_products
                (store_hash,promotion_id,product_id,variant_id,product_name,original_price,promo_price)
                VALUES (?,?,?,?,?,100,80)', [$store, $promo, $productId, $variantId, 'Fixture']);
        }
        $api = new class extends BigCommerceAPI {
            public array $remote = ['82:55' => true];
            public array $adds = [];
            public array $removes = [];
            public bool $loseFirstAddResponse = true;
            public function __construct() {}
            public function hasProductCategoryAssignment(int $productId, int $categoryId): bool {
                return isset($this->remote[$productId . ':' . $categoryId]);
            }
            public function addProductCategoryAssignment(int $productId, int $categoryId): void {
                $key = $productId . ':' . $categoryId;
                $this->adds[] = $key;
                $this->remote[$key] = true;
                if ($this->loseFirstAddResponse) {
                    $this->loseFirstAddResponse = false;
                    throw new \RuntimeException('Simulated lost response');
                }
            }
            public function removeProductCategoryAssignment(int $productId, int $categoryId): void {
                $key = $productId . ':' . $categoryId;
                $this->removes[] = $key;
                unset($this->remote[$key]);
            }
        };
        $service = new PromotionCategoryService($db, $api);
        try {
            $service->reconcilePage(0);
            self::fail('Expected a simulated lost response.');
        } catch (\RuntimeException $e) {
            self::assertSame('Simulated lost response', $e->getMessage());
        }
        $service->reconcilePage(0);
        $service->reconcilePage(0);
        self::assertSame(['81:55'], $api->adds);
        self::assertSame([], $api->removes);
        self::assertSame([55], json_decode($db->fetchOne('SELECT categories FROM products_cache WHERE id=?',
            [$store . '_81_parent'])['categories'], true));
        self::assertSame([55], json_decode($db->fetchOne('SELECT categories FROM products_cache WHERE id=?',
            [$store . '_81_811'])['categories'], true));
        self::assertSame([7, 55], json_decode($db->fetchOne('SELECT categories FROM products_cache WHERE id=?',
            [$store . '_82_parent'])['categories'], true));
        self::assertSame(3, (int)$db->fetchOne('SELECT COUNT(*) AS total FROM promotion_category_claims WHERE store_hash=?', [$store])['total']);
        $db->query("UPDATE promotions SET status='expired' WHERE store_hash=? AND id=?", [$store, $promotions[0]]);
        $service->reconcilePage(0);
        self::assertSame([], $api->removes);
        $db->query("UPDATE promotions SET status='expired' WHERE store_hash=? AND id=?", [$store, $promotions[1]]);
        $service->reconcilePage(0);
        self::assertSame(['81:55'], $api->removes);
        self::assertTrue(isset($api->remote['82:55']));
        self::assertSame([], json_decode($db->fetchOne('SELECT categories FROM products_cache WHERE id=?',
            [$store . '_81_parent'])['categories'], true));
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) AS total FROM product_category_index
            WHERE store_hash=? AND product_id=81 AND category_id=55', [$store])['total']);
        self::assertSame('[99]', $db->fetchOne('SELECT categories FROM products_cache WHERE id=?', [$store . '_foreign'])['categories']);
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) AS total FROM promotion_category_assignments WHERE store_hash=?', [$store])['total']);
    }
}
