function summarizeBatch(paste, result, size, done) {
    const {batch_ng: ng, batch_duplicates: duplicates} = result;
    if (!Number.isInteger(ng) || ng < 0 || !Number.isInteger(duplicates) || duplicates < 0 || ng + duplicates > size) {
        throw new Error('Hasil daftar ID belum dapat dipastikan.');
    }
    return {total: paste.total, ng: paste.ng + ng, duplicates: paste.duplicates + duplicates, done};
}

export function createOpnameQueue({send, acknowledge, state}) {
    const pending = [];
    let running = false, paused = false, error = '';
    const publish = () => state({
        pending: pending.flatMap(({payload}) => payload.scans ? payload.scans.map(scan => scan.box_number) : [payload.box_number]),
        running, paused, error,
    });
    const drain = async () => {
        if (running || paused) return;
        running = true;
        publish();
        try {
            while (pending.length && !paused) {
                const {payload, paste, lastInPaste} = pending[0];
                const result = await send(payload);
                const pasteResult = paste ? summarizeBatch(paste, result, payload.scans.length, lastInPaste) : null;
                acknowledge(result, pasteResult);
                if (paste) {
                    paste.ng = pasteResult.ng;
                    paste.duplicates = pasteResult.duplicates;
                }
                pending.shift();
                error = '';
                publish();
            }
        } catch (failure) {
            paused = true;
            error = failure.message || 'Koneksi bermasalah.';
        } finally {
            running = false;
            publish();
        }
    };
    const enqueueJobs = jobs => {
        pending.push(...jobs);
        publish();
        return drain();
    };
    return {
        enqueue(payload) { return enqueueJobs([{payload}]); },
        enqueuePaste(scans, batchSize) {
            const paste = {total: scans.length, ng: 0, duplicates: 0};
            const jobs = [];
            for (let start = 0; start < scans.length; start += batchSize) {
                jobs.push({payload: {scans: scans.slice(start, start + batchSize)}, paste, lastInPaste: start + batchSize >= scans.length});
            }
            return enqueueJobs(jobs);
        },
        retry() {
            if (!paused) return;
            paused = false;
            error = '';
            return drain();
        },
        size() { return pending.length; },
    };
}
