function createPromotionPreview({ readInputs, renderRows, count, more, error, loadError, onResult }) {
    let timer;
    let activeRequest;
    let generation = 0;
    let cursor = null;
    let products = [];
    let loadedInputs = null;

    function invalidate() {
        clearTimeout(timer);
        generation++;
        activeRequest?.abort();
        activeRequest = null;
        cursor = null;
        loadedInputs = null;
        more.hidden = true;
        more.disabled = true;
        error.hidden = true;
    }

    async function requestPage(append) {
        const inputs = readInputs();
        const signature = JSON.stringify(inputs);
        const request = new AbortController();
        const requestGeneration = generation;
        if (append && (activeRequest || !cursor || signature !== loadedInputs)) {
            return;
        }

        activeRequest = request;
        more.disabled = true;
        error.hidden = true;
        const params = new URLSearchParams(inputs);
        if (append) {
            params.set('cursor', cursor);
            params.set('include_total', '0');
        }

        const isLatest = () => generation === requestGeneration && activeRequest === request
            && signature === JSON.stringify(readInputs());
        try {
            const response = await fetch('?route=promotions&action=preview', {
                method: 'POST',
                body: params,
                signal: request.signal,
            });
            const result = await response.json();
            if (!isLatest()) {
                return;
            }
            if (!response.ok || !result.success) {
                throw new Error(result.error || loadError);
            }

            const data = result.data;
            products = append ? products.concat(data.products || []) : (data.products || []);
            cursor = data.has_more ? data.next_cursor || null : null;
            loadedInputs = signature;
            if (typeof data.total_products === 'number') {
                count.textContent = data.total_products;
            }
            more.hidden = !cursor;
            renderRows(products);
            onResult?.(data);
        } catch (failure) {
            if (isLatest()) {
                error.textContent = failure instanceof Error && failure.message && failure.name !== 'TypeError'
                    ? failure.message : loadError;
                error.hidden = false;
            }
        } finally {
            if (activeRequest === request) {
                const current = isLatest();
                activeRequest = null;
                if (current) {
                    more.disabled = !cursor;
                }
            }
        }
    }

    return {
        refresh() {
            invalidate();
            return requestPage(false);
        },
        schedule(delay) {
            invalidate();
            timer = setTimeout(() => requestPage(false), delay);
        },
        loadMore() {
            return requestPage(true);
        },
    };
}
