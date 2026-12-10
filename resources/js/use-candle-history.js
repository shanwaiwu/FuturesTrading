import { ref, shallowRef, watch } from 'vue';

function sameContractIds(left = [], right = []) {
    return left.length === right.length && left.every((id, index) => id === right[index]);
}

export function useCandleHistory(api, contract, interval, source) {
    const candles = shallowRef([]);
    const fills = shallowRef([]);
    const continuous = ref(false);
    const loading = ref(false);
    const loadingOlder = ref(false);
    const error = ref(false);
    const reloadRequired = ref(false);
    const nextCursor = ref(null);
    const reachedStart = ref(false);
    let active;

    function page(state, cursor = null) {
        const query = new URLSearchParams({ interval: state.interval });
        if (state.source === 'taifex') query.set('source', state.source);
        if (cursor) query.set('cursor', cursor);
        return api(`/market/${encodeURIComponent(state.contract)}/candles?${query}`);
    }

    function merge(state, pages) {
        let candlesChanged = false;
        let fillsChanged = false;

        for (const result of pages) {
            const asOf = Date.parse(result.server_time);
            for (const candle of result.candles) {
                const previous = state.candles.get(candle.time);
                if (previous && previous.asOf > asOf) continue;
                const changed = !previous || ['open', 'high', 'low', 'close', 'volume'].some(
                    (field) => previous.candle[field] !== candle[field],
                ) || !sameContractIds(previous.candle.source_contract_ids, candle.source_contract_ids);
                state.candles.set(candle.time, { asOf, candle: changed ? candle : previous.candle });
                candlesChanged ||= changed;
            }
            for (const fill of result.fills) {
                if (state.fills.has(fill.id)) continue;
                state.fills.set(fill.id, fill);
                fillsChanged = true;
            }
        }

        if (candlesChanged) {
            candles.value = Array.from(state.candles.values(), ({ candle }) => candle).sort((a, b) => a.time - b.time);
        }
        if (fillsChanged) {
            fills.value = Array.from(state.fills.values()).sort((a, b) => a.time - b.time || a.id - b.id);
        }
    }

    function valid(state, result) {
        return state === active && result.contract_id === state.contract && result.interval === state.interval
            && (result.source ?? 'replay') === state.source;
    }

    function setOlderCursor(cursor) {
        nextCursor.value = cursor;
        reachedStart.value = !cursor;
    }

    function reportError(state, failure) {
        if (active !== state) return;
        error.value = true;
        if (state.source === 'taifex' && failure?.status === 422) reloadRequired.value = true;
    }

    async function refresh() {
        const state = active;
        if (!state.contract || state.refreshing || reloadRequired.value) return;
        state.refreshing = true;
        loading.value = !state.initialized;

        try {
            const head = await page(state);
            if (!valid(state, head) || reloadRequired.value) return;

            if (state.candles.size && !sameContractIds(state.contractIds, head.continuous_contract_ids)) {
                reloadRequired.value = true;
                return;
            }

            let tail = head;
            const pages = [head];
            // 將跳過的時間窗補齊後再一起更新，讓平移時不會遇到短暫缺口。
            while (tail.next_cursor && (
                state.recentStart != null && (tail.range_start == null || tail.range_start > state.recentStart)
                || !state.initialized && pages.every((item) => !item.candles.length && !item.fills.length)
            )) {
                tail = await page(state, tail.next_cursor);
                if (!valid(state, tail) || reloadRequired.value) return;
                pages.push(tail);
            }

            merge(state, pages);
            if (!state.initialized || state.recentStart == null) setOlderCursor(tail.next_cursor);
            state.initialized = true;
            state.recentStart = head.range_start;
            state.contractIds = head.continuous_contract_ids;
            continuous.value = head.continuous === true;
            error.value = false;
        } catch (failure) {
            reportError(state, failure);
        } finally {
            state.refreshing = false;
            if (active === state) loading.value = false;
        }
    }

    async function loadOlder() {
        const state = active;
        let cursor = nextCursor.value;
        if (!cursor || loadingOlder.value || reloadRequired.value) return;
        loadingOlder.value = true;

        try {
            let result;
            do {
                result = await page(state, cursor);
                if (!valid(state, result) || reloadRequired.value) return;
                merge(state, [result]);
                cursor = result.next_cursor;
                setOlderCursor(cursor);
            } while (cursor && !result.candles.length && !result.fills.length);
            error.value = false;
        } catch (failure) {
            reportError(state, failure);
        } finally {
            if (active === state) loadingOlder.value = false;
        }
    }

    watch([contract, interval, source], ([contractId, period, channel]) => {
        active = { contract: contractId, interval: period, source: channel, candles: new Map(), fills: new Map() };
        candles.value = [];
        fills.value = [];
        continuous.value = false;
        nextCursor.value = null;
        reachedStart.value = false;
        loadingOlder.value = false;
        loading.value = false;
        error.value = false;
        reloadRequired.value = false;
        void refresh();
    }, { immediate: true });

    return { candles, fills, continuous, loading, loadingOlder, error, reloadRequired, nextCursor, reachedStart, refresh, loadOlder };
}
