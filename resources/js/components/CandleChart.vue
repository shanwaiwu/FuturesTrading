<script setup>
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';
import { CandlestickSeries, ColorType, createChart, LineSeries } from 'lightweight-charts';
import { formatDateTime, formatNumber, sideNames } from '../terminal-format';

const props = defineProps({
    contract: { type: Object, default: null },
    source: { type: String, required: true },
    candles: { type: Array, required: true },
    continuous: Boolean,
    fills: { type: Array, required: true },
    orders: { type: Array, required: true },
    positions: { type: Array, required: true },
    blocked: { type: String, default: '' },
    commandPending: Boolean,
    loading: Boolean,
    loadingOlder: Boolean,
    hasOlder: Boolean,
    reachedStart: Boolean,
    error: Boolean,
    reloadRequired: Boolean,
    amendment: { type: Object, default: null },
});
const interval = defineModel('interval', { type: String, required: true });
const emit = defineEmits(['older', 'order', 'close-position', 'cancel', 'amend', 'select-source']);

const intervals = {
    '1m': '1 分', '5m': '5 分', '10m': '10 分', '30m': '30 分',
    '1h': '1 小時', '4h': '4 小時', '1d': '日線', '1w': '週線',
};
const chartSources = { taifex: '期交所歷史', replay: '模擬重播' };
const taipeiTime = new Intl.DateTimeFormat('zh-TW', {
    timeZone: 'Asia/Taipei', hourCycle: 'h23', hour: '2-digit', minute: '2-digit',
});
const taipeiDay = new Intl.DateTimeFormat('zh-TW', { timeZone: 'Asia/Taipei', month: '2-digit', day: '2-digit' });
const host = ref(null);
const inspectedTime = ref(null);
const logicalRange = shallowRef(null);
const visibleRange = shallowRef(null);
const geometry = shallowRef({ width: 0, height: 0, orders: [], fills: [], rollovers: [], preview: null });
const priceSelection = ref(null);
const touchSelection = ref(false);
const orderMenu = ref(null);
const dragOrderId = ref(null);
const inspectedFillId = ref(null);
const drag = shallowRef(null);
let suppressClickUntil = 0;
let chart;
let candleSeries;
let coordinateSeries;
let plottedTimes = [];
let geometryFrame;
let restoringRange = false;
let renderedInterval;

const isCalendar = computed(() => interval.value === '1d' || interval.value === '1w');
const replay = computed(() => props.source === 'replay');
const continuousHistory = computed(() => props.source === 'taifex' && props.continuous);
const latestCandle = computed(() => props.candles.at(-1));
const inspectedCandle = computed(() => props.candles.find(({ time }) => time === inspectedTime.value) ?? latestCandle.value);
const inspectedContracts = computed(() => inspectedCandle.value?.source_contract_ids
    ?.map((id) => id.replace('-', ' ')).join(' → '));
const rolloverTimes = computed(() => {
    if (!continuousHistory.value) return [];

    const times = [];
    let previousContract;
    for (const { time, source_contract_ids: ids = [] } of props.candles) {
        if (ids.length > 1 || (previousContract && ids[0] && previousContract !== ids[0])) times.push(time);
        previousContract = ids.at(-1);
    }
    return times;
});
const inspectedFill = computed(() => props.fills.find(({ id }) => id === inspectedFillId.value));
const preview = computed(() => drag.value?.moved ? drag.value : props.amendment);
const canPrice = computed(() => replay.value && !props.blocked && (props.candles.length > 0 || props.fills.length > 0));
const orderGroups = computed(() => {
    const byPrice = new Map();
    for (const order of props.orders) {
        const orders = byPrice.get(order.limit_price) ?? [];
        orders.push(order);
        byPrice.set(order.limit_price, orders);
    }
    return Array.from(byPrice, ([price, orders]) => ({
        price,
        orders,
        side: orders.every((order) => order.side === orders[0].side) ? orders[0].side : 'mixed',
    }));
});
const menuGroup = computed(() => orderGroups.value.find(({ price }) => price === orderMenu.value));

function axisTime(time, tickType) {
    const date = new Date(time * 1000);
    return isCalendar.value || tickType < 3 ? taipeiDay.format(date) : taipeiTime.format(date);
}

function candleTime(candle) {
    if (candle.week_start) return `${candle.week_start} 當週`;
    return candle.trading_date && isCalendar.value ? candle.trading_date : formatDateTime(candle.time * 1000);
}

function autoscale(base) {
    const original = base();
    const visible = chart.timeScale().getVisibleRange();
    const prices = props.orders.map(({ limit_price }) => limit_price);
    if (visible) {
        for (const fill of props.fills) {
            if (fill.time >= visible.from && fill.time <= visible.to) prices.push(fill.price);
        }
    }
    if (!prices.length) return original;

    const range = original?.priceRange;
    return {
        ...original,
        priceRange: {
            minValue: Math.min(range?.minValue ?? Infinity, ...prices),
            maxValue: Math.max(range?.maxValue ?? -Infinity, ...prices),
        },
    };
}

function setPlotData() {
    if (!chart) return;
    const scale = chart.timeScale();
    const prior = scale.getVisibleLogicalRange();
    const previousTimes = plottedTimes;
    const points = new Map(props.candles.map((candle) => [candle.time, candle]));
    const path = new Map();
    for (const fill of props.fills) {
        if (!points.has(fill.time)) points.set(fill.time, { time: fill.time });
        path.set(fill.time, { time: fill.time, value: fill.price });
    }
    if (latestCandle.value && !path.has(latestCandle.value.time)) {
        path.set(latestCandle.value.time, { time: latestCandle.value.time, value: latestCandle.value.close });
    }

    const data = Array.from(points.values()).sort((a, b) => a.time - b.time);
    plottedTimes = data.map(({ time }) => time);
    restoringRange = true;
    if (renderedInterval !== interval.value) {
        chart.applyOptions({ timeScale: { timeVisible: !isCalendar.value } });
        renderedInterval = interval.value;
    }
    candleSeries.setData(data);
    coordinateSeries.setData(Array.from(path.values()).sort((a, b) => a.time - b.time));

    if (data.length) {
        if (!prior || !previousTimes.length) {
            const last = data.length - 1;
            const width = Math.max(22, Math.min(64, Math.floor(scale.width() / 12)));
            scale.setVisibleLogicalRange({ from: last - width, to: last + 4 });
        } else {
            const firstVisible = Math.min(previousTimes.length - 1, Math.max(0, Math.floor(prior.from)));
            const inserted = plottedTimes.indexOf(previousTimes[firstVisible]) - firstVisible;
            const followsLatest = prior.to >= previousTimes.length - 1;
            const appended = followsLatest && plottedTimes.at(-1) > previousTimes.at(-1)
                ? plottedTimes.length - 1 - plottedTimes.indexOf(previousTimes.at(-1)) : 0;
            const delta = Math.max(0, inserted) + appended;
            scale.setVisibleLogicalRange({ from: prior.from + delta, to: prior.to + delta });
        }
    }
    restoringRange = false;
    recordRange(scale.getVisibleLogicalRange());
    scheduleGeometry();
}

function recordRange(range) {
    if (restoringRange) return;
    const previous = logicalRange.value;
    logicalRange.value = range;
    visibleRange.value = chart.timeScale().getVisibleRange();
    scheduleGeometry();
    if (range && previous && range.from < previous.from - 0.2 && range.from < 6) emit('older');
}

function scheduleGeometry() {
    if (geometryFrame == null) geometryFrame = window.requestAnimationFrame(readGeometry);
}

function readGeometry() {
    geometryFrame = null;
    if (!chart) return;
    const scale = chart.timeScale();
    const width = scale.width();
    const height = chart.panes()[0].getHeight();
    const yAt = (price) => coordinateSeries.priceToCoordinate(price);
    const orders = orderGroups.value.flatMap((group) => {
        const y = yAt(group.price);
        if (y == null || y < 0 || y > height) return [];
        const selected = group.orders.length === 1 ? group.orders[0] : group.orders.find(({ id }) => id === dragOrderId.value);
        return [{ ...group, y, selected }];
    });
    const occupied = new Map();
    const fills = props.fills.flatMap((fill) => {
        const x = scale.timeToCoordinate(fill.time);
        const y = yAt(fill.price);
        if (x == null || y == null || x < 0 || x > width || y < 0 || y > height) return [];
        const key = `${fill.time}-${fill.price}`;
        const count = occupied.get(key) ?? 0;
        occupied.set(key, count + 1);
        return [{ ...fill, x: Math.max(8, Math.min(width - 8, x + count * 19)), y }];
    });
    const rollovers = rolloverTimes.value.flatMap((time) => {
        const x = scale.timeToCoordinate(time);
        return x == null || x < 0 || x >= width ? [] : [{ time, x }];
    });
    geometry.value = { width, height, orders, fills, rollovers, preview: preview.value ? yAt(preview.value.price) : null };
}

function zoom(inward) {
    const scale = chart?.timeScale();
    const range = scale?.getVisibleLogicalRange();
    if (!range) return;
    const target = (range.to - range.from) * (inward ? 0.72 : 1.38);
    scale.setVisibleLogicalRange({ from: range.to - target, to: range.to });
}

function priceAt(y) {
    const raw = coordinateSeries.coordinateToPrice(y);
    if (raw == null) return null;
    const tick = props.contract?.tick_size ?? 1;
    const aligned = Math.round(raw / tick) * tick;
    return Number.isSafeInteger(aligned) && aligned > 0 ? aligned : null;
}

function selectPrice(x, y) {
    if (!canPrice.value) return;
    const price = priceAt(y);
    if (price == null) return;
    priceSelection.value = { price, x, y };
    touchSelection.value = false;
    orderMenu.value = null;
}

function contextPrice(event) {
    if (!replay.value) return;
    event.preventDefault();
    if (!chart || event.target.closest('.chart-overlays button, .chart-price-menu')) return;
    const bounds = host.value.getBoundingClientRect();
    const x = event.clientX - bounds.left;
    const y = event.clientY - bounds.top;
    if (x >= 0 && x < geometry.value.width && y >= 0 && y < geometry.value.height) selectPrice(x, y);
}

function startOrder(side) {
    emit('order', side, priceSelection.value.price);
    priceSelection.value = null;
}

function toggleOrderMenu(group) {
    if (performance.now() < suppressClickUntil) return;
    orderMenu.value = orderMenu.value === group.price ? null : group.price;
    priceSelection.value = null;
}

function chooseDragOrder(order) {
    dragOrderId.value = order.id;
    orderMenu.value = null;
    scheduleGeometry();
}

function startDrag(event, order) {
    if (!event.isPrimary || event.button !== 0) return;
    suppressClickUntil = 0;
    if (!order || props.blocked) return;
    const y = coordinateSeries.priceToCoordinate(order.limit_price);
    if (y == null) return;
    event.currentTarget.setPointerCapture(event.pointerId);
    drag.value = { order, pointer: event.pointerId, startY: event.clientY, y, price: order.limit_price, moved: false };
}

function moveDrag(event) {
    const current = drag.value;
    if (!current || event.pointerId !== current.pointer) return;
    const moved = current.moved || Math.abs(event.clientY - current.startY) >= 6;
    if (!moved) return;
    const y = Math.max(0, Math.min(geometry.value.height - 1, current.y + event.clientY - current.startY));
    const price = priceAt(y);
    drag.value = { ...current, moved, price: price ?? current.price };
}

function finishDrag(event) {
    const current = drag.value;
    if (!current || event.pointerId !== current.pointer) return;
    drag.value = null;
    if (!current.moved) return;
    suppressClickUntil = performance.now() + 400;
    if (current.price === current.order.limit_price) return;
    orderMenu.value = null;
    dragOrderId.value = null;
    emit('amend', current.order, current.price);
}

function cancelDrag() {
    drag.value = null;
}

watch([() => props.contract?.id, interval, () => props.source], () => {
    plottedTimes = [];
    inspectedTime.value = null;
    priceSelection.value = null;
    touchSelection.value = false;
    orderMenu.value = null;
    dragOrderId.value = null;
    inspectedFillId.value = null;
    cancelDrag();
});
watch([() => props.candles, () => props.fills, interval], setPlotData, { flush: 'post' });
watch(() => props.orders, () => {
    coordinateSeries?.applyOptions({ autoscaleInfoProvider: autoscale });
    scheduleGeometry();
});
watch(preview, scheduleGeometry);
watch(rolloverTimes, scheduleGeometry);

onMounted(() => {
    chart = createChart(host.value, {
        autoSize: true,
        layout: {
            background: { type: ColorType.Solid, color: '#141c2a' },
            textColor: '#a4b3c7',
            fontFamily: 'system-ui, sans-serif',
            fontSize: 11,
            attributionLogo: false,
        },
        localization: { locale: 'zh-TW', timeFormatter: (time) => formatDateTime(time * 1000) },
        grid: { vertLines: { color: '#202c3d' }, horzLines: { color: '#263447' } },
        rightPriceScale: { borderColor: '#344258', scaleMargins: { top: 0.12, bottom: 0.13 } },
        timeScale: { borderColor: '#344258', secondsVisible: false, tickMarkFormatter: axisTime },
        crosshair: { mode: 0, vertLine: { color: '#8190a6' }, horzLine: { color: '#8190a6' } },
    });
    const priceFormat = { type: 'price', precision: 0, minMove: 1 };
    candleSeries = chart.addSeries(CandlestickSeries, {
        upColor: '#ee898e', downColor: '#73caa8',
        wickUpColor: '#ee898e', wickDownColor: '#73caa8',
        borderVisible: false, priceLineVisible: false, lastValueVisible: false, priceFormat,
    });
    coordinateSeries = chart.addSeries(LineSeries, {
        lineVisible: false, crosshairMarkerVisible: false, lastValueVisible: false,
        priceLineVisible: false, autoscaleInfoProvider: autoscale, priceFormat,
    });
    candleSeries.attachPrimitive({ updateAllViews: scheduleGeometry });
    chart.timeScale().subscribeVisibleLogicalRangeChange(recordRange);
    chart.timeScale().subscribeSizeChange(scheduleGeometry);
    chart.subscribeCrosshairMove(({ time }) => { inspectedTime.value = time ?? null; });
    chart.subscribeClick(({ point, time }) => {
        if (continuousHistory.value) inspectedTime.value = time ?? null;
        if (touchSelection.value && point) selectPrice(point.x, point.y);
    });
    setPlotData();
});

onUnmounted(() => {
    chart?.remove();
    chart = null;
    window.cancelAnimationFrame(geometryFrame);
});
</script>

<template>
    <section class="candle-chart" aria-labelledby="candle-heading" data-testid="candle-chart">
        <div class="chart-heading">
            <h3 id="candle-heading">K 線 <span v-if="contract">{{ contract.code }} {{ contract.expiry_month }}</span></h3>
            <div class="chart-options chart-intervals" role="group" aria-label="週期">
                <button v-for="(label, value) in intervals" :key="value" type="button"
                    :aria-pressed="interval === value" @click="interval = value">{{ label }}</button>
            </div>
        </div>

        <div v-if="contract?.has_taifex_history" class="chart-source-row">
            <div class="chart-options" role="group" aria-label="K 線資料來源">
                <button v-for="(label, value) in chartSources" :key="value" type="button"
                    :aria-pressed="source === value" @click="emit('select-source', value)">{{ label }}</button>
            </div>
            <span v-if="continuousHistory" class="chart-continuous" data-testid="chart-continuous">近月連續</span>
        </div>

        <div v-if="replay" class="chart-tools" role="group" aria-label="圖上交易">
            <button class="button button-buy button-small" type="button" :disabled="Boolean(blocked)" @click="emit('order', 'buy', null)">圖上買進</button>
            <button class="button button-sell button-small" type="button" :disabled="Boolean(blocked)" @click="emit('order', 'sell', null)">圖上賣出</button>
            <button class="button button-secondary button-small" type="button" :disabled="!canPrice"
                :aria-pressed="touchSelection" @click="touchSelection = !touchSelection; priceSelection = null">觸控選價</button>
            <button v-for="position in positions" :key="position.direction" class="button button-secondary button-small"
                type="button" :disabled="Boolean(blocked) || !position.available_quantity" @click="emit('close-position', position)">
                {{ position.direction === 'long' ? '平多' : '平空' }} · {{ position.available_quantity }} 口
            </button>
        </div>
        <template v-if="replay">
            <p v-if="blocked" class="chart-hint">{{ blocked }}</p>
            <p v-else-if="touchSelection" class="chart-hint">輕觸 K 線繪圖區選擇限價。</p>
            <p v-else-if="dragOrderId" class="chart-hint">拖曳 #{{ dragOrderId }} 的掛單線調整價格。</p>
        </template>

        <div class="chart-frame">
            <dl v-if="inspectedCandle" class="chart-ohlc" data-testid="chart-ohlc" :data-time="inspectedCandle.time">
                <div class="chart-candle-time"><dt class="sr-only">臺灣時間</dt><dd>{{ candleTime(inspectedCandle) }}</dd></div>
                <div><dt>開</dt><dd>{{ formatNumber(inspectedCandle.open) }}</dd></div>
                <div><dt>高</dt><dd>{{ formatNumber(inspectedCandle.high) }}</dd></div>
                <div><dt>低</dt><dd>{{ formatNumber(inspectedCandle.low) }}</dd></div>
                <div><dt>收</dt><dd>{{ formatNumber(inspectedCandle.close) }}</dd></div>
                <div v-if="inspectedCandle.volume != null"><dt>量</dt><dd>{{ formatNumber(inspectedCandle.volume) }} 口</dd></div>
                <div v-if="continuousHistory && inspectedContracts" data-testid="chart-candle-contracts">
                    <dt>合約</dt><dd>{{ inspectedContracts }}</dd>
                </div>
            </dl>
            <div class="chart-plot" data-testid="chart-plot"
                :data-visible-from="visibleRange?.from" :data-visible-to="visibleRange?.to"
                :data-visible-bars="logicalRange ? (logicalRange.to - logicalRange.from).toFixed(2) : null"
                :data-candle-count="candles.length" :data-latest-time="latestCandle?.time"
                @contextmenu="contextPrice" @pointerleave="inspectedTime = null">
                <div ref="host" class="chart-canvas" :aria-label="replay ? '模擬市場 K 線圖' : '期交所歷史 K 線圖'" role="img"></div>
                <p v-if="!candles.length && !fills.length" class="chart-empty" role="status">
                    {{ !contract ? '請選擇契約月份。' : loading ? `載入 ${contract.code} ${contract.expiry_month} K 線…` : error ? '歷史 K 線暫時無法載入。' : '此時間範圍暫無市場成交。' }}
                </p>
                <div v-if="replay" class="chart-overlays" :style="{ width: `${geometry.width}px`, height: `${geometry.height}px` }">
                    <div v-for="group in geometry.orders" :key="group.price" class="chart-order-line" :data-side="group.side" :style="{ top: `${group.y}px` }">
                        <button type="button" :data-testid="group.selected ? `chart-order-${group.selected.id}` : `chart-orders-at-${group.price}`"
                            :class="{ 'chart-drag-handle': group.selected && !blocked }"
                            @click="toggleOrderMenu(group)" @pointerdown="startDrag($event, group.selected)"
                            @pointermove="moveDrag" @pointerup="finishDrag" @pointercancel="cancelDrag" @lostpointercapture="cancelDrag">
                            <template v-if="group.selected">#{{ group.selected.id }} {{ sideNames[group.selected.side] }} {{ formatNumber(group.price) }} · {{ group.selected.remaining_quantity }} 口</template>
                            <template v-else>{{ formatNumber(group.price) }} · {{ group.orders.length }} 筆掛單</template>
                        </button>
                    </div>
                    <button v-for="fill in geometry.fills" :key="fill.id" type="button" class="chart-fill-marker"
                        :data-testid="`chart-fill-${fill.id}`" :data-time="fill.time" :data-side="fill.side"
                        :aria-label="`成交 #${fill.id} ${sideNames[fill.side]} ${formatNumber(fill.price)} 點 ${fill.quantity} 口`"
                        :style="{ left: `${fill.x}px`, top: `${fill.y}px` }" @click="inspectedFillId = fill.id">{{ fill.side === 'buy' ? '▲' : '▼' }}</button>
                    <div v-if="preview && geometry.preview != null" class="chart-order-line chart-preview" :style="{ top: `${geometry.preview}px` }">
                        <span>暫定 {{ formatNumber(preview.price) }}</span>
                    </div>
                </div>
                <div v-else-if="continuousHistory" class="chart-overlays" :style="{ width: `${geometry.width}px`, height: `${geometry.height}px` }">
                    <div v-for="{ time, x } in geometry.rollovers" :key="time" class="chart-rollover" data-testid="chart-rollover"
                        :data-time="time" :style="{ left: `${x}px` }">
                        <span :class="{ 'chart-rollover-label-start': x < 22, 'chart-rollover-label-end': x > geometry.width - 22 }">換月</span>
                    </div>
                </div>
                <div class="chart-zoom" role="group" aria-label="圖表縮放">
                    <button type="button" aria-label="縮小圖表" :disabled="!candles.length && !fills.length" @click="zoom(false)">−</button>
                    <button type="button" aria-label="放大圖表" :disabled="!candles.length && !fills.length" @click="zoom(true)">＋</button>
                </div>
                <div v-if="replay && priceSelection" class="chart-action-panel chart-price-menu" aria-label="圖表選價"
                    :style="{ '--select-x': `${priceSelection.x + 8}px`, '--select-y': `${priceSelection.y + 8}px` }">
                    <strong>選定限價 {{ formatNumber(priceSelection.price) }} 點</strong>
                    <button class="button button-buy button-small" type="button" :disabled="Boolean(blocked)" @click="startOrder('buy')">以此價買進</button>
                    <button class="button button-sell button-small" type="button" :disabled="Boolean(blocked)" @click="startOrder('sell')">以此價賣出</button>
                    <button class="button button-secondary button-small" type="button" @click="priceSelection = null">取消選價</button>
                </div>
            </div>
        </div>

        <div v-if="menuGroup" class="chart-action-panel chart-orders-menu" aria-label="圖上掛單">
            <div v-for="order in menuGroup.orders" :key="order.id" class="chart-order-actions">
                <span><strong>#{{ order.id }}</strong> {{ sideNames[order.side] }} {{ formatNumber(order.limit_price) }} 點 · 剩餘 {{ order.remaining_quantity }} 口</span>
                <button v-if="menuGroup.orders.length > 1" class="button button-secondary button-small" type="button"
                    :data-testid="`chart-select-order-${order.id}`" :disabled="Boolean(blocked)" @click="chooseDragOrder(order)">選擇改價 #{{ order.id }}</button>
                <button class="button button-secondary button-small" type="button" :disabled="commandPending"
                    @click="emit('cancel', order); orderMenu = null">撤單 #{{ order.id }}</button>
            </div>
            <button class="button button-secondary button-small" type="button" @click="orderMenu = null">關閉掛單操作</button>
        </div>

        <div v-if="inspectedFill" class="chart-action-panel" aria-label="圖上成交明細">
            <strong>#{{ inspectedFill.order_id }} {{ sideNames[inspectedFill.side] }}成交 {{ formatNumber(inspectedFill.price) }} 點 · {{ inspectedFill.quantity }} 口</strong>
            <time :datetime="inspectedFill.filled_at">{{ formatDateTime(inspectedFill.filled_at) }}</time>
            <button class="button button-secondary button-small" type="button" @click="inspectedFillId = null">關閉成交明細</button>
        </div>

        <div class="chart-footer">
            <div class="chart-history" aria-live="polite">
                <span v-if="loadingOlder">載入較早的 K 線…</span>
                <span v-else-if="reloadRequired">歷史 K 線的串接範圍已變更，請重新載入圖表。</span>
                <span v-else-if="error && candles.length">歷史 K 線暫時無法更新。</span>
                <span v-else-if="reachedStart">已到歷史起點</span>
                <button v-if="hasOlder && !reloadRequired" class="chart-history-button" type="button" :disabled="loadingOlder" @click="emit('older')">載入較早資料</button>
            </div>
            <span class="chart-credit">TradingView Lightweight Charts™ · Copyright (с) 2025 <a href="https://www.tradingview.com/">TradingView, Inc.</a></span>
        </div>
    </section>
</template>
