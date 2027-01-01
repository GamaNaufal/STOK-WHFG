const temporary = new Set([408, 500, 502, 503, 504]);

function pause(signal) {
    return new Promise((resolve, reject) => {
        const stop = () => {
            clearTimeout(timer);
            reject(signal.reason);
        };
        const timer = setTimeout(() => {
            signal?.removeEventListener('abort', stop);
            resolve();
        }, 800);
        signal?.addEventListener('abort', stop, {once: true});
    });
}

export function fetchRead(url, {signal, headers} = {}, fetcher = globalThis.fetch) {
    return retryRead(() => fetcher(url, {method: 'GET', signal, headers}), signal);
}

// Only for read-only requests, including the packing ID check that uses a POST body.
export async function retryRead(read, signal) {
    signal?.throwIfAborted();
    try {
        const response = await read();
        if (!temporary.has(response.status) || response.headers?.has('Retry-After')) return response;
    } catch (error) {
        if (error.name !== 'TypeError' && error.name !== 'TimeoutError') throw error;
    }
    signal?.throwIfAborted();
    await pause(signal);
    signal?.throwIfAborted();
    return read();
}
