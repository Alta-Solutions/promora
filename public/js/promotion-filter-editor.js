function getFilterTypes() {
    const filterTypes = [
        { value: 'categories:in', label: appT('promotions.filters.categories') },
        { value: 'brand_id', label: appT('promotions.filters.brand') },
        { value: 'price:min', label: appT('promotions.filters.price_min') },
        { value: 'price:max', label: appT('promotions.filters.price_max') },
        { value: 'is_visible', label: appT('promotions.filters.visible') },
        { value: 'is_featured', label: appT('promotions.filters.featured') },
        { value: 'inventory_level:min', label: appT('promotions.filters.inventory_min') },
        { value: 'sku:in', label: appT('promotions.filters.sku') },
        { value: 'sku', label: appT('promotions.filters.exact_sku') },
        { value: 'product_id', label: appT('promotions.filters.product_id') },
        { value: 'name:like', label: appT('promotions.filters.name_contains') }
    ];

    if (allowedCustomFields.length > 0) {
        allowedCustomFields.forEach(fieldName => {
            filterTypes.push({
                value: 'custom_field:' + fieldName,
                label: appT('promotions.filters.attribute_prefix') + fieldName
            });
        });
    }

    return filterTypes;
}

function renderFilterItem(filter, index, scope) {
    const scopeAttribute = escapeHtml(scope);
    let inputHtml = '';

    if (isProductSkuFilter(filter.type)) {
        const selectedSkus = normalizeProductSkuValues(filter.value);
        inputHtml = typeof renderProductSkuPickerControl === 'function'
            ? renderProductSkuPickerControl(index, scopeAttribute, selectedSkus)
            : `<input type="text" value="${escapeHtml(selectedSkus.map(item => typeof item === 'string' ? item : item.sku).join(', '))}" onchange="updateFilterValue(${index}, this.value, '${scopeAttribute}')" class="form-input">`;
    } else if (isTomSelectFilter(filter.type)) {
        const selectedIds = new Set(normalizeTomSelectValues(filter.type, filter.value));
        const availableOptions = filter.type === 'categories:in' ? categories
            : (filter.type === 'brand_id' ? brands : []);
        const options = [...availableOptions];
        const availableIds = new Set(availableOptions.map(option => String(option.id)));
        selectedIds.forEach(id => {
            if (!availableIds.has(id)) {
                options.push({ id, name: id });
            }
        });
        const placeholder = filter.type === 'categories:in'
            ? appT('promotions.filters.categories_placeholder')
            : (filter.type === 'brand_id'
                ? appT('promotions.filters.brands_placeholder')
                : appT('promotions.filters.values_placeholder'));
        const removeTitle = filter.type === 'categories:in'
            ? appT('promotions.filters.remove_category')
            : (filter.type === 'brand_id'
                ? appT('promotions.filters.remove_brand')
                : appT('promotions.filters.remove_value'));

        inputHtml = `
            <select
                multiple
                class="js-filter-multiselect"
                data-filter-index="${index}"
                data-filter-scope="${scopeAttribute}"
                data-filter-type="${escapeHtml(filter.type)}"
                data-placeholder="${escapeHtml(placeholder)}"
                data-remove-title="${escapeHtml(removeTitle)}"
            >
                ${options.map(option => `
                    <option value="${escapeHtml(String(option.id))}" ${selectedIds.has(String(option.id)) ? 'selected' : ''}>
                        ${escapeHtml(option.name)}
                    </option>
                `).join('')}
            </select>
        `;
    } else if (filter.type === 'is_visible' || filter.type === 'is_featured') {
        inputHtml = `<select onchange="updateFilterValue(${index}, this.value === 'true', '${scopeAttribute}')" class="form-input">
            <option value="true" ${String(filter.value) === 'true' ? 'selected' : ''}>${escapeHtml(appT('common.yes'))}</option>
            <option value="false" ${String(filter.value) === 'false' ? 'selected' : ''}>${escapeHtml(appT('common.no'))}</option>
        </select>`;
    } else {
        const isText = filter.type === 'sku' || filter.type === 'name:like';
        inputHtml = `<input type="${isText ? 'text' : 'number'}" ${isText ? '' : 'step="any"'} value="${escapeHtml(filter.value ?? '')}" oninput="updateFilterValue(${index}, this.value, '${scopeAttribute}')" class="form-input">`;
    }

    const filterTypes = getFilterTypes();
    if (!filterTypes.some(option => option.value === filter.type)) {
        filterTypes.push({ value: filter.type, label: appT('promotions.filters.attribute_prefix') + getCustomFieldName(filter.type) });
    }
    const availableTypes = scope === 'exclude'
        ? filterTypes.filter(option => option.value === filter.type || !currentExcludeFilters.some(rule => rule.type === option.value))
        : filterTypes;

    return `
        <div class="filter-item promotion-filter-item">
            <div class="promotion-filter-type-field">
                <label class="promotion-filter-item-label">${escapeHtml(appT('promotions.filters.type_label'))}</label>
                <select aria-label="${escapeHtml(appT('promotions.filters.type_label'))}" onchange="updateFilterType(${index}, this.value, '${scopeAttribute}')" class="form-input">
                    ${availableTypes.map(t => `
                        <option value="${escapeHtml(t.value)}" ${filter.type === t.value ? 'selected' : ''}>
                            ${escapeHtml(t.label)}
                        </option>
                    `).join('')}
                </select>
            </div>
            <div class="promotion-filter-value-field">
                <label class="promotion-filter-item-label">${escapeHtml(appT('promotions.filters.value_label'))}</label>
                ${inputHtml}
            </div>
            <div class="promotion-filter-remove-field">
                <button type="button" onclick="removeFilter(${index}, '${scopeAttribute}')" class="promotion-filter-remove-button" title="${escapeHtml(appT('promotions.filters.remove'))}">
                    &times;
                </button>
            </div>
        </div>
    `;
}

let currentFilterGroups = [];
let currentExcludeFilters = [];
let nextFilterGroupId = 0;

function initializeFilterEditor(groups, exclusions) {
    const normalizeRule = filter => {
        const type = normalizeCustomFieldFilterType(filter.type);
        return {
            type,
            value: isProductSkuFilter(type) ? normalizeProductSkuValues(filter.value)
                : (isMultiValueFilter(type) ? normalizeTomSelectValues(type, filter.value) : filter.value)
        };
    };
    currentFilterGroups = groups.map(group => ({
        scope: 'include-' + nextFilterGroupId++,
        operator: group.operator,
        rules: group.rules.map(normalizeRule)
    }));
    currentExcludeFilters = exclusions.map(normalizeRule);
    renderFilters();
}

function getFilterCollection(scope) {
    if (scope === 'exclude') {
        return currentExcludeFilters;
    }
    return currentFilterGroups.find(group => group.scope === scope)?.rules ?? [];
}

function addFilterGroup() {
    const scope = 'include-' + nextFilterGroupId++;
    currentFilterGroups.push({ scope, operator: 'all', rules: [] });
    renderFilters();
    document.querySelector(`[data-group-scope="${scope}"] select`)?.focus();
    schedulePreviewUpdate();
}

function removeFilterGroup(scope) {
    currentFilterGroups = currentFilterGroups.filter(group => group.scope !== scope);
    renderFilters();
    document.getElementById('add-filter-group')?.focus();
    schedulePreviewUpdate();
}

function updateFilterGroupOperator(scope, operator) {
    const group = currentFilterGroups.find(group => group.scope === scope);
    if (group) {
        group.operator = operator;
        schedulePreviewUpdate();
    }
}

function updateFilterScopeWarning() {
    const hasRules = currentFilterGroups.some(group => group.rules.some(rule => {
        if (Array.isArray(rule.value)) {
            return rule.value.some(value => String(value && typeof value === 'object' ? value.sku ?? '' : value).trim() !== '');
        }
        return rule.value !== null && String(rule.value).trim() !== '';
    }));
    const hideWarning = hasFilterConfigurationError || hasRules;
    document.getElementById('promotion-filter-scope-warning').hidden = hideWarning;
    document.getElementById('promotion-preview-scope-warning').hidden = hideWarning;
}

function addFilter(scope) {
    const availableTypes = scope === 'exclude'
        ? getFilterTypes().filter(option => !currentExcludeFilters.some(rule => rule.type === option.value))
        : [{ value: 'is_visible' }];
    const type = availableTypes.find(option => option.value === 'is_visible')?.value ?? availableTypes[0]?.value;
    if (type === undefined) {
        return;
    }
    getFilterCollection(scope).push({ type, value: getDefaultFilterValue(type) });
    renderFilters();
    const group = scope === 'exclude'
        ? document.getElementById('exclude-filter-list')
        : document.querySelector(`[data-group-scope="${scope}"]`);
    group?.querySelector('.promotion-filter-item:last-of-type .promotion-filter-type-field select')?.focus();
    schedulePreviewUpdate();
}

function removeFilter(index, scope) {
    getFilterCollection(scope).splice(index, 1);
    renderFilters();
    schedulePreviewUpdate();
}

function updateFilterType(index, type, scope) {
    const filterCollection = getFilterCollection(scope);
    if (!filterCollection[index]) {
        return;
    }

    filterCollection[index].type = type;
    filterCollection[index].value = getDefaultFilterValue(type);
    renderFilters();
    schedulePreviewUpdate();
}

function updateFilterValue(index, value, scope) {
    const filterCollection = getFilterCollection(scope);
    if (!filterCollection[index]) {
        return;
    }

    filterCollection[index].value = value;
    updateFilterScopeWarning();
    schedulePreviewUpdate();
}

function renderFilters() {
    destroyTomSelectInstances();

    const andLabel = escapeHtml(appT('promotions.filters.groups_and'));
    document.getElementById('filter-list').innerHTML = currentFilterGroups.map((group, index) => {
        const scope = group.scope;
        const groupLabel = escapeHtml(appT('promotions.filters.group_label', { number: index + 1 }));
        const allLabel = escapeHtml(appT('promotions.filters.group_all'));
        const anyLabel = escapeHtml(appT('promotions.filters.group_any'));
        return `
            ${index > 0 ? `<p class="promotion-filter-group-connector">${andLabel}</p>` : ''}
            <fieldset class="promotion-filter-group" data-group-scope="${scope}">
                <legend>${groupLabel}</legend>
                <div class="promotion-filter-group-header">
                    <select class="form-input" aria-label="${escapeHtml(appT('promotions.filters.group_operator'))}"
                        onchange="updateFilterGroupOperator('${scope}', this.value)">
                        <option value="all" ${group.operator === 'all' ? 'selected' : ''}>${allLabel}</option>
                        <option value="any" ${group.operator === 'any' ? 'selected' : ''}>${anyLabel}</option>
                    </select>
                    <button type="button" class="promotion-filter-remove-button"
                        onclick="removeFilterGroup('${scope}')" aria-label="${escapeHtml(appT('promotions.filters.remove_group'))}"
                        title="${escapeHtml(appT('promotions.filters.remove_group'))}">&times;</button>
                </div>
                <div>${group.rules.map((filter, ruleIndex) => renderFilterItem(filter, ruleIndex, scope)).join('')}</div>
                <button type="button" class="promotion-add-filter-button"
                    onclick="addFilter('${scope}')">${escapeHtml(appT('promotions.filters.add_condition'))}</button>
            </fieldset>
        `;
    }).join('');
    document.getElementById('exclude-filter-list').innerHTML =
        currentExcludeFilters.map((filter, index) => renderFilterItem(filter, index, 'exclude')).join('');
    updateFilterScopeWarning();
    initializeTomSelectInstances();
}

function buildFiltersPayload() {
    const filtersObj = {
        include_groups: currentFilterGroups.map(({ operator, rules }) => ({ operator, rules }))
    };
    const costPriceBlockEnabled = document.getElementById('block-below-cost-price')?.checked === true;

    const excludeFiltersObj = {};
    currentExcludeFilters.forEach(filter => {
        excludeFiltersObj[filter.type] = filter.value;
    });

    if (Object.keys(excludeFiltersObj).length > 0) {
        filtersObj.exclude = excludeFiltersObj;
    }

    if (costPriceBlockEnabled) {
        filtersObj[BLOCK_BELOW_COST_PRICE_FILTER_KEY] = true;

        const manualUnblockedItems = Array.from(manualUnblockedItemKeys).filter(key => /^[pv]_\d+$/.test(key));
        if (manualUnblockedItems.length > 0) {
            filtersObj[MANUAL_UNBLOCK_FILTER_KEY] = manualUnblockedItems;
        }
    }

    return filtersObj;
}
