/**
 * Sends a file in pieces, so the limit of the server on uploads does not
 * matter and a lost connection costs one piece. Kept apart from the page, so
 * the retries can be tested.
 */
const PAUSES = [2, 5, 10, 20];

/*
 * send gets a key, an offset and a piece and resolves to the key and the size
 * of what has arrived, onProgress gets a share from 0 to 1, wait pauses for
 * the given seconds. Resolves to the key of the file on the server.
 */
export async function upload({ file, chunk, send, onProgress, wait }) {
    let key = '';
    let size = 0;
    let failures = 0;

    do {
        try {
            const answer = await send(
                key,
                size,
                file.slice(size, size + chunk)
            );

            key = answer.key;
            size = answer.size;
            failures = 0;
        } catch (error) {
            if (!error.isOffline || failures === PAUSES.length) {
                throw error;
            }

            // The piece may have arrived: the next answer tells the real size.
            await wait(PAUSES[failures]);
            failures++;
        }

        onProgress(file.size ? size / file.size : 1);
    } while (size < file.size);

    return key;
}
