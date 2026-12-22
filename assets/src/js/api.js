/**
 * Requests to the plugin. A failed one throws an Error with a text for the
 * user; isOffline is set when the site did not answer at all.
 */
const root = document.querySelector('[data-docimport-api]');

export async function request(method, path, body, query = {}) {
    const url = new URL(root.dataset.docimportApi + path);
    const isFile = body instanceof window.FormData;
    let response;

    // Without pretty permalinks the address has a query already.
    Object.entries(query).forEach(([name, value]) =>
        url.searchParams.set(name, value)
    );

    try {
        response = await window.fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                'X-WP-Nonce': root.dataset.nonce,
                ...(body && !isFile
                    ? { 'Content-Type': 'application/json' }
                    : {}),
            },
            body: body && !isFile ? JSON.stringify(body) : body,
        });
    } catch {
        throw failure(root.dataset.failed, true);
    }

    const answer = await response.json().catch(() => null);

    if (response.ok && answer) {
        return answer;
    }

    // Anything but an answer of the plugin or WordPress means a dead request.
    const isAnswer = answer?.message && !/^internal_/.test(answer.code);
    throw failure(isAnswer ? answer.message : root.dataset.failed, !isAnswer);
}

function failure(message, isOffline) {
    const error = new Error(message);
    error.isOffline = isOffline;

    return error;
}

/** The sentence for a request that died while reading a file. */
export const serverStopped = () => root.dataset.stopped;

export const wait = (seconds) =>
    new Promise((resolve) => window.setTimeout(resolve, seconds * 1000));
