<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';

use App\Models\Database;
use App\Services\ProductCategoryIndex;

$options = getopt('', ['store-hash:', 'max-batches:']);
$store = trim((string)($options['store-hash'] ?? ''));
$maxBatches = filter_var($options['max-batches'] ?? '20', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 1000],
]);
if ($store === '' || $maxBatches === false) {
    fwrite(STDERR, "Usage: php bin/rebuild_category_index.php --store-hash=STORE [--max-batches=20]\n");
    exit(2);
}

try {
    $db = Database::getInstance();
    if (!$db->fetchOne('SELECT id FROM bigcommerce_stores WHERE store_hash=?', [$store])) {
        throw new RuntimeException('Unknown store.');
    }
    $index = new ProductCategoryIndex($db, $store);
    $processed = 0;
    for ($batch = 0; $batch < $maxBatches; $batch++) {
        $count = $index->rebuildBatch();
        $processed += $count;
        if ($count < 500) {
            break;
        }
    }
    $remaining = $db->fetchOne('SELECT COUNT(*) AS total FROM products_cache
        WHERE store_hash=? AND category_index_ready=0', [$store]);
    printf("Indexed %d rows. Remaining: %d\n", $processed, $remaining['total']);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
