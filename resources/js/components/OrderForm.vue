<script setup>
import { sideNames } from '../terminal-format';

defineProps({
    prefix: { type: String, required: true },
    tickSize: { type: Number, default: 1 },
    showSide: Boolean,
    disabled: Boolean,
    error: { type: String, default: '' },
});
const draft = defineModel({ type: Object, required: true });
const emit = defineEmits(['review']);
</script>

<template>
    <form class="order-form" novalidate @submit.prevent="emit('review')">
        <fieldset v-if="showSide" class="direction-field">
            <legend>買賣方向</legend>
            <div class="direction-options">
                <button
                    v-for="(label, value) in sideNames"
                    :key="value"
                    type="button"
                    :class="['direction-option', value]"
                    :aria-pressed="draft.side === value"
                    @click="draft.side = value"
                >
                    {{ label }}
                </button>
            </div>
        </fieldset>
        <div class="form-row">
            <div>
                <label :for="`${prefix}-effect`">倉別</label>
                <select :id="`${prefix}-effect`" v-model="draft.effect">
                    <option value="open">新倉</option>
                    <option value="close">平倉</option>
                </select>
            </div>
            <div>
                <label :for="`${prefix}-type`">委託種類</label>
                <select :id="`${prefix}-type`" v-model="draft.type">
                    <option value="limit">限價 ROD</option>
                    <option value="market">市價 IOC</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <div>
                <label :for="`${prefix}-quantity`">口數</label>
                <input :id="`${prefix}-quantity`" v-model.trim="draft.quantity" inputmode="numeric" type="text" required>
            </div>
            <div>
                <label :for="`${prefix}-price`">限價（點）</label>
                <input
                    :id="`${prefix}-price`"
                    v-model.trim="draft.price"
                    inputmode="numeric"
                    type="text"
                    :disabled="draft.type === 'market'"
                    :required="draft.type === 'limit'"
                    :placeholder="draft.type === 'market' ? '—' : `每跳 ${tickSize} 點`"
                >
            </div>
        </div>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <button class="button button-primary" type="submit" :disabled="disabled">檢查委託</button>
    </form>
</template>
