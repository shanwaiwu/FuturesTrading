<script setup>
import { computed, ref } from 'vue';
import {
    effectNames, formatDateTime, formatNumber, orderStatuses, sessionNames, sideNames, typeNames,
} from '../terminal-format';

const props = defineProps({
    account: { type: Object, default: null },
    error: Boolean,
    pending: Boolean,
});
const emit = defineEmits(['cancel']);
const tab = ref('orders');
const tabs = { orders: '委託', fills: '成交', positions: '持倉' };
const orders = computed(() => props.account?.orders ?? []);
const fills = computed(() => props.account?.fills ?? []);
const positions = computed(() => props.account?.positions ?? []);
</script>

<template>
    <div class="account-area">
        <nav class="account-tabs" aria-label="交易紀錄">
            <button
                v-for="(label, key) in tabs"
                :key="key"
                type="button"
                :aria-pressed="tab === key"
                :aria-controls="`panel-${key}`"
                @click="tab = key"
            >
                {{ label }}
            </button>
        </nav>
        <p v-if="error" class="account-error" role="status">交易紀錄暫時無法更新。</p>
        <div class="account-panels">
            <section id="panel-orders" class="terminal-panel account-panel orders-panel" :class="{ 'mobile-inactive': tab !== 'orders' }" aria-labelledby="orders-heading">
                <h2 id="orders-heading">委託 <span v-if="account">{{ orders.length }} 筆</span></h2>
                <p v-if="orders.length === 0" class="empty-list">{{ account ? '尚無委託' : '等待交易紀錄' }}</p>
                <ol v-else class="record-list">
                    <li v-for="order in orders" :key="order.id" :data-order-id="order.id" class="trade-record">
                        <div class="record-heading">
                            <div>
                                <strong>#{{ order.id }} · TX {{ order.expiry_month }}</strong>
                                <p class="record-meta">
                                    <span :class="`${order.side}-text`">{{ sideNames[order.side] }}</span>
                                    {{ effectNames[order.effect] }} · {{ typeNames[order.type] }}
                                    <template v-if="order.limit_price != null"> · {{ formatNumber(order.limit_price) }} 點</template>
                                </p>
                            </div>
                            <span class="order-status" :data-status="order.status">{{ orderStatuses[order.status] }}</span>
                        </div>
                        <dl class="record-quantities">
                            <div><dt>原委託</dt><dd>{{ formatNumber(order.quantity) }} 口</dd></div>
                            <div><dt>已成交</dt><dd>{{ formatNumber(order.filled_quantity) }} 口</dd></div>
                            <div><dt>未成交</dt><dd>{{ formatNumber(order.remaining_quantity) }} 口</dd></div>
                            <div v-if="order.cancelled_quantity"><dt>已撤銷</dt><dd>{{ formatNumber(order.cancelled_quantity) }} 口</dd></div>
                            <div v-if="order.expired_quantity"><dt>已失效</dt><dd>{{ formatNumber(order.expired_quantity) }} 口</dd></div>
                        </dl>
                        <p v-if="order.rejection_reason" class="record-reason">{{ order.rejection_reason }}</p>
                        <div class="record-footer">
                            <span><template v-if="order.trading_date">交易日 {{ order.trading_date }} {{ sessionNames[order.session] }} · </template><time :datetime="order.created_at">{{ formatDateTime(order.created_at) }}</time></span>
                            <button v-if="order.can_cancel" type="button" class="button button-secondary button-small" :disabled="pending" @click="emit('cancel', order)">
                                撤單
                            </button>
                        </div>
                    </li>
                </ol>
            </section>

            <section id="panel-positions" class="terminal-panel account-panel" :class="{ 'mobile-inactive': tab !== 'positions' }" aria-labelledby="positions-heading">
                <h2 id="positions-heading">持倉 <span v-if="account">{{ positions.length }} 筆</span></h2>
                <p v-if="positions.length === 0" class="empty-list">{{ account ? '尚無持倉' : '等待交易紀錄' }}</p>
                <ol v-else class="record-list">
                    <li v-for="position in positions" :key="`${position.contract_id}-${position.direction}`" class="trade-record" :data-contract-id="position.contract_id">
                        <div class="record-heading">
                            <strong>TX {{ position.expiry_month }}</strong>
                            <span :class="position.direction === 'long' ? 'buy-text' : 'sell-text'">{{ position.direction === 'long' ? '多單' : '空單' }}</span>
                        </div>
                        <dl class="record-quantities">
                            <div><dt>持有</dt><dd>{{ formatNumber(position.quantity) }} 口</dd></div>
                            <div><dt>保留平倉</dt><dd>{{ formatNumber(position.reserved_quantity) }} 口</dd></div>
                            <div><dt>可平倉</dt><dd>{{ formatNumber(position.available_quantity) }} 口</dd></div>
                        </dl>
                    </li>
                </ol>
            </section>

            <section id="panel-fills" class="terminal-panel account-panel" :class="{ 'mobile-inactive': tab !== 'fills' }" aria-labelledby="fills-heading">
                <h2 id="fills-heading">成交 <span v-if="account">{{ fills.length }} 筆</span></h2>
                <p v-if="fills.length === 0" class="empty-list">{{ account ? '尚無成交' : '等待交易紀錄' }}</p>
                <ol v-else class="record-list">
                    <li v-for="fill in fills" :key="fill.id" :data-order-id="fill.order_id" class="trade-record">
                        <div class="record-heading">
                            <strong>#{{ fill.order_id }} · TX {{ fill.expiry_month }}</strong>
                            <span :class="`${fill.side}-text`">{{ sideNames[fill.side] }}{{ effectNames[fill.effect] }}</span>
                        </div>
                        <dl class="record-quantities">
                            <div><dt>成交價</dt><dd>{{ formatNumber(fill.price) }} 點</dd></div>
                            <div><dt>成交量</dt><dd>{{ formatNumber(fill.quantity) }} 口</dd></div>
                        </dl>
                        <p class="record-footer">交易日 {{ fill.trading_date }} {{ sessionNames[fill.session] }} · <time :datetime="fill.created_at">{{ formatDateTime(fill.created_at) }}</time></p>
                    </li>
                </ol>
            </section>
        </div>
    </div>
</template>
