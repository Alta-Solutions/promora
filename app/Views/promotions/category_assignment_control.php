<?php
$categoryDraft = $promotionDefaults ?? $promotion ?? [];
$categoryEnabled = !empty($categoryDraft['category_assignment_enabled']);
$categoryId = (int)($categoryDraft['promotion_category_id'] ?? 0);
?>
<div class="form-group promotion-field promotion-full-field promotion-category-setting">
    <label class="promotion-checkbox-row">
        <input type="checkbox" name="category_assignment_enabled" value="1" id="promotion-category-enabled" <?= $categoryEnabled ? 'checked' : '' ?>>
        <span><?= trans_e('promotions.form.category_assignment_enabled') ?></span>
    </label>
    <small class="promotion-field-help"><?= trans_e('promotions.form.category_assignment_help') ?></small>
    <div id="promotion-category-picker" <?= $categoryEnabled ? '' : 'hidden' ?>>
        <input type="hidden" id="promotion-category-id" name="promotion_category_id" value="<?= $categoryId ?: '' ?>" <?= $categoryEnabled ? '' : 'disabled' ?>>
        <label class="form-label" for="promotion-category-search"><?= trans_e('promotions.form.promotion_category') ?></label>
        <input type="search" class="form-input" id="promotion-category-search" placeholder="<?= trans_e('promotions.form.category_search') ?>">
        <p id="promotion-category-selected" class="promotion-category-selected" aria-live="polite"></p>
        <div id="promotion-category-tree" class="promotion-category-tree" role="radiogroup" aria-label="<?= trans_e('promotions.form.promotion_category') ?>"></div>
    </div>
    <script type="application/json" id="promotion-category-data"><?= json_encode($promotionCategories ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
</div>
