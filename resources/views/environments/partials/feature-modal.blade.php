{{--
    Generic AJAX-loaded modal shell. Any button with data-feature-modal-url="..."
    opens this modal and fetches that URL (with ?modal=1) into #feature-modal-body.
    The fetched view is expected to be the same partial the full page uses, so deep
    links still render the full page when the URL is opened directly.
--}}
<div id="feature-modal" class="hidden fixed inset-0 z-50 bg-black/60 backdrop-blur-sm" aria-hidden="true">
    <div class="absolute inset-4 md:inset-12 flex flex-col bg-white rounded-xl shadow-2xl overflow-hidden">
        <div class="flex items-center justify-between gap-4 px-5 py-3 border-b border-gray-200 bg-gray-50">
            <h2 id="feature-modal-title" class="text-base font-semibold text-gray-900">Loading…</h2>
            <button type="button" id="feature-modal-close"
                    class="text-gray-500 hover:text-gray-900 text-sm flex items-center gap-1.5">
                <iconify-icon icon="lucide:x" class="text-base"></iconify-icon>
                Close
            </button>
        </div>
        <div id="feature-modal-body" class="flex-1 overflow-y-auto px-6 py-5">
            <div class="flex items-center justify-center h-32 text-sm text-gray-400">Loading…</div>
        </div>
    </div>
</div>

<script>
(function () {
    const modal     = document.getElementById('feature-modal');
    const titleEl   = document.getElementById('feature-modal-title');
    const bodyEl    = document.getElementById('feature-modal-body');
    const closeBtn  = document.getElementById('feature-modal-close');

    async function openFeatureModal(url, title) {
        titleEl.textContent = title || 'Loading…';
        bodyEl.innerHTML = '<div class="flex items-center justify-center h-32 text-sm text-gray-400">Loading…</div>';
        modal.classList.remove('hidden');

        const sep = url.includes('?') ? '&' : '?';
        try {
            const resp = await fetch(url + sep + 'modal=1', {
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
            });
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            const html = await resp.text();
            bodyEl.innerHTML = html;

            // Scripts in fetched HTML aren't executed by innerHTML — re-attach manually.
            bodyEl.querySelectorAll('script').forEach(oldScript => {
                const s = document.createElement('script');
                if (oldScript.src) s.src = oldScript.src;
                else s.textContent = oldScript.textContent;
                oldScript.replaceWith(s);
            });
        } catch (e) {
            bodyEl.innerHTML = '<div class="p-6 text-sm text-red-700">Failed to load: ' + e.message + '</div>';
        }
    }

    document.querySelectorAll('[data-feature-modal-url]').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            openFeatureModal(btn.dataset.featureModalUrl, btn.dataset.featureModalTitle);
        });
    });

    closeBtn.addEventListener('click', () => modal.classList.add('hidden'));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.classList.contains('hidden')) {
            modal.classList.add('hidden');
        }
    });

    window.openFeatureModal = openFeatureModal;
})();
</script>
