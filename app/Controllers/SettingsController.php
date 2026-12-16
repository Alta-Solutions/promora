<?php
namespace App\Controllers;

use App\Models\Database;
use App\Services\ProductCacheService;
use App\Services\QueueService;
use App\Support\Csrf;
use App\Support\StoreSettings;
use App\Support\StorePriceTarget;
use App\Support\Translator;

class SettingsController {
    public function index() {
        $db = Database::getInstance();
        $storeHash = $_SESSION['store_hash'] ?? $db->getStoreContext();
        $db->setStoreContext($storeHash);
        StoreSettings::ensureSettingsColumn($db);
        $store = $db->fetchOne(
            "SELECT settings, enable_omnibus FROM bigcommerce_stores WHERE store_hash = ?",
            [$storeHash]
        );
        $settings = json_decode($store['settings'] ?? '{}', true);

        if (!is_array($settings)) {
            $settings = [];
        }

        $settings['allowed_filters'] = $this->normalizeAllowedFilters($settings['allowed_filters'] ?? []);
        $promotionPriceTarget = StorePriceTarget::normalize($settings['promotion_price_target'] ?? null);
        $availableCustomFieldFilters = $this->getAvailableCustomFieldFilters($settings['allowed_filters'], $db);
        $promotionCustomFieldName = $settings['promotion_custom_field_name'] ?? \Config::$CUSTOM_FIELD_NAME;
        $availableLanguages = Translator::availableLocales();
        $currentLanguage = Translator::normalizeLocale($settings['language'] ?? Translator::locale());
        $enableOmnibus = !empty($store['enable_omnibus']);
        $queueService = new QueueService($storeHash);
        $activeOmnibusJob = $queueService->getActiveJobByType('omnibus_sync');

        if (isset($_SESSION['flash_message'])) {
            $flashMessage = $_SESSION['flash_message'];
            $flashType = $_SESSION['flash_type'] ?? 'success';
            unset($_SESSION['flash_message'], $_SESSION['flash_type']);
        }

        require_once __DIR__ . '/../Views/layouts/header.php';
        require_once __DIR__ . '/../Views/settings/index.php';
        require_once __DIR__ . '/../Views/layouts/footer.php';
    }

    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: index.php?route=settings');
            return;
        }

        if (!Csrf::validateRequest()) {
            http_response_code(403);
            $_SESSION['flash_message'] = \trans('settings.flash.csrf_expired_settings');
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        }

        $db = Database::getInstance();
        $storeHash = $_SESSION['store_hash'] ?? $db->getStoreContext();
        $db->setStoreContext($storeHash);
        $enableOmnibus = isset($_POST['enable_omnibus']) ? 1 : 0;
        $rawInput = $_POST['custom_fields'] ?? [];
        $promotionCustomFieldName = trim($_POST['promotion_custom_field_name'] ?? '');
        $language = Translator::normalizeLocale($_POST['language'] ?? Translator::locale());
        $requestedPriceTarget = $_POST['promotion_price_target'] ?? null;
        if ($requestedPriceTarget !== null
            && !in_array($requestedPriceTarget, [StorePriceTarget::VARIANTS, StorePriceTarget::PARENT], true)) {
            $_SESSION['flash_message'] = \trans('settings.flash.invalid_price_target');
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        }

        $filtersArray = is_array($rawInput) ? $rawInput : explode(',', (string)$rawInput);
        $filtersArray = $this->normalizeAllowedFilters($filtersArray);

        $priceTargetBlocker = null;
        try {
            StoreSettings::ensureSettingsColumn($db);
            $store = $db->fetchOne(
                "SELECT settings FROM bigcommerce_stores WHERE store_hash = ?",
                [$storeHash]
            );
            $settings = json_decode($store['settings'] ?? '{}', true);

            if (!is_array($settings)) {
                $settings = [];
            }

            $currentCustomFieldName = trim((string)($settings['promotion_custom_field_name'] ?? \Config::$CUSTOM_FIELD_NAME));
            $nextCustomFieldName = $promotionCustomFieldName !== '' ? $promotionCustomFieldName : \Config::$CUSTOM_FIELD_NAME;

            if ($currentCustomFieldName !== $nextCustomFieldName) {
                $activePromotion = $db->fetchOne(
                    "SELECT id
                     FROM promotions
                     WHERE store_hash = ?
                       AND status = 'active'
                       AND start_date <= NOW()
                       AND end_date >= NOW()
                     LIMIT 1",
                    [$storeHash]
                );

                if ($activePromotion) {
                    $_SESSION['flash_message'] = \trans('settings.flash.custom_field_locked');
                    $_SESSION['flash_type'] = 'error';
                    header('Location: index.php?route=settings');
                    exit;
                }
            }

            (new \App\Services\PromotionService($db))->withPromotionRules(function () use (
                $db, $storeHash, $requestedPriceTarget, $filtersArray,
                $promotionCustomFieldName, $language, $enableOmnibus, &$priceTargetBlocker
            ): void {
                $db->beginTransaction();
                try {
                $current = $db->fetchOne('SELECT settings FROM bigcommerce_stores WHERE store_hash=?', [$storeHash]);
                $currentSettings = json_decode((string)($current['settings'] ?? '{}'), true);
                $currentSettings = is_array($currentSettings) ? $currentSettings : [];
                $requestedPriceTarget ??= StorePriceTarget::normalize($currentSettings['promotion_price_target'] ?? null);
                $priceTargetChanged = StorePriceTarget::normalize($currentSettings['promotion_price_target'] ?? null) !== $requestedPriceTarget;
                if ($priceTargetChanged) {
                    $priceTargetBlocker = $this->findPriceTargetBlocker($db, $storeHash);
                    if ($priceTargetBlocker !== null) {
                        throw new \DomainException($priceTargetBlocker['key']);
                    }
                    if ($requestedPriceTarget === StorePriceTarget::PARENT) {
                        $unverified = $db->fetchOne('SELECT id FROM products_cache WHERE store_hash=?
                            AND variant_id IS NULL AND variant_roster_verified=0 LIMIT 1', [$storeHash]);
                        $failedVerification = $db->fetchOne("SELECT id FROM sync_jobs WHERE store_hash=?
                            AND job_type='verify_variants' AND status='failed' LIMIT 1", [$storeHash]);
                        $unknownPricing = $db->fetchOne('SELECT id FROM products_cache WHERE store_hash=?
                            AND variant_id IS NOT NULL AND price_inherited IS NULL LIMIT 1', [$storeHash]);
                        if ($unknownPricing || $unverified || $failedVerification) {
                            throw new \DomainException('price_target_cache_unknown');
                        }
                        $variantSales = $db->fetchOne('SELECT id FROM products_cache WHERE store_hash=? AND variant_id IS NOT NULL
                            AND sale_price IS NOT NULL AND sale_price>0 LIMIT 1', [$storeHash]);
                        if ($variantSales) {
                            throw new \DomainException('price_target_variant_sales');
                        }
                    }
                }
                $currentSettings['allowed_filters'] = $filtersArray;
                $currentSettings['promotion_custom_field_name'] = $promotionCustomFieldName;
                $currentSettings['language'] = $language;
                $currentSettings['promotion_price_target'] = $requestedPriceTarget;
                $db->query('UPDATE bigcommerce_stores SET settings=?, enable_omnibus=? WHERE store_hash=?',
                    [json_encode($currentSettings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $enableOmnibus, $storeHash]);
                if ($priceTargetChanged && $enableOmnibus) {
                    $count = $this->countOmnibusParentProducts($db, $storeHash);
                    $queued = (new QueueService($storeHash))->createOmnibusSyncJob($count);
                    if (empty($queued['created'])) {
                        throw new \DomainException('price_target_omnibus_queue');
                    }
                }
                $db->commit();
                } catch (\Throwable $e) {
                    $db->rollback();
                    throw $e;
                }
            });

            Translator::setLocale($language);
            $_SESSION['flash_message'] = \trans('settings.flash.saved');
            $_SESSION['flash_type'] = 'success';
            header('Location: index.php?route=settings');
            exit;
        } catch (\DomainException $e) {
            $_SESSION['flash_message'] = \trans('settings.flash.' . $e->getMessage(), $priceTargetBlocker['params'] ?? []);
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        } catch (\Exception $e) {
            error_log("Settings save failed: " . $e->getMessage());
            $_SESSION['flash_message'] = \trans('settings.flash.save_failed');
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        }
    }

    private function findPriceTargetBlocker(Database $db, string $storeHash): ?array {
        $promotion = $db->fetchOne("SELECT id FROM promotions WHERE store_hash=? AND status='active'
            AND start_date<=NOW() AND end_date>=NOW() LIMIT 1", [$storeHash]);
        if ($promotion) {
            return ['key' => 'price_target_active_promotion', 'params' => ['id' => (int)$promotion['id']]];
        }

        $owner = $db->fetchOne('SELECT id, promotion_id FROM promotion_products WHERE store_hash=? LIMIT 1', [$storeHash]);
        if ($owner) {
            return ['key' => 'price_target_ownership', 'params' => [
                'id' => (int)$owner['id'], 'promotion_id' => (int)$owner['promotion_id'],
            ]];
        }

        $job = $db->fetchOne("SELECT id, job_type, status FROM sync_jobs WHERE store_hash=?
            AND status IN ('pending','processing')
            AND job_type IN ('sync_promotion','single_sync','cleanup','cleanup_single','webhook_event',
                'resume_correction','retry_promotion_product','verify_variants','cleanup_promotion_field',
                'omnibus_sync','omnibus_sync_products') ORDER BY id LIMIT 1", [$storeHash]);
        if ($job) {
            return ['key' => 'price_target_job', 'params' => [
                'id' => (int)$job['id'], 'type' => $job['job_type'], 'status' => $job['status'],
            ]];
        }

        return null;
    }

    public function triggerOmnibusSync() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $_SESSION['flash_message'] = \trans('settings.flash.manual_sync_post_only');
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        }

        if (!Csrf::validateRequest()) {
            http_response_code(403);
            $_SESSION['flash_message'] = \trans('settings.flash.csrf_expired_omnibus');
            $_SESSION['flash_type'] = 'error';
            header('Location: index.php?route=settings');
            exit;
        }

        $db = Database::getInstance();
        $storeHash = $_SESSION['store_hash'] ?? $db->getStoreContext();
        $db->setStoreContext($storeHash);

        try {
            $store = $db->fetchOne(
                "SELECT enable_omnibus FROM bigcommerce_stores WHERE store_hash = ?",
                [$storeHash]
            );

            if (!$store || empty($store['enable_omnibus'])) {
                $_SESSION['flash_message'] = \trans('settings.flash.omnibus_not_enabled');
                $_SESSION['flash_type'] = 'error';
                header('Location: index.php?route=settings');
                exit;
            }

            $totalItems = $this->countOmnibusParentProducts($db, $storeHash);
            $queueService = new QueueService($storeHash);
            $result = $queueService->createOmnibusSyncJob($totalItems);

            if (!empty($result['created'])) {
                $_SESSION['flash_message'] = \trans('settings.flash.omnibus_scheduled', ['job_id' => (int)$result['job_id']]);
                $_SESSION['flash_type'] = 'success';
            } else {
                $_SESSION['flash_message'] = $result['message'] ?? \trans('settings.flash.omnibus_not_started');
                $_SESSION['flash_type'] = 'error';
            }
        } catch (\Throwable $e) {
            error_log("Manual omnibus sync scheduling failed: " . $e->getMessage());
            $_SESSION['flash_message'] = \trans('settings.flash.omnibus_start_failed');
            $_SESSION['flash_type'] = 'error';
        }

        header('Location: index.php?route=settings');
        exit;
    }

    private function countOmnibusParentProducts(Database $db, string $storeHash): int {
        $typeColumn = $db->fetchOne("SHOW COLUMNS FROM products_cache LIKE 'type'");
        $baseProductClause = $typeColumn ? " AND type = 'product'" : '';

        $row = $db->fetchOne(
            "SELECT COUNT(DISTINCT product_id) AS total
             FROM products_cache
             WHERE store_hash = ?" . $baseProductClause,
            [$storeHash]
        );

        return (int)($row['total'] ?? 0);
    }

    private function normalizeAllowedFilters($filters): array {
        if (!is_array($filters)) {
            $filters = explode(',', (string)$filters);
        }

        $normalizedFilters = [];

        foreach ($filters as $filterName) {
            $normalizedFilterName = $this->normalizeEscapedUnicodeString((string)$filterName);
            if ($normalizedFilterName !== '' && !in_array($normalizedFilterName, $normalizedFilters, true)) {
                $normalizedFilters[] = $normalizedFilterName;
            }
        }

        return array_values($normalizedFilters);
    }

    private function normalizeEscapedUnicodeString(string $value): string {
        return preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function($matches) {
            return json_decode('"\\u' . $matches[1] . '"');
        }, trim($value));
    }

    private function getAvailableCustomFieldFilters(array $selectedFilters, Database $db): array {
        try {
            $cacheService = new ProductCacheService($db);
            $availableFilters = $cacheService->getCustomFieldFilterNames();
        } catch (\Throwable $e) {
            error_log("Failed to load custom field filter names: " . $e->getMessage());
            $availableFilters = [];
        }

        $filtersByName = [];
        foreach ($availableFilters as $filter) {
            $name = $this->normalizeEscapedUnicodeString((string)($filter['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $filtersByName[$name] = [
                'name' => $name,
                'product_count' => (int)($filter['product_count'] ?? 0),
            ];
        }

        foreach ($selectedFilters as $filterName) {
            $name = $this->normalizeEscapedUnicodeString((string)$filterName);
            if ($name === '' || isset($filtersByName[$name])) {
                continue;
            }

            $filtersByName[$name] = [
                'name' => $name,
                'product_count' => 0,
            ];
        }

        ksort($filtersByName, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values($filtersByName);
    }
}
