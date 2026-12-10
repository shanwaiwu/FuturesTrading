<script setup>
import { computed } from 'vue';
import { formatDateTime, formatNumber, sessionNames } from '../terminal-format';

const props = defineProps({
    contracts: { type: Array, required: true },
    selectedContract: { type: String, required: true },
    market: { type: Object, default: null },
    session: { type: Object, default: null },
    connectionLost: Boolean,
    historicalChart: Boolean,
});
const emit = defineEmits(['select-contract']);

const marketNames = {
    live: '行情有效',
    waiting: '等待行情',
    stale: '行情已過期',
    disconnected: '行情中斷',
};

const state = computed(() => props.connectionLost ? 'disconnected' : (props.market?.status ?? 'waiting'));
const quote = computed(() => props.market?.quote);
const contract = computed(() => props.contracts.find(({ id }) => id === props.selectedContract)
    ?? props.market?.contract);
const activeSession = computed(() => props.market ? props.market.session : props.session);
const maxQuantity = computed(() => Math.max(
    1,
    ...(quote.value?.bids ?? []).map(({ quantity }) => quantity),
    ...(quote.value?.asks ?? []).map(({ quantity }) => quantity),
));
const levels = computed(() => Array.from({ length: 5 }, (_, index) => ({
    bid: quote.value?.bids[index],
    ask: quote.value?.asks[index],
})));
</script>

<template>
    <section class="terminal-panel market-panel" aria-labelledby="market-heading">
        <header class="market-header">
            <div>
                <h2 id="market-heading">{{ contract?.name ?? '臺股期貨' }} <span class="market-symbol">TX</span></h2>
                <p class="muted-text">
                    <span>{{ sessionNames[activeSession?.kind] ?? '休市' }}</span>
                    <template v-if="activeSession"> · 交易日 <time>{{ activeSession.trading_date }}</time></template>
                </p>
            </div>
            <div class="month-field">
                <label for="contract-month">契約月份</label>
                <select
                    id="contract-month"
                    :value="selectedContract"
                    @change="emit('select-contract', $event.target.value)"
                >
                    <option disabled value="">選擇月份</option>
                    <option v-if="selectedContract && !contracts.some(({ id }) => id === selectedContract)" disabled :value="selectedContract">
                        {{ contract?.expiry_month ?? selectedContract }}（已到期）
                    </option>
                    <option v-for="item in contracts" :key="item.id" :value="item.id">
                        {{ item.expiry_month }}{{ item.history_only ? '（歷史）' : '' }}
                    </option>
                </select>
            </div>
        </header>

        <div class="market-summary">
            <div>
                <p class="muted-text">{{ historicalChart ? '模擬成交價（點）' : '最近成交價（點）' }}</p>
                <p class="last-price">{{ formatNumber(quote?.last_price) }}</p>
            </div>
            <div class="market-information">
                <span class="market-state" :data-state="state" aria-live="polite">
                    {{ marketNames[state] }}
                </span>
                <p class="quote-time">
                    <span>臺灣時間</span>
                    <time :datetime="quote?.quoted_at">{{ formatDateTime(quote?.quoted_at) }}</time>
                </p>
            </div>
        </div>

        <slot />

        <div class="depth-header">
            <h3>{{ historicalChart ? '模擬五檔價量' : '五檔價量' }}</h3>
            <span class="muted-text">價格（點）／口數</span>
        </div>
        <table class="market-depth" aria-label="五檔價量">
            <thead>
                <tr>
                    <th scope="col">買價</th>
                    <th scope="col">買量</th>
                    <th scope="col">賣價</th>
                    <th scope="col">賣量</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="({ bid, ask }, index) in levels" :key="index">
                    <td class="buy-text">{{ formatNumber(bid?.price) }}</td>
                    <td>
                        <span class="depth-quantity">
                            <span v-if="bid" class="depth-bar depth-bar-buy" :style="{ '--depth': `${100 * bid.quantity / maxQuantity}%` }"></span>
                            <span>{{ formatNumber(bid?.quantity) }}</span>
                        </span>
                    </td>
                    <td class="sell-text">{{ formatNumber(ask?.price) }}</td>
                    <td>
                        <span class="depth-quantity">
                            <span v-if="ask" class="depth-bar depth-bar-sell" :style="{ '--depth': `${100 * ask.quantity / maxQuantity}%` }"></span>
                            <span>{{ formatNumber(ask?.quantity) }}</span>
                        </span>
                    </td>
                </tr>
            </tbody>
        </table>
    </section>
</template>
