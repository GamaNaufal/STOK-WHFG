(function () {
    const script = document.currentScript;
    const urls = { success: script.dataset.ok, error: script.dataset.ng };
    if (script.dataset.duplicate) urls.duplicate = script.dataset.duplicate;
    const buffers = new Map();
    const playbackGain = 2; // Approximately +6 dB before peak compression.
    let context = null;
    let outputGain = null;
    let activeSource = null;
    let latestRequest = 0;

    function getContext() {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!context && AudioContextClass) {
            context = new AudioContextClass();
            outputGain = context.createGain();

            const compressor = context.createDynamicsCompressor();
            compressor.threshold.value = -3;
            compressor.knee.value = 0;
            compressor.ratio.value = 20;
            compressor.attack.value = 0.003;
            compressor.release.value = 0.25;

            outputGain.connect(compressor);
            compressor.connect(context.destination);
        }
        return context;
    }

    function loadSound(type) {
        if (!buffers.has(type)) {
            const pending = fetch(urls[type])
                .then((response) => {
                    if (!response.ok) throw new Error('Audio unavailable');
                    return response.arrayBuffer();
                })
                .then((bytes) => context.decodeAudioData(bytes))
                .catch(() => {
                    buffers.delete(type);
                    return null;
                });
            buffers.set(type, pending);
        }
        return buffers.get(type);
    }

    // Prepare audio only for scan controls, not navigation or status links.
    function prepare(event) {
        if (!event.target?.closest?.('#scanForm, #scanInput, #btnScan, [data-scan-feedback]')) return;
        try {
            const audioContext = getContext();
            if (!audioContext) return;
            if (audioContext.state === 'suspended') audioContext.resume().catch(() => {});
            Object.keys(urls).forEach(loadSound);
        } catch (_) {
            // Audio is optional; validation and saving must remain available.
        }
    }

    async function play(type) {
        if (!urls[type]) return;
        const request = ++latestRequest;
        try {
            if (activeSource) {
                activeSource.stop();
                activeSource = null;
            }
            const audioContext = getContext();
            if (!audioContext) return;
            await audioContext.resume();
            const buffer = await loadSound(type);
            if (!buffer || request !== latestRequest) return;

            const source = audioContext.createBufferSource();
            source.buffer = buffer;
            // Duplikat.mp3 is already mastered about 7 LU louder than OK and NG.
            outputGain.gain.value = type === 'duplicate' ? 1 : playbackGain;
            source.connect(outputGain);
            source.onended = () => {
                source.disconnect();
                if (activeSource === source) activeSource = null;
            };
            activeSource = source;
            source.start();
        } catch (_) {
            // Missing files or browser restrictions must not interrupt the scan.
        }
    }

    document.addEventListener('pointerdown', prepare, { capture: true });
    document.addEventListener('keydown', prepare, { capture: true });
    window.ScanFeedback = {
        success: () => play('success'),
        error: () => play('error'),
        duplicate: () => play('duplicate'),
    };
})();
