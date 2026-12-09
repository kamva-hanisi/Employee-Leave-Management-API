import { useEffect, useState } from 'react';

const apiBase = import.meta.env.VITE_API_BASE_URL || '';

export async function request(path, { token, method = 'GET', values, signal, download } = {}) {
    const response = await fetch(apiBase + '/api' + path, {
        method,
        signal,
        headers: {
            Accept: 'application/json',
            ...(values === undefined ? {} : { 'Content-Type': 'application/json' }),
            ...(token ? { Authorization: 'Bearer ' + token } : {}),
        },
        body: values === undefined ? undefined : JSON.stringify(values),
    });
    if (download && response.ok) return response.blob();
    if (response.status === 204) return null;

    const payload = await response.json().catch(() => null);
    if (!response.ok || payload === null) {
        const message = Object.values(payload?.errors || {})[0]?.[0] || payload?.message || 'LeaveDesk could not complete the request.';
        throw Object.assign(new Error(message), { status: response.status });
    }
    return payload;
}

export function useRemote(api, path, revision) {
    const [remote, setRemote] = useState({});
    useEffect(() => {
        if (!path) return;
        const controller = new AbortController();
        api(path, { signal: controller.signal })
            .then((value) => setRemote({ path, value, revision }))
            .catch((error) => {
                if (!controller.signal.aborted) setRemote({ path, error: error.message, revision });
            });

        return () => controller.abort();
    }, [api, path, revision]);

    return {
        data: remote.path === path ? remote.value : undefined,
        error: remote.path === path && remote.revision === revision ? remote.error : undefined,
        loading: Boolean(path) && (remote.path !== path || remote.revision !== revision),
    };
}

export function withQuery(path, filters) {
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '' && value != null));
    return params.size ? path + '?' + params.toString() : path;
}

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: 'UTC' });

export function dateLabel(value) {
    return dateFormatter.format(new Date(value + 'T00:00:00Z'));
}

export function dateRange(start, end) {
    return start === end ? dateLabel(start) : dateLabel(start) + ' – ' + dateLabel(end);
}
