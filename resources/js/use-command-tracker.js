import { computed, ref } from 'vue';

function commandId() {
    if (crypto.randomUUID) {
        return crypto.randomUUID();
    }
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

export function useCommandTracker(api, accountId, onResolve) {
    const storageKey = `paper-trading:command:${accountId}`;
    const pending = ref(null);
    const outcome = ref(null);
    const notFound = ref(false);
    const phase = ref('idle');
    const busy = computed(() => phase.value !== 'idle');

    try {
        pending.value = JSON.parse(sessionStorage.getItem(storageKey));
    } catch {
        // 部分瀏覽器不開放工作階段儲存，仍可在目前頁面查詢。
    }

    function persist(command) {
        pending.value = command;
        try {
            if (command) {
                sessionStorage.setItem(storageKey, JSON.stringify(command));
            } else {
                sessionStorage.removeItem(storageKey);
            }
        } catch {
            // 已送出的指令仍可用目前頁面保存的識別查詢。
        }
    }

    function resolve(result, command) {
        persist(null);
        notFound.value = false;
        outcome.value = result;
        onResolve(result, command);
    }

    function acceptResponse(result, command) {
        if (result.command_id === command.body.command_id && ['accepted', 'rejected'].includes(result.result)) {
            resolve(result, command);
        }
    }

    async function lookup() {
        if (!pending.value || busy.value) return;

        const command = pending.value;
        phase.value = 'looking-up';
        try {
            const result = await api(`/commands/${encodeURIComponent(command.body.command_id)}`);
            acceptResponse(result, command);
        } catch (error) {
            if (error.status === 404) {
                notFound.value = true;
            }
        } finally {
            phase.value = 'idle';
        }
    }

    async function send() {
        const command = pending.value;
        if (!command || busy.value) return;

        phase.value = 'sending';
        notFound.value = false;
        try {
            const result = await api(
                command.kind === 'submit' ? '/orders' : `/orders/${encodeURIComponent(command.orderId)}/${command.kind}`,
                command.body,
            );
            acceptResponse(result, command);
        } catch (error) {
            if ([400, 403, 404, 405, 409, 422].includes(error.status)) {
                resolve({ result: 'rejected', message: error.message, order: null }, command);
            }
        } finally {
            phase.value = 'idle';
        }

        await lookup();
    }

    function start(kind, body, orderId = null) {
        if (pending.value) return;

        outcome.value = null;
        persist({ kind, orderId, body: { ...body, command_id: commandId() } });
        void send();
    }

    function retry() {
        if (notFound.value) void send();
    }

    return { pending, outcome, phase, busy, notFound, start, retry, lookup };
}
