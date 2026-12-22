/**
 * Repeats a step of an import until it is finished. Kept apart from the page,
 * so the retries can be tested.
 */
const PAUSES = [2, 5, 10, 20];

/*
 * step does one step and resolves to its progress, onProgress gets every
 * progress, onWait comes before another try without connection, isStopped tells
 * that the user asked to stop, wait pauses for the given seconds. Resolves to
 * the state the import ended in, or to "stopped".
 */
export async function run({ step, onProgress, onWait, isStopped, wait }) {
    let failures = 0;

    while (!isStopped()) {
        let progress;

        try {
            progress = await step();
            failures = 0;
        } catch (error) {
            // A clear answer will not change by itself, a lost connection may.
            if (!error.isOffline || failures === PAUSES.length) {
                throw error;
            }

            onWait();
            await wait(PAUSES[failures]);
            failures++;
            continue;
        }

        onProgress(progress);

        if (!['reading', 'running', 'undoing'].includes(progress.state)) {
            return progress.state;
        }

        // Another tab or a step the browser gave up on is still working.
        if (progress.busy) {
            await wait(2);
        }
    }

    return 'stopped';
}
