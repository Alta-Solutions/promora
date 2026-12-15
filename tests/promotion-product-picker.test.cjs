const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../public/js/promotion-product-picker.js'), 'utf8');
const browser = { window: {}, appT: key => key };
vm.runInNewContext(source, browser);

test('bulk SKU parsing keeps unknown and zero-prefixed values', () => {
    const skus = browser.window.parseBulkProductSkus(' 001, PARENT\n0,001\r\nUNKNOWN, ,');
    assert.deepEqual(Array.from(skus), ['001', 'PARENT', '0', 'UNKNOWN']);
});

test('saved family selections retain their mode in the editor', () => {
    const values = browser.window.normalizeProductSkuValues([
        '001', { sku: ' PARENT ', include_variants: true },
        { sku: 'PARENT', include_variants: true }, '001'
    ]);
    assert.deepEqual(JSON.parse(JSON.stringify(values)), [
        '001', { sku: 'PARENT', include_variants: true }
    ]);
    const html = browser.window.renderProductSkuPickerControl(0, 'include-0', values);
    assert.match(html, /PARENT \(product_picker\.include_variants\)/);
    assert.match(html, /removeProductSkuSelection\(0, &quot;include-0&quot;, &quot;PARENT&quot;, true\)/);
});
