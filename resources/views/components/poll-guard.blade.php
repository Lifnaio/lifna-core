{{-- Background refreshes wait while the tab is hidden, so a forgotten tab does not keep the app and its database awake.
     On a demo install they also wait after ten idle minutes, so previews can scale to zero. They resume on the next
     interaction or when the tab is shown again. --}}
<script data-poll-guard>
    if (!window.lifnaWhenAwake) {
        (() => {
            const idleLimit = @json(\App\Services\Demo\DemoMode::enabled() ? 600000 : null);
            let lastInput = Date.now();
            const waiting = new Set();
            const awake = () => !document.hidden && (!idleLimit || Date.now() - lastInput < idleLimit);
            const flush = () => {
                if (!waiting.size || !awake()) return;
                const callbacks = [...waiting];
                waiting.clear();
                callbacks.forEach(callback => callback());
            };
            ['pointerdown', 'pointermove', 'keydown', 'scroll', 'touchstart'].forEach(name => window.addEventListener(name, () => {
                lastInput = Date.now();
                flush();
            }, {
                passive: true,
                capture: true
            }));
            document.addEventListener('visibilitychange', flush);
            window.lifnaWhenAwake = (callback, delay) => window.setTimeout(() => awake() ? callback() : waiting.add(callback), delay);
        })();
    }
</script>
