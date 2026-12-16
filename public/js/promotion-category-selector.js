document.addEventListener('DOMContentLoaded', () => {
    const enabled = document.getElementById('promotion-category-enabled');
    const picker = document.getElementById('promotion-category-picker');
    const selected = document.getElementById('promotion-category-id');
    const search = document.getElementById('promotion-category-search');
    const tree = document.getElementById('promotion-category-tree');
    const selectedLabel = document.getElementById('promotion-category-selected');
    const data = document.getElementById('promotion-category-data');
    if (!enabled || !picker || !selected || !search || !tree || !data) return;

    let categories = [];
    try { categories = JSON.parse(data.textContent) || []; } catch (_) { categories = []; }
    categories = categories.filter(category => Number.isSafeInteger(Number(category.category_id))
        && Number(category.category_id) > 0);
    const byId = new Map(categories.map(category => [Number(category.category_id), category]));
    const children = new Map();
    const roots = [];
    for (const category of categories) {
        const parent = Number(category.parent_id || 0);
        const id = Number(category.category_id);
        if (parent && parent !== id && byId.has(parent)) {
            if (!children.has(parent)) children.set(parent, []);
            children.get(parent).push(category);
        } else {
            roots.push(category);
        }
    }
    const sort = (items) => items.sort((a, b) =>
        Number(a.sort_order || 0) - Number(b.sort_order || 0)
        || String(a.name).localeCompare(String(b.name)));
    sort(roots);
    for (const items of children.values()) sort(items);
    const expanded = new Set();
    let current = byId.get(Number(selected.value));
    const seenAncestors = new Set();
    while (current && !seenAncestors.has(Number(current.category_id))) {
        seenAncestors.add(Number(current.category_id));
        const parent = byId.get(Number(current.parent_id));
        if (parent) expanded.add(Number(parent.category_id));
        current = parent;
    }

    function pathFor(category) {
        const names = [];
        const seen = new Set();
        while (category && !seen.has(Number(category.category_id))) {
            seen.add(Number(category.category_id));
            names.unshift(String(category.name || category.category_id));
            category = byId.get(Number(category.parent_id));
        }
        return names.join(' / ');
    }

    function updateSelectedLabel() {
        const category = byId.get(Number(selected.value));
        selectedLabel.textContent = category ? pathFor(category)
            : (selected.value ? `#${selected.value}` : '');
    }

    function render() {
        const query = search.value.trim().toLocaleLowerCase();
        const matching = new Set();
        if (query) {
            for (const category of categories) {
                if (pathFor(category).toLocaleLowerCase().includes(query)) {
                    let item = category;
                    const seen = new Set();
                    while (item && !seen.has(Number(item.category_id))) {
                        matching.add(Number(item.category_id));
                        seen.add(Number(item.category_id));
                        item = byId.get(Number(item.parent_id));
                    }
                }
            }
        }
        tree.replaceChildren();
        const append = (category, depth, visited) => {
            const id = Number(category.category_id);
            if (visited.has(id) || (query && !matching.has(id))) return;
            const nextVisited = new Set(visited);
            nextVisited.add(id);
            const row = document.createElement('div');
            row.className = 'promotion-category-row';
            row.style.paddingInlineStart = `${8 + depth * 20}px`;
            const descendants = children.get(id) || [];
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'promotion-category-toggle';
            toggle.textContent = descendants.length ? (expanded.has(id) || query ? '▾' : '▸') : '';
            toggle.disabled = descendants.length === 0;
            toggle.setAttribute('aria-expanded', String(expanded.has(id) || Boolean(query)));
            toggle.setAttribute('aria-label', `${category.name}: ${expanded.has(id) ? 'collapse' : 'expand'}`);
            toggle.addEventListener('click', () => {
                if (expanded.has(id)) expanded.delete(id); else expanded.add(id);
                render();
            });
            const label = document.createElement('label');
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'promotion_category_choice';
            radio.value = String(id);
            radio.checked = Number(selected.value) === id;
            radio.addEventListener('change', () => {
                selected.value = radio.value;
                updateSelectedLabel();
            });
            label.append(radio, document.createTextNode(String(category.name || id)));
            row.append(toggle, label);
            tree.append(row);
            if (expanded.has(id) || query) {
                for (const child of descendants) append(child, depth + 1, nextVisited);
            }
        };
        for (const root of roots) append(root, 0, new Set());
    }

    enabled.addEventListener('change', () => {
        picker.hidden = !enabled.checked;
        selected.disabled = !enabled.checked;
    });
    search.addEventListener('input', render);
    updateSelectedLabel();
    render();
});
