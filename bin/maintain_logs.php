<?php

use App\Models\Database;
use App\Services\OperationalRetention;
use App\Support\CronAuth;
use App\Support\OperationalLog;

require_once dirname(__DIR__) . '/config.php';
CronAuth::enforce();

$cli = PHP_SAPI === 'cli';
if ($cli) {
    $options = getopt('', ['store:', 'all-active', 'apply', 'dry-run', 'archive-legacy']);
} else {
    header('Content-Type: application/json');
    $options = ['store' => $_GET['store'] ?? ''];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mode'] ?? '') === 'apply') {
        $options['apply'] = true;
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(400);
        exit('{"error":"Use GET for dry-run, or POST mode=apply"}');
    }
}

$allActive = $cli && isset($options['all-active']);
$store = $options['store'] ?? '';
$apply = isset($options['apply']);
$archiveLegacy = isset($options['archive-legacy']);
$hasStoreOption = $cli && (isset($options['store']) || in_array('--store', $argv, true));
$validScope = $allActive ? !$hasStoreOption : (is_string($store) && trim($store) !== '');
if (!$validScope || ($archiveLegacy && !$apply) || ($apply && isset($options['dry-run']))) {
    if ($cli) {
        fwrite(STDERR, "Usage: php bin/maintain_logs.php (--store=STORE | --all-active) [--dry-run|--apply [--archive-legacy]]\n");
    } else {
        http_response_code(400);
        echo '{"error":"A store is required"}';
    }
    exit(2);
}

$db = Database::getInstance();
$retention = new OperationalRetention($db);
$exitCode = 0;

if ($allActive) {
    $report = ['mode' => $apply ? 'apply' : 'dry-run', 'stores' => []];
    $stores = $db->fetchAll('SELECT store_hash FROM bigcommerce_stores WHERE is_active = 1 ORDER BY store_hash');
    foreach ($stores as ['store_hash' => $hash]) {
        try {
            $report['stores'][] = ['store_hash' => $hash, 'retention' => $retention->run($hash, $apply)];
        } catch (Throwable $error) {
            $report['stores'][] = ['store_hash' => $hash, 'error' => $error->getMessage()];
            $exitCode = 1;
        }
    }
} else {
    $report = $retention->run(trim($store), $apply);
}

try {
    $report['legacy_files'] = OperationalLog::legacyFiles($archiveLegacy);
    if ($apply) {
        OperationalLog::maintain();
    }
} catch (Throwable $error) {
    if (!$allActive) {
        throw $error;
    }
    $report['file_error'] = $error->getMessage();
    $exitCode = 1;
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
exit($exitCode);
