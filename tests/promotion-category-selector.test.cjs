const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/js/promotion-category-selector.js'), 'utf8');

function element() {
    return {
        children: [], listeners: {}, style: {}, value: '',
        addEventListener(event, listener) { this.listeners[event] = listener; },
        setAttribute() {},
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
    };
}

test('category tree selection submits the BigCommerce category_id', () => {
    const controls = Object.fromEntries([
        'promotion-category-enabled', 'promotion-category-picker', 'promotion-category-id',
        'promotion-category-search', 'promotion-category-tree', 'promotion-category-selected',
        'promotion-category-data',
    ].map(id => [id, element()]));
    controls['promotion-category-data'].textContent = JSON.stringify([
        { category_id: 55, name: 'Sale', parent_id: 0 },
    ]);
    const document = {
        getElementById(id) { return controls[id]; },
        createElement: element,
        createTextNode(text) { return text; },
        addEventListener(event, listener) { this[event] = listener; },
    };

    vm.runInNewContext(source, { document });
    document.DOMContentLoaded();
    const radio = controls['promotion-category-tree'].children[0].children[1].children[0];
    radio.listeners.change();

    assert.equal(radio.value, '55');
    assert.equal(controls['promotion-category-id'].value, '55');
    assert.equal(controls['promotion-category-selected'].textContent, 'Sale');
});
