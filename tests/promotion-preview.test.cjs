const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/js/promotion-preview.js'), 'utf8');

function fixture() {
    const requests = [];
    const count = { textContent: 0 };
    const more = { hidden: true };
    const error = { hidden: true };
    const inputs = { search: 'first', filters: '{}' };
    let rows;
    const timers = new Map();
    let nextTimer = 0;
    const context = vm.createContext({
        AbortController, URLSearchParams,
        setTimeout(run, delay) {
            timers.set(++nextTimer, { run, delay });
            return nextTimer;
        },
        clearTimeout(id) { timers.delete(id); },
        fetch(url, options) {
            return new Promise(resolve => {
                requests.push({
                    ...options,
                    respond(data, ok = true) {
                        resolve({ ok, json: async () => data });
                    },
                });
            });
        },
    });
    vm.runInContext(source, context);
    const preview = context.createPromotionPreview({
        readInputs: () => inputs,
        renderRows: values => { rows = Array.from(values); },
        count, more, error, loadError: 'Could not load preview',
    });
    const page = (name, total, cursor = null) => ({
        success: true,
        data: { products: [name], total_products: total, next_cursor: cursor, has_more: cursor !== null },
    });
    return { preview, requests, count, more, error, inputs, timers, page, rows: () => rows };
}

test('an older response cannot overwrite rows or a cursor for current inputs', async () => {
    const f = fixture();
    const first = f.preview.refresh();
    f.inputs.search = 'second';
    f.preview.schedule(300);
    assert.equal(f.requests[0].signal.aborted, true);
    const scheduled = [...f.timers.values()][0];
    assert.equal(scheduled.delay, 300);
    const second = scheduled.run();
    f.requests[1].respond(f.page('second', 4, 'second-cursor'));
    await second;
    f.requests[0].respond(f.page('first', 99, 'first-cursor'));
    await first;
    assert.deepEqual(f.rows(), ['second']);
    assert.equal(f.count.textContent, 4);

    const more = f.preview.loadMore();
    assert.equal(f.requests[2].body.get('cursor'), 'second-cursor');
    f.inputs.filters = '{"is_visible":true}';
    const refresh = f.preview.refresh();
    f.requests[3].respond(f.page('filtered', 1));
    await refresh;
    f.requests[2].respond({ success: false, error: 'Stale error' }, false);
    await more;
    assert.deepEqual(f.rows(), ['filtered']);
    assert.equal(f.error.hidden, true);
});

test('load more reuses the count, allows one request, and can retry a failed page', async () => {
    const f = fixture();
    const first = f.preview.refresh();
    f.requests[0].respond(f.page('first', 25, 'page-two'));
    await first;
    const more = f.preview.loadMore();
    await f.preview.loadMore();
    assert.equal(f.requests.length, 2);
    assert.equal(f.requests[1].body.get('include_total'), '0');
    f.requests[1].respond({ success: false, error: 'Please retry' }, false);
    await more;
    assert.deepEqual(f.rows(), ['first']);
    assert.equal(f.more.disabled, false);
    assert.equal(f.error.textContent, 'Please retry');
    const retry = f.preview.loadMore();
    f.requests[2].respond(f.page('second', null));
    await retry;
    assert.deepEqual(f.rows(), ['first', 'second']);
    assert.equal(f.count.textContent, 25);
    assert.equal(f.more.hidden, true);
});
