export class ApiError extends Error {
    constructor(status, message) {
        super(message);
        this.status = status;
    }
}

export function createApi({ csrfToken, loginUrl }) {
    return async function request(path, body) {
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 8000);
        const headers = { Accept: 'application/json' };

        if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = csrfToken;
        }

        try {
            const response = await fetch(`/api${path}`, {
                method: body === undefined ? 'GET' : 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers,
                body: body === undefined ? undefined : JSON.stringify(body),
                signal: controller.signal,
            });
            const payload = await response.json().catch(() => null);

            if (response.status === 401 || response.status === 419) {
                window.location.assign(loginUrl);
            }
            if (!response.ok || payload === null) {
                throw new ApiError(response.status, payload?.message ?? '交易台暫時無法取得回應。');
            }

            return payload;
        } finally {
            window.clearTimeout(timeout);
        }
    };
}
