<?php

use App\Services\PromotionFilters;

$filterConfigurationError = '';
try {
    $filterState = PromotionFilters::from($formFilterJson ?? '{}')->forStorage();
    if (!empty($formError) && is_string($formFilterJson)) {
        // Keep empty editor rows in a submitted draft after a validation error.
        $submittedDraft = json_decode($formFilterJson, true);
        if (isset($submittedDraft['include_groups'])) {
            $filterState['include_groups'] = $submittedDraft['include_groups'];
            $filterState['exclude'] = $submittedDraft['exclude'] ?? [];
        }
    }
} catch (\InvalidArgumentException $e) {
    $filterConfigurationError = $e->getMessage();
    $filterState = ['include_groups' => []];
}

$includeGroups = $formFilterJson === null
    ? [['operator' => 'all', 'rules' => []]]
    : $filterState['include_groups'];
$excludeFilters = [];
foreach ($filterState['exclude'] ?? [] as $type => $value) {
    $excludeFilters[] = ['type' => $type, 'value' => $value];
}
$manualUnblockedItems = $filterState[PromotionFilters::MANUAL_UNBLOCK] ?? [];
$blockBelowCostPrice = $filterState[PromotionFilters::BLOCK_BELOW_COST] ?? false;
$filterJsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;
