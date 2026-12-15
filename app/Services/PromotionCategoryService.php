<?php
namespace App\Services;

use App\Models\Database;

final class PromotionCategoryService {
    private string $store;

    public function __construct(private Database $db, private BigCommerceAPI $api) {
        $this->store = (string)$db->getStoreContext();
        if ($this->store === '') {
            throw new \RuntimeException('Store context required for promotion categories.');
        }
    }

    public function reconcilePage(int $afterProductId, int $limit = 50): array {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->fetchAll("SELECT product_id FROM (
                SELECT pp.product_id FROM promotion_products pp
                JOIN promotions p ON p.store_hash=pp.store_hash AND p.id=pp.promotion_id
                WHERE pp.store_hash=? AND p.category_assignment_enabled=1
                UNION SELECT product_id FROM promotion_category_claims WHERE store_hash=?
                UNION SELECT product_id FROM promotion_category_assignments WHERE store_hash=?
            ) candidates WHERE product_id>? ORDER BY product_id LIMIT {$limit}",
            [$this->store, $this->store, $this->store, $afterProductId]);
        foreach ($rows as $row) {
            $this->reconcileProduct((int)$row['product_id']);
        }
        return ['visited' => count($rows), 'after_product_id' => $rows
            ? (int)end($rows)['product_id'] : $afterProductId];
    }

    public function reconcileProduct(int $productId): void {
        if ($productId <= 0) return;
        $lock = 'promo_category:' . sha1($this->store . ':' . $productId);
        if (empty($this->db->fetchOne('SELECT GET_LOCK(?,5) AS acquired', [$lock])['acquired'])) {
            throw new \RuntimeException("Category assignment for product {$productId} is busy.");
        }
        try {
            $desired = $this->db->fetchAll("SELECT DISTINCT p.id AS promotion_id, p.promotion_category_id AS category_id
                FROM promotion_products pp JOIN promotions p
                  ON p.store_hash=pp.store_hash AND p.id=pp.promotion_id
                WHERE pp.store_hash=? AND pp.product_id=? AND p.category_assignment_enabled=1
                  AND p.promotion_category_id IS NOT NULL AND p.status='active'
                  AND p.start_date<=NOW() AND p.end_date>=NOW()",
                [$this->store, $productId]);
            $this->db->query('DELETE FROM promotion_category_claims WHERE store_hash=? AND product_id=?',
                [$this->store, $productId]);
            $categories = [];
            foreach ($desired as $claim) {
                $categoryId = (int)$claim['category_id'];
                $categories[$categoryId] = true;
                $this->db->query('INSERT IGNORE INTO promotion_category_claims
                    (store_hash,promotion_id,product_id,category_id) VALUES (?,?,?,?)',
                    [$this->store, (int)$claim['promotion_id'], $productId, $categoryId]);
            }
            $recorded = $this->db->fetchAll('SELECT * FROM promotion_category_assignments
                WHERE store_hash=? AND product_id=?', [$this->store, $productId]);
            $byCategory = [];
            foreach ($recorded as $row) $byCategory[(int)$row['category_id']] = $row;
            foreach (array_keys($categories) as $categoryId) {
                $this->ensureAssignment($productId, $categoryId, $byCategory[$categoryId] ?? null);
            }
            foreach ($byCategory as $categoryId => $row) {
                if (!isset($categories[$categoryId])) {
                    $this->releaseAssignment($productId, $categoryId, $row);
                }
            }
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function ensureAssignment(int $productId, int $categoryId, ?array $record): void {
        if ($record === null) {
            $preexisting = $this->api->hasProductCategoryAssignment($productId, $categoryId);
            $this->db->query('INSERT INTO promotion_category_assignments
                (store_hash,product_id,category_id,preexisting,state) VALUES (?,?,?,?,?)',
                [$this->store, $productId, $categoryId, (int)$preexisting,
                    $preexisting ? 'pending_cache_add' : 'pending_add']);
            $record = ['preexisting' => (int)$preexisting,
                'state' => $preexisting ? 'pending_cache_add' : 'pending_add'];
        }
        if ($record['state'] === 'active') return;
        if ($record['state'] !== 'pending_cache_add') {
            if (!$this->api->hasProductCategoryAssignment($productId, $categoryId)) {
                $this->api->addProductCategoryAssignment($productId, $categoryId);
            }
            $this->db->query("UPDATE promotion_category_assignments SET state='pending_cache_add'
                WHERE store_hash=? AND product_id=? AND category_id=?", [$this->store, $productId, $categoryId]);
        }
        $this->updateCache($productId, $categoryId, true);
        $this->db->query("UPDATE promotion_category_assignments SET state='active'
            WHERE store_hash=? AND product_id=? AND category_id=?", [$this->store, $productId, $categoryId]);
    }

    private function releaseAssignment(int $productId, int $categoryId, array $record): void {
        if (!(bool)$record['preexisting']) {
            $this->db->query("UPDATE promotion_category_assignments SET state='pending_remove'
                WHERE store_hash=? AND product_id=? AND category_id=?", [$this->store, $productId, $categoryId]);
            if ($this->api->hasProductCategoryAssignment($productId, $categoryId)) {
                $this->api->removeProductCategoryAssignment($productId, $categoryId);
            }
            $this->updateCache($productId, $categoryId, false);
        }
        $this->db->query('DELETE FROM promotion_category_assignments
            WHERE store_hash=? AND product_id=? AND category_id=?', [$this->store, $productId, $categoryId]);
    }

    private function updateCache(int $productId, int $categoryId, bool $add): void {
        $rows = $this->db->fetchAll('SELECT id,categories FROM products_cache
            WHERE store_hash=? AND product_id=?', [$this->store, $productId]);
        $remoteCategories = null;
        foreach ($rows as $row) {
            $categories = json_decode((string)$row['categories'], true);
            if (!is_array($categories)) {
                $remoteCategories ??= $this->api->getProductCategoryIds($productId);
                $categories = $remoteCategories;
            } else {
                $categories = array_values(array_unique(array_map('intval', $categories)));
                $categories = $add ? array_values(array_unique([...$categories, $categoryId]))
                    : array_values(array_diff($categories, [$categoryId]));
            }
            $this->db->query('UPDATE products_cache SET categories=? WHERE store_hash=? AND id=?',
                [json_encode($categories), $this->store, $row['id']]);
            if ($add) {
                $this->db->query('INSERT IGNORE INTO product_category_index
                    (store_hash,cache_row_id,product_id,category_id) VALUES (?,?,?,?)',
                    [$this->store, $row['id'], $productId, $categoryId]);
            } else {
                $this->db->query('DELETE FROM product_category_index
                    WHERE store_hash=? AND cache_row_id=? AND category_id=?',
                    [$this->store, $row['id'], $categoryId]);
            }
        }
    }
}
