<?php
namespace App\Services;

use App\Models\Database;

final class ProductCategoryIndex {
    private ?bool $available = null;

    public function __construct(private Database $db, private string $store) {}

    public static function categoryIds($categories): array {
        if (is_string($categories)) {
            $categories = json_decode($categories, true);
        }
        $ids = [];
        foreach (is_array($categories) ? $categories : [] as $value) {
            if ((is_int($value) || is_float($value) || is_string($value))
                && (string)(int)$value === (string)$value && (int)$value > 0) {
                $ids[(int)$value] = (int)$value;
            }
        }
        return array_values($ids);
    }

    public function available(): bool {
        return $this->available ??= (bool)$this->db->fetchOne("SHOW COLUMNS FROM products_cache LIKE 'category_index_ready'")
            && (bool)$this->db->fetchOne("SHOW TABLES LIKE 'product_category_index'");
    }

    public function rebuildBatch(): int {
        if (!$this->available()) {
            throw new \RuntimeException('Apply the category index migration first.');
        }
        return $this->db->transaction(function (): int {
            $rows = $this->db->fetchAll("SELECT id, product_id, categories FROM products_cache
                WHERE store_hash=? AND category_index_ready=0 ORDER BY id LIMIT 500 FOR UPDATE", [$this->store]);
            $this->replaceRows($rows);
            return count($rows);
        });
    }

    /** Called in the transaction that wrote these cache rows. */
    public function refreshRows(array $cacheIds): void {
        $marks = implode(',', array_fill(0, count($cacheIds), '?'));
        $rows = $this->db->fetchAll("SELECT id, product_id, categories FROM products_cache
            WHERE store_hash=? AND id IN ($marks)", [$this->store, ...$cacheIds]);
        $this->replaceRows($rows);
    }

    public function deleteRow(string $cacheId): void {
        if ($this->available()) {
            $this->db->query('DELETE FROM product_category_index WHERE store_hash=? AND cache_row_id=?', [$this->store, $cacheId]);
        }
    }

    public function deleteProduct(int $productId): void {
        if ($this->available()) {
            $this->db->query('DELETE FROM product_category_index WHERE store_hash=? AND product_id=?', [$this->store, $productId]);
        }
    }

    public function predicate(array $categoryIds, array &$params): string {
        $parts = [];
        $indexed = $this->available();
        if ($indexed) {
            $marks = implode(',', array_fill(0, count($categoryIds), '?'));
            $parts[] = "(pc.category_index_ready=1 AND EXISTS (
                SELECT 1 FROM product_category_index pci
                WHERE pci.store_hash=pc.store_hash AND pci.cache_row_id=pc.id AND pci.category_id IN ($marks)))";
            array_push($params, ...$categoryIds);
        }

        $jsonTerms = [];
        foreach ($categoryIds as $id) {
            $jsonTerms[] = "(JSON_CONTAINS(pc.categories, ?, '$') OR JSON_CONTAINS(pc.categories, ?, '$'))";
            array_push($params, json_encode($id), json_encode((string)$id));
        }
        $fallback = '(' . implode(' OR ', $jsonTerms) . ')';
        $parts[] = $indexed ? "(pc.category_index_ready=0 AND $fallback)" : $fallback;
        return ' AND (' . implode(' OR ', $parts) . ')';
    }

    private function replaceRows(array $rows): void {
        if (!$rows) {
            return;
        }
        $ids = array_column($rows, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->db->query("DELETE FROM product_category_index WHERE store_hash=? AND cache_row_id IN ($marks)", [$this->store, ...$ids]);

        $entries = [];
        foreach ($rows as $row) {
            foreach (self::categoryIds($row['categories']) as $categoryId) {
                $entries[] = [$this->store, $row['id'], $row['product_id'], $categoryId];
            }
        }
        foreach (array_chunk($entries, 1000) as $batch) {
            $values = implode(',', array_fill(0, count($batch), '(?,?,?,?)'));
            $this->db->query("INSERT INTO product_category_index (store_hash,cache_row_id,product_id,category_id)
                VALUES $values", array_merge(...$batch));
        }
        $this->db->query("UPDATE products_cache SET category_index_ready=1 WHERE store_hash=? AND id IN ($marks)", [$this->store, ...$ids]);
    }
}
