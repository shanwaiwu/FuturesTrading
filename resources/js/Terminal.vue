<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import AccountPanels from './components/AccountPanels.vue';
import CandleChart from './components/CandleChart.vue';
import MarketPanel from './components/MarketPanel.vue';
import OrderForm from './components/OrderForm.vue';
import { createApi } from './terminal-api';
import { effectNames, formatNumber, orderStatuses, sideNames, typeNames } from './terminal-format';
import { useCandleHistory } from './use-candle-history';
import { useCommandTracker } from './use-command-tracker';

const props = defineProps({
    accountId: { type: String, required: true },
    accountName: { type: String, required: true },
    csrfToken: { type: String, required: true },
    loginUrl: { type: String, required: true },
    logoutUrl: { type: String, required: true },
});

const api = createApi(props);
const contracts = ref([]);
const historicalContracts = ref([]);
const session = ref(null);
const rosterTime = ref(null);
const selectedContract = ref('');
const interval = ref('1m');
const preferredChartSource = ref('taifex');
const historicalChartSource = ref('taifex');
const market = ref(null);
const marketError = ref(false);
const account = ref(null);
const accountError = ref(false);
const needsContractSelection = ref(false);
const newDraft = () => ({ side: 'buy', effect: 'open', type: 'limit', quantity: '1', price: '' });
const draft = ref(newDraft());
const formError = ref('');
const dialog = ref(null);
const dialogHeading = ref(null);
const dialogMode = ref('');
const confirmation = ref(null);
const cancellation = ref(null);
const amendment = ref(null);
let quoteGeneration = 0;
let activeQuoteRequest = null;
let rosterUpdating = false;
let accountGeneration = 0;
let accountUpdating = false;
let accountRefreshQueued = false;
let timer;

const { pending, outcome, phase, busy, notFound, start, retry, lookup } = useCommandTracker(
    api,
    props.accountId,
    handleCommandResult,
);
const currentContract = computed(() => contracts.value.find(({ id }) => id === selectedContract.value));
const selectableContracts = computed(() => [
    ...contracts.value,
    ...historicalContracts.value
        .filter(({ id }) => !contracts.value.some((contract) => contract.id === id))
        .map((contract) => ({ ...contract, history_only: true })),
]);
const chartContract = computed(() => selectableContracts.value.find(({ id }) => id === selectedContract.value)
    ?? market.value?.contract);
const chartSource = computed(() => {
    if (!chartContract.value?.has_taifex_history) return 'replay';

    return chartContract.value.history_only ? historicalChartSource.value : preferredChartSource.value;
});
const replayChart = computed(() => chartSource.value === 'replay');
const {
    candles, fills, continuous, loading, loadingOlder, error: chartError, reloadRequired,
    nextCursor, reachedStart, refresh: refreshChart, loadOlder,
} = useCandleHistory(api, selectedContract, interval, chartSource);
const currentSession = computed(() => market.value ? market.value.session : session.value);
const chartFills = computed(() => replayChart.value ? fills.value : []);
const chartOrders = computed(() => !replayChart.value ? [] : (account.value?.orders ?? []).filter((order) =>
    order.contract_id === selectedContract.value && order.type === 'limit' && order.can_cancel));
const chartPositions = computed(() => !replayChart.value ? [] : (account.value?.positions ?? []).filter(
    (position) => position.contract_id === selectedContract.value,
));
const tradingBlocked = computed(() => {
    if (pending.value) return '請先確認上一筆指令的結果。';
    const now = Math.max(Date.parse(rosterTime.value) || 0, Date.parse(market.value?.server_time) || 0);
    if (chartContract.value && Date.parse(chartContract.value.expires_at) <= now) return '契約已到期，請選擇其他月份。';
    if (!currentContract.value) return '請選擇可交易的契約月份。';
    if (!currentSession.value) return '休市期間無法送出新單。';
    if (marketError.value || market.value?.status !== 'live') return '有效行情到達後即可下單。';
    return '';
});
const dialogTitle = computed(() => {
    if (dialogMode.value === 'cancel') return '撤銷未成交口數';
    if (dialogMode.value === 'amend') return '確認改價';
    if (dialogMode.value === 'review') return '確認委託';
    return `${sideNames[draft.value.side]}委託`;
});

async function refreshRoster() {
    if (rosterUpdating) return;
    rosterUpdating = true;
    try {
        const data = await api('/contracts');
        contracts.value = data.contracts;
        historicalContracts.value = data.historical_contracts ?? [];
        session.value = data.session;
        rosterTime.value = data.server_time;
        if (!selectedContract.value && !needsContractSelection.value && selectableContracts.value.length) {
            return selectContract(selectableContracts.value[0].id);
        }
        if (!selectedContract.value) marketError.value = false;
    } catch {
        if (!selectedContract.value) marketError.value = true;
    } finally {
        rosterUpdating = false;
    }
}

async function refreshMarket() {
    const id = selectedContract.value;
    if (!id || activeQuoteRequest === quoteGeneration) return;

    const generation = ++quoteGeneration;
    activeQuoteRequest = generation;
    try {
        const data = await api(`/market/${encodeURIComponent(id)}`);
        if (generation === quoteGeneration && data.contract.id === id) {
            market.value = data;
            marketError.value = false;
        }
    } catch {
        if (generation === quoteGeneration) marketError.value = true;
    } finally {
        if (activeQuoteRequest === generation) activeQuoteRequest = null;
    }
}

async function refreshAccount(force = false) {
    if (accountUpdating) {
        accountRefreshQueued ||= force;
        return;
    }
    accountUpdating = true;
    const generation = accountGeneration;

    try {
        const data = await api('/account');
        if (generation === accountGeneration) {
            account.value = data;
            accountError.value = false;
        }
    } catch {
        if (generation === accountGeneration) accountError.value = true;
    } finally {
        accountUpdating = false;
        if (accountRefreshQueued) {
            accountRefreshQueued = false;
            void refreshAccount();
        }
    }
}

function selectContract(id) {
    quoteGeneration++;
    historicalChartSource.value = 'taifex';
    selectedContract.value = id;
    needsContractSelection.value = !id;
    market.value = null;
    marketError.value = false;
    draft.value = newDraft();
    formError.value = '';
    return refreshMarket();
}

function selectChartSource(source) {
    if (chartContract.value?.history_only) {
        historicalChartSource.value = source;
    } else {
        preferredChartSource.value = source;
    }
}

function refresh() {
    if (document.visibilityState !== 'visible') return;
    void refreshRoster();
    void refreshMarket();
    void refreshAccount();
    void refreshChart();
    void lookup();
}

function onPageShow(event) {
    if (event.persisted) refresh();
}

onMounted(() => {
    refresh();
    timer = window.setInterval(refresh, 2500);
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('pageshow', onPageShow);
    window.addEventListener('online', refresh);
});

onUnmounted(() => {
    window.clearInterval(timer);
    document.removeEventListener('visibilitychange', refresh);
    window.removeEventListener('pageshow', onPageShow);
    window.removeEventListener('online', refresh);
});

function handleCommandResult(result, command) {
    accountGeneration++;
    if (result.result === 'rejected' && command.kind === 'submit'
        && command.body.contract_id === selectedContract.value && result.message?.includes('到期')) {
        void selectContract('');
        void refreshRoster();
    }
    if (result.order && account.value) {
        const orders = account.value.orders;
        const previous = orders.find(({ id }) => id === result.order.id);
        if (!previous || previous.version <= result.order.version) {
            account.value = {
                ...account.value,
                orders: previous
                    ? orders.map((order) => order.id === result.order.id ? result.order : order)
                    : [result.order, ...orders],
            };
        }
    }
    if (command.kind === 'amend' && result.code === 'order_changed' && result.order?.can_cancel
        && result.order.contract_id === selectedContract.value && !tradingBlocked.value) {
        reviewAmend(result.order, command.body.limit_price, result.message);
    }
    void refreshAccount(true);
    void refreshChart();
}

function positiveInteger(value) {
    return /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) && Number(value) > 0;
}

async function openDialog(mode) {
    dialogMode.value = mode;
    await nextTick();
    if (dialogMode.value !== mode) return;
    if (!dialog.value.open) dialog.value.showModal();
    dialogHeading.value.focus();
}

function startMobileOrder(side) {
    if (tradingBlocked.value) return;
    draft.value.side = side;
    formError.value = '';
    openDialog('edit');
}

function startChartOrder(side, price) {
    if (tradingBlocked.value) return;
    draft.value = { ...newDraft(), side, price: price == null ? '' : String(price) };
    formError.value = '';
    openDialog('edit');
}

function startClosePosition(position) {
    if (tradingBlocked.value || position.contract_id !== selectedContract.value || !position.available_quantity) return;
    draft.value = {
        ...newDraft(),
        effect: 'close',
        side: position.direction === 'long' ? 'sell' : 'buy',
        quantity: String(position.available_quantity),
    };
    formError.value = '';
    openDialog('edit');
}

function reviewOrder() {
    if (tradingBlocked.value) {
        formError.value = tradingBlocked.value;
        return;
    }

    const { side, effect, type, quantity, price } = draft.value;
    if (!positiveInteger(quantity)) {
        formError.value = '請輸入正整數口數。';
        return;
    }

    const tickSize = currentContract.value.tick_size;
    if (type === 'limit' && (!positiveInteger(price) || Number(price) % tickSize !== 0)) {
        formError.value = `請輸入正整數價格，每跳 ${tickSize} 點。`;
        return;
    }

    confirmation.value = {
        contract: currentContract.value,
        enteredOnMobile: dialogMode.value === 'edit',
        body: {
            contract_id: selectedContract.value,
            side,
            effect,
            type,
            quantity: Number(quantity),
            limit_price: type === 'limit' ? Number(price) : null,
        },
    };
    formError.value = '';
    openDialog('review');
}

function reviewCancel(order) {
    if (pending.value) return;
    cancellation.value = order;
    openDialog('cancel');
}

function reviewAmend(order, price, warning = '') {
    if (tradingBlocked.value || order.contract_id !== selectedContract.value || !order.can_cancel) return;
    amendment.value = { order, price, warning };
    openDialog('amend');
}

function closeDialog() {
    dialog.value.close();
}

function clearDialog() {
    if (dialog.value.open) return;
    dialogMode.value = '';
    confirmation.value = null;
    cancellation.value = null;
    amendment.value = null;
}

function confirmOrder() {
    if (!confirmation.value || pending.value) return;
    const payload = confirmation.value.body;
    closeDialog();
    start('submit', payload);
}

function confirmCancel() {
    if (!cancellation.value || pending.value) return;
    const id = cancellation.value.id;
    closeDialog();
    start('cancel', {}, id);
}

function confirmAmend() {
    if (!amendment.value || pending.value) return;
    const { order, price } = amendment.value;
    closeDialog();
    start('amend', { version: order.version, limit_price: price }, order.id);
}
</script>

<template>
    <header class="terminal-header">
        <div class="terminal-header-inner">
            <div class="terminal-brand">
                <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
                <h1>台指期貨交易台</h1>
                <span class="simulation-label">模擬交易</span>
            </div>
            <div class="terminal-user">
                <span class="account-name">{{ accountName }}</span>
                <form :action="logoutUrl" method="post">
                    <input type="hidden" name="_token" :value="csrfToken">
                    <button type="submit" class="button button-secondary button-small">登出</button>
                </form>
            </div>
        </div>
    </header>

    <main class="terminal-main">
        <div v-if="pending || outcome" class="command-banner" :data-result="pending ? 'pending' : outcome.result">
            <div aria-live="polite">
                <template v-if="pending">
                    <strong>{{ phase === 'sending' ? '處理中' : '結果待確認' }}</strong>
                    <p v-if="notFound">目前查無原指令，可使用原指令重試。</p>
                    <p v-else-if="phase !== 'sending'">系統正在查詢原指令的處理結果。</p>
                </template>
                <template v-else>
                    <strong v-if="outcome.order">委託 #{{ outcome.order.id }} · {{ orderStatuses[outcome.order.status] }}</strong>
                    <strong v-else>{{ outcome.result === 'accepted' ? '指令已受理' : '指令遭拒' }}</strong>
                    <p>{{ outcome.message }}</p>
                </template>
            </div>
            <div v-if="pending" class="command-actions">
                <button class="button button-secondary button-small" type="button" :disabled="busy" @click="lookup">查詢結果</button>
                <button v-if="notFound" class="button button-primary button-small" type="button" :disabled="busy" @click="retry">
                    使用原指令重試
                </button>
            </div>
            <button v-else class="button button-secondary button-small" type="button" aria-label="關閉處理結果" @click="outcome = null">關閉</button>
        </div>

        <div class="terminal-workspace">
            <MarketPanel
                :contracts="selectableContracts"
                :selected-contract="selectedContract"
                :market="market"
                :session="session"
                :connection-lost="marketError"
                :historical-chart="!replayChart"
                @select-contract="selectContract"
            >
                <CandleChart
                    v-model:interval="interval"
                    :contract="chartContract"
                    :source="chartSource"
                    :candles="candles"
                    :continuous="continuous"
                    :fills="chartFills"
                    :orders="chartOrders"
                    :positions="chartPositions"
                    :blocked="tradingBlocked"
                    :command-pending="Boolean(pending)"
                    :loading="loading"
                    :loading-older="loadingOlder"
                    :has-older="Boolean(nextCursor)"
                    :reached-start="reachedStart"
                    :error="chartError"
                    :reload-required="reloadRequired"
                    :amendment="replayChart ? amendment : null"
                    @select-source="selectChartSource"
                    @older="loadOlder"
                    @order="startChartOrder"
                    @close-position="startClosePosition"
                    @cancel="reviewCancel"
                    @amend="reviewAmend"
                />
            </MarketPanel>

            <section class="terminal-panel desktop-ticket" aria-labelledby="ticket-heading">
                <div class="ticket-heading">
                    <h2 id="ticket-heading">下單</h2>
                    <span v-if="currentContract" class="ticket-contract">{{ currentContract.code }} {{ currentContract.expiry_month }}</span>
                </div>
                <OrderForm
                    v-model="draft"
                    prefix="desktop-order"
                    show-side
                    :tick-size="currentContract?.tick_size"
                    :disabled="Boolean(tradingBlocked)"
                    :error="formError"
                    @review="reviewOrder"
                />
                <p v-if="tradingBlocked" class="ticket-blocked">{{ tradingBlocked }}</p>
            </section>
        </div>

        <AccountPanels :account="account" :error="accountError" :pending="Boolean(pending)" @cancel="reviewCancel" />
    </main>

    <div class="mobile-actions" aria-label="手機下單" role="group">
        <p v-if="tradingBlocked">{{ tradingBlocked }}</p>
        <button class="button button-buy" type="button" :disabled="Boolean(tradingBlocked)" @click="startMobileOrder('buy')">買進</button>
        <button class="button button-sell" type="button" :disabled="Boolean(tradingBlocked)" @click="startMobileOrder('sell')">賣出</button>
    </div>

    <dialog ref="dialog" class="trade-dialog" aria-labelledby="dialog-title" @close="clearDialog">
        <div class="dialog-header">
            <div>
                <h2 id="dialog-title" ref="dialogHeading" tabindex="-1">{{ dialogTitle }}</h2>
                <p v-if="dialogMode === 'edit' && currentContract">{{ currentContract.name }}（{{ currentContract.code }}）{{ currentContract.expiry_month }}</p>
            </div>
            <button class="button button-secondary button-small" type="button" aria-label="關閉確認視窗" @click="closeDialog">關閉</button>
        </div>
        <template v-if="dialogMode === 'edit'">
            <OrderForm
                v-model="draft"
                prefix="mobile-order"
                :tick-size="currentContract?.tick_size"
                :disabled="Boolean(tradingBlocked)"
                :error="formError || tradingBlocked"
                @review="reviewOrder"
            />
        </template>
        <template v-else-if="confirmation && dialogMode === 'review'">
            <dl class="review-details">
                <div><dt>商品</dt><dd>{{ confirmation.contract.name }}（{{ confirmation.contract.code }}）</dd></div>
                <div><dt>到期年月</dt><dd>{{ confirmation.contract.expiry_month }}</dd></div>
                <div><dt>買賣方向</dt><dd :class="`${confirmation.body.side}-text`">{{ sideNames[confirmation.body.side] }}</dd></div>
                <div><dt>倉別</dt><dd>{{ effectNames[confirmation.body.effect] }}</dd></div>
                <div><dt>委託種類</dt><dd>{{ typeNames[confirmation.body.type] }}</dd></div>
                <div><dt>口數</dt><dd>{{ formatNumber(confirmation.body.quantity) }} 口</dd></div>
                <div v-if="confirmation.body.limit_price !== null"><dt>限價</dt><dd>{{ formatNumber(confirmation.body.limit_price) }} 點</dd></div>
            </dl>
            <div class="dialog-actions">
                <button class="button button-secondary" type="button" @click="confirmation.enteredOnMobile ? openDialog('edit') : closeDialog()">返回修改</button>
                <button :class="['button', `button-${confirmation.body.side}`]" type="button" @click="confirmOrder">確認送出</button>
            </div>
        </template>
        <template v-else-if="cancellation && dialogMode === 'cancel'">
            <dl class="review-details">
                <div><dt>委託</dt><dd>#{{ cancellation.id }}</dd></div>
                <div><dt>契約月份</dt><dd>TX {{ cancellation.expiry_month }}</dd></div>
                <div><dt>已成交</dt><dd>{{ formatNumber(cancellation.filled_quantity) }} 口</dd></div>
                <div><dt>待撤銷</dt><dd>{{ formatNumber(cancellation.remaining_quantity) }} 口</dd></div>
            </dl>
            <button class="button button-primary dialog-submit" type="button" @click="confirmCancel">確認撤單</button>
        </template>
        <template v-else-if="amendment && dialogMode === 'amend'">
            <p v-if="amendment.warning" class="amend-warning" role="alert">{{ amendment.warning }}</p>
            <dl class="review-details">
                <div><dt>委託</dt><dd>#{{ amendment.order.id }}</dd></div>
                <div><dt>契約月份</dt><dd>TX {{ amendment.order.expiry_month }}</dd></div>
                <div><dt>買賣方向</dt><dd :class="`${amendment.order.side}-text`">{{ sideNames[amendment.order.side] }}</dd></div>
                <div><dt>原價</dt><dd>{{ formatNumber(amendment.order.limit_price) }} 點</dd></div>
                <div><dt>新價</dt><dd data-testid="amend-price">{{ formatNumber(amendment.price) }} 點</dd></div>
                <div><dt>剩餘口數</dt><dd data-testid="amend-remaining">{{ formatNumber(amendment.order.remaining_quantity) }} 口</dd></div>
            </dl>
            <div class="dialog-actions">
                <button class="button button-secondary" type="button" @click="closeDialog">取消改價</button>
                <button class="button button-primary" type="button" @click="confirmAmend">確認改價</button>
            </div>
        </template>
    </dialog>
</template>
