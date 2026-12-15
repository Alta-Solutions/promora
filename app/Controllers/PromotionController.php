<?php
namespace App\Controllers;

use App\Models\Database;
use App\Models\Promotion;
use App\Services\BigCommerceAPI;
use App\Services\PromotionService;
use App\Services\ProductCacheService;
use App\Support\Csrf;
use App\Support\StoreSettings;

class PromotionController {
    private $promotionModel;
    private $api;
    private $promotionService;
    private $cacheService;
    private const CREATE_SUBMISSION_TOKEN_SESSION_KEY = '_promotion_create_submission_tokens';
    private const PROMOTION_INDEX_PER_PAGE_OPTIONS = [10, 25, 50, 100];
    
    public function __construct() {
        // Get the shared database instance. It should be aware of the store context from the session.
        $db = Database::getInstance();

        $this->promotionModel = new Promotion();

        // Initialize the API object with credentials from the session for direct use in this controller.
        $this->api = new BigCommerceAPI($_SESSION['store_hash'] ?? null, $_SESSION['access_token'] ?? null);

        // ISPRAVKA: Prosleđujemo instancu baze podataka ($db) servisima.
        // PromotionService očekuje Database objekat, a ne BigCommerceAPI objekat.
        // Ovo osigurava da svi servisi dele istu konekciju i kontekst prodavnice.
        $this->promotionService = new PromotionService($db);
        $this->cacheService = new ProductCacheService($db);
    }
    
    public function index() {
        $search = $this->getPromotionIndexSearch();
        $statusFilter = $this->getPromotionIndexStatusFilter();
        $perPage = $this->getPromotionIndexPerPage();
        $page = max(1, (int)$this->getQueryParam('page', '1'));
        $totalPromotions = $this->promotionModel->countAll(true, $search, [
            'status_filter' => $statusFilter,
        ]);
        $totalPages = max(1, (int)ceil($totalPromotions / $perPage));

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * $perPage;
        $promotions = $this->promotionModel->findAll(true, [
            'search' => $search,
            'status_filter' => $statusFilter,
            'limit' => $perPage,
            'offset' => $offset,
        ]);
        $pagination = [
            'page' => $page,
            'per_page' => $perPage,
            'per_page_options' => self::PROMOTION_INDEX_PER_PAGE_OPTIONS,
            'total' => $totalPromotions,
            'total_pages' => $totalPages,
            'from' => $totalPromotions > 0 ? $offset + 1 : 0,
            'to' => min($offset + $perPage, $totalPromotions),
            'search' => $search,
            'status_filter' => $statusFilter,
        ];

        include __DIR__ . '/../Views/layouts/header.php';
        include __DIR__ . '/../Views/promotions/index.php';
        include __DIR__ . '/../Views/layouts/footer.php';
    }
    
    public function create() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validateRequest()) {
                http_response_code(403);
                echo \trans('common.csrf_invalid');
                return;
            }

            $data = $this->getFormData();

            if (!$this->consumeCreateSubmissionToken($_POST['_promotion_create_token'] ?? '')) {
                header('Location: ?route=promotions&success=created');
                exit;
            }

            try {
                // Umesto direktnog upisa u model, koristimo servis koji kreira i Job za sync
                $id = $this->promotionService->createPromotion($data);

                header('Location: ?route=promotions&success=created');
                exit;
            } catch (\InvalidArgumentException | \App\Services\PromotionRulesBusy $e) {
                $busy = $e instanceof \App\Services\PromotionRulesBusy;
                http_response_code($busy ? 409 : 422);
                $formError = $busy ? \trans('promotions.validation.sync_busy') : $e->getMessage();
                $formDefaults = $this->buildFormDefaultsFromData($data);
            }
        }
        
        $promotionCreateToken = $this->issueCreateSubmissionToken();
        $settings = $this->getStoreSettings();
        $allowedCustomFields = $settings['allowed_filters'] ?? [];
        // Load categories and brands from CACHE
        $categories = $this->api->getCategories();
        $promotionCategories = $this->api->getPromotionCategories();
        $brands = $this->api->getBrands();
        
        // Get cache statistics
        $cacheStats = $this->cacheService->getCacheStats();
        
        include __DIR__ . '/../Views/layouts/header.php';
        include __DIR__ . '/../Views/promotions/create.php';
        include __DIR__ . '/../Views/layouts/footer.php';
    }

    public function duplicate() {
        $id = $_GET['id'] ?? null;

        if (!$id) {
            header('Location: ?route=promotions');
            exit;
        }

        $sourcePromotion = $this->promotionModel->findById($id);

        if (!$sourcePromotion) {
            header('Location: ?route=promotions');
            exit;
        }

        $settings = $this->getStoreSettings();
        $allowedCustomFields = $settings['allowed_filters'] ?? [];
        $categories = $this->api->getCategories();
        $promotionCategories = $this->api->getPromotionCategories();
        $brands = $this->api->getBrands();
        $cacheStats = $this->cacheService->getCacheStats();
        $duplicatePromotion = $this->buildDuplicatePromotionDraft($sourcePromotion);
        $promotionCreateToken = $this->issueCreateSubmissionToken();

        include __DIR__ . '/../Views/layouts/header.php';
        include __DIR__ . '/../Views/promotions/create.php';
        include __DIR__ . '/../Views/layouts/footer.php';
    }
    
    public function edit() {
        $id = $_GET['id'] ?? null;
        
        if (!$id) {
            header('Location: ?route=promotions');
            exit;
        }
        
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::validateRequest()) {
                http_response_code(403);
                echo \trans('common.csrf_invalid');
                return;
            }

            $data = $this->getFormData();
            $updateContext = $this->getPromotionUpdateContext();
            $omnibusChangeType = $updateContext['change_type'];
            $omnibusCorrectionReason = $updateContext['correction_reason'];
            try {
                $this->promotionService->updatePromotion($id, $data, $updateContext);

                header('Location: ?route=promotions&success=updated');
                exit;
            } catch (\InvalidArgumentException | \App\Services\PromotionRulesBusy $e) {
                $busy = $e instanceof \App\Services\PromotionRulesBusy;
                http_response_code($busy ? 409 : 422);
                $formError = $busy ? \trans('promotions.validation.sync_busy') : $e->getMessage();
                $promotion = array_merge(
                    $this->promotionModel->findById($id) ?: ['id' => $id],
                    $this->buildFormDefaultsFromData($data)
                );
            }
        }

        $settings = $this->getStoreSettings();
        $allowedCustomFields = $settings['allowed_filters'] ?? [];
        
        if (!isset($promotion)) {
            $promotion = $this->promotionModel->findById($id);
        }
        $omnibusChangeType = $omnibusChangeType ?? 'standard';
        $omnibusCorrectionReason = $omnibusCorrectionReason ?? '';
        $canUseActivePromotionCorrection = $this->canUseActivePromotionCorrection();
        $categories = $this->api->getCategories();
        $promotionCategories = $this->api->getPromotionCategories();
        $brands = $this->api->getBrands();
        
        include __DIR__ . '/../Views/layouts/header.php';
        include __DIR__ . '/../Views/promotions/edit.php';
        include __DIR__ . '/../Views/layouts/footer.php';
    }
    
    public function delete() {
        $id = $_GET['id'] ?? null;
        
        try {
            if ($id) {
                $this->promotionService->deletePromotion($id);
            }
        } catch (\App\Services\PromotionRulesBusy $busy) {
            http_response_code(409);
            echo \trans_e('promotions.validation.sync_busy');
            return;
        }
        
        header('Location: ?route=promotions&success=deleted');
        exit;
    }
    
    /**
     * NOVO: Preview products before creating promotion
     */
    public function preview() {
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::validateRequest()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => \trans('common.csrf_invalid')]);
            return;
        }
        
        $filters = $this->getSubmittedFilters();
        $discountPercent = floatval($_POST['discount_percent'] ?? 0);
        
        try {
            $preview = $this->promotionService->previewPromotionProducts(
                $filters,
                $discountPercent,
                $_POST['start_date'] ?? null,
                [
                    'promotion_id' => isset($_POST['promotion_id']) ? (int)$_POST['promotion_id'] : null,
                    'filters' => $filters,
                    'discount_percent' => $discountPercent,
                    'start_date' => $_POST['start_date'] ?? null,
                    'change_type' => $this->getPreviewOmnibusChangeType(),
                    'cursor' => $_POST['cursor'] ?? null,
                    'include_total' => ($_POST['include_total'] ?? '1') !== '0',
                    'search' => $_POST['search'] ?? '',
                ]
            );
            echo json_encode(['success' => true, 'data' => $preview]);
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
    
    /**
     * NOVO: Get filter statistics in real-time
     */
    public function filterStats() {
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::validateRequest()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => \trans('common.csrf_invalid')]);
            return;
        }
        
        $filters = $this->getSubmittedFilters();
        
        try {
            $stats = $this->promotionService->getFilterStats($filters);
            echo json_encode(['success' => true, 'data' => $stats]);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function customFieldOptions() {
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::validateRequest()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => \trans('common.csrf_invalid')]);
            return;
        }

        $fieldName = $this->normalizeEscapedUnicodeString(trim((string)($_POST['field_name'] ?? '')));
        $query = $this->normalizeEscapedUnicodeString(trim((string)($_POST['q'] ?? '')));
        $limit = max(1, min(100, (int)($_POST['limit'] ?? 50)));

        $allowedCustomFields = $this->getStoreSettings()['allowed_filters'] ?? [];
        if ($fieldName === '' || !in_array($fieldName, $allowedCustomFields, true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => \trans('promotions.api.invalid_custom_field')]);
            return;
        }

        try {
            $options = $this->cacheService->getCustomFieldFilterValues($fieldName, $query, $limit);
            echo json_encode(['success' => true, 'data' => ['options' => $options]]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function productOptions() {
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::validateRequest()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => \trans('common.csrf_invalid')]);
            return;
        }

        $query = $this->normalizeEscapedUnicodeString(trim((string)($_POST['q'] ?? '')));
        $limit = max(1, min(100, (int)($_POST['limit'] ?? 50)));

        try {
            if (!empty($_POST['select_all_search'])) {
                echo json_encode(['success' => true, 'data' => $this->cacheService->getProductFilterSkusForSearch($query)]);
                return;
            }

            if (isset($_POST['page']) || isset($_POST['per_page'])) {
                $page = max(1, (int)($_POST['page'] ?? 1));
                $perPage = max(1, min(100, (int)($_POST['per_page'] ?? 50)));
                echo json_encode(['success' => true, 'data' => $this->cacheService->getProductFilterPage($query, $page, $perPage)]);
                return;
            }

            $options = $this->cacheService->getProductFilterOptions($query, $limit);
            echo json_encode(['success' => true, 'data' => ['options' => $options]]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
    
    private function getFormData() {
        return [
            'name' => $_POST['name'] ?? '',
            'custom_field_value' => $_POST['custom_field_value'] ?? ($_POST['name'] ?? ''),
            'discount_percent' => $_POST['discount_percent'] ?? 0,
            'start_date' => $_POST['start_date'] ?? date('Y-m-d H:i:s'),
            'end_date' => $_POST['end_date'] ?? date('Y-m-d H:i:s', strtotime('+7 days')),
            'priority' => $_POST['priority'] ?? 0,
            'filters' => $this->getSubmittedFilters(),
            'color' => $_POST['color'] ?? '#3b82f6',
            'description' => $_POST['description'] ?? '',
            'category_assignment_enabled' => isset($_POST['category_assignment_enabled']) ? 1 : 0,
            'promotion_category_id' => $_POST['promotion_category_id'] ?? null,
        ];
    }

    private function getPromotionUpdateContext(): array {
        return [
            'change_type' => $_POST['omnibus_change_type'] ?? 'standard',
            'correction_reason' => trim((string)($_POST['omnibus_correction_reason'] ?? '')),
            'actor_source' => $_SESSION['auth_source'] ?? (isset($_SESSION['username']) ? 'local_admin' : 'unknown'),
            'actor_user_id' => $_SESSION['user_id'] ?? null,
            'actor_email' => $_SESSION['user_email'] ?? ($_SESSION['username'] ?? null),
            'actor_is_owner' => !empty($_SESSION['is_owner']),
        ];
    }

    private function canUseActivePromotionCorrection(): bool {
        return ($_SESSION['auth_source'] ?? null) === 'bigcommerce'
            && trim((string)($_SESSION['user_id'] ?? '')) !== '';
    }

    private function getPreviewOmnibusChangeType(): string {
        $changeType = (string)($_POST['omnibus_change_type'] ?? 'standard');

        return $changeType === 'active_discount_correction' && $this->canUseActivePromotionCorrection()
            ? $changeType
            : 'standard';
    }

    private function buildDuplicatePromotionDraft(array $promotion): array {
        $duplicate = $promotion;
        $sourceName = trim((string)($promotion['name'] ?? ''));

        $duplicate['id'] = null;
        $duplicate['name'] = ($sourceName !== '' ? $sourceName : \trans('promotions.form.default_name')) . ' ' . \trans('promotions.form.duplicate_name_suffix');
        $duplicate['custom_field_value'] = $promotion['custom_field_value'] ?? $promotion['name'] ?? '';
        $duplicate['description'] = $promotion['description'] ?? '';
        $duplicate['filters'] = $promotion['filters'] ?? '{}';

        return $duplicate;
    }

    private function buildFormDefaultsFromData(array $data): array {
        $defaults = $data;
        $defaults['filters'] = json_encode($data['filters'] ?? [], JSON_UNESCAPED_UNICODE);
        return $defaults;
    }

    private function issueCreateSubmissionToken(): string {
        $this->pruneCreateSubmissionTokens();

        $storeHash = $this->getTokenStoreHash();
        $token = bin2hex(random_bytes(32));

        if (!isset($_SESSION[self::CREATE_SUBMISSION_TOKEN_SESSION_KEY][$storeHash])) {
            $_SESSION[self::CREATE_SUBMISSION_TOKEN_SESSION_KEY][$storeHash] = [];
        }

        $_SESSION[self::CREATE_SUBMISSION_TOKEN_SESSION_KEY][$storeHash][$token] = time();

        return $token;
    }

    private function consumeCreateSubmissionToken($token): bool {
        $this->pruneCreateSubmissionTokens();

        if (!is_string($token) || $token === '') {
            return false;
        }

        $storeHash = $this->getTokenStoreHash();
        if (empty($_SESSION[self::CREATE_SUBMISSION_TOKEN_SESSION_KEY][$storeHash][$token])) {
            return false;
        }

        unset($_SESSION[self::CREATE_SUBMISSION_TOKEN_SESSION_KEY][$storeHash][$token]);
        return true;
    }

    private function pruneCreateSubmissionTokens(): void {
        $sessionKey = self::CREATE_SUBMISSION_TOKEN_SESSION_KEY;
        if (empty($_SESSION[$sessionKey]) || !is_array($_SESSION[$sessionKey])) {
            $_SESSION[$sessionKey] = [];
            return;
        }

        $expiresBefore = time() - 7200;
        foreach ($_SESSION[$sessionKey] as $storeHash => $tokens) {
            if (!is_array($tokens)) {
                unset($_SESSION[$sessionKey][$storeHash]);
                continue;
            }

            foreach ($tokens as $token => $createdAt) {
                if ((int)$createdAt < $expiresBefore) {
                    unset($_SESSION[$sessionKey][$storeHash][$token]);
                }
            }

            if (count($_SESSION[$sessionKey][$storeHash]) > 20) {
                asort($_SESSION[$sessionKey][$storeHash]);
                $_SESSION[$sessionKey][$storeHash] = array_slice(
                    $_SESSION[$sessionKey][$storeHash],
                    -20,
                    null,
                    true
                );
            }
        }
    }

    private function getTokenStoreHash(): string {
        return (string)($_SESSION['store_hash'] ?? Database::getInstance()->getStoreContext() ?? 'default');
    }

    private function getPromotionIndexSearch(): string {
        $search = $this->normalizeEscapedUnicodeString(trim($this->getQueryParam('q')));

        return function_exists('mb_substr')
            ? mb_substr($search, 0, 120)
            : substr($search, 0, 120);
    }

    private function getPromotionIndexPerPage(): int {
        $perPage = (int)$this->getQueryParam('per_page', '25');

        return in_array($perPage, self::PROMOTION_INDEX_PER_PAGE_OPTIONS, true)
            ? $perPage
            : 25;
    }

    private function getPromotionIndexStatusFilter(): string {
        $statusFilter = $this->getQueryParam('status', 'current');

        return in_array($statusFilter, ['current', 'expired', 'all'], true)
            ? $statusFilter
            : 'current';
    }

    private function getQueryParam(string $key, string $default = ''): string {
        $value = $_GET[$key] ?? $default;

        return is_scalar($value) ? (string)$value : $default;
    }

    private function getSubmittedFilters() {
        $filters = json_decode($_POST['filters'] ?? '{}', true);
        return $this->normalizeFilters(is_array($filters) ? $filters : []);
    }

    private function normalizeFilters(array $filters) {
        $normalizedFilters = [];

        foreach ($filters as $key => $value) {
            if ($key === 'exclude' && is_array($value)) {
                $normalizedExcludeFilters = $this->normalizeFilters($value);
                if (!empty($normalizedExcludeFilters)) {
                    $normalizedFilters['exclude'] = $normalizedExcludeFilters;
                }
                continue;
            }

            if ($key === '_manual_unblocked_items') {
                $items = is_array($value) ? $value : [$value];
                $items = array_values(array_filter(array_map(static function ($item): string {
                    return trim((string)$item);
                }, $items), static function (string $item): bool {
                    return preg_match('/^[pv]_\d+$/', $item) === 1;
                }));

                if (!empty($items)) {
                    $normalizedFilters[$key] = array_values(array_unique($items));
                }
                continue;
            }

            if ($key === '_block_below_cost_price') {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $normalizedFilters[$key] = true;
                }
                continue;
            }

            $normalizedKey = $key;

            if (strpos($key, 'custom_field:') === 0) {
                $normalizedKey = 'custom_field:' . $this->normalizeEscapedUnicodeString(substr($key, 13));
            }

            if (
                in_array($key, ['categories:in', 'brand_id', 'sku:in'], true) ||
                (strpos($key, 'custom_field:') === 0 && is_array($value))
            ) {
                $normalizedFilters[$normalizedKey] = $this->normalizeMultiSelectFilterValues($value);
            } else {
                $normalizedFilters[$normalizedKey] = is_string($value)
                    ? $this->normalizeEscapedUnicodeString(trim($value))
                    : $value;
            }
        }

        if (empty($normalizedFilters['_block_below_cost_price'])) {
            unset($normalizedFilters['_manual_unblocked_items']);
        }

        return $normalizedFilters;
    }

    private function normalizeMultiSelectFilterValues($value) {
        if (is_array($value)) {
            return array_values(array_filter(array_map(function($item) {
                return $this->normalizeEscapedUnicodeString(trim((string)$item));
            }, $value), function($item) {
                return $item !== '';
            }));
        }

        if ($value === null || $value === '') {
            return [];
        }

        return array_values(array_filter(array_map(function($item) {
            return $this->normalizeEscapedUnicodeString(trim((string)$item));
        }, explode(',', (string)$value)), function($item) {
            return $item !== '';
        }));
    }

    private function normalizeEscapedUnicodeString(string $value): string {
        return preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function($matches) {
            return json_decode('"\\u' . $matches[1] . '"');
        }, trim($value));
    }

    private function getStoreSettings() {
        $db = \App\Models\Database::getInstance();
        $settings = StoreSettings::load($db, $db->getStoreContext());

        if (!is_array($settings)) {
            return [];
        }

        $allowedFilters = $settings['allowed_filters'] ?? [];
        $normalizedAllowedFilters = [];

        foreach ($allowedFilters as $filterName) {
            $normalizedFilterName = $this->normalizeEscapedUnicodeString((string)$filterName);
            if ($normalizedFilterName !== '' && !in_array($normalizedFilterName, $normalizedAllowedFilters, true)) {
                $normalizedAllowedFilters[] = $normalizedFilterName;
            }
        }

        $settings['allowed_filters'] = $normalizedAllowedFilters;
        return $settings;
    }
}
