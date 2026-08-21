{{--
    Generic AJAX-loaded modal shell. Any link or button with data-feature-modal-url="..."
    opens this modal and fetches that URL (with ?modal=1) into #feature-modal-body.
    The fetched view is expected to be the same partial the full page uses, so deep
    links still render the full page when the URL is opened directly.
--}}
<div id="feature-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="feature-modal-title"
    aria-hidden="true">
    <div class="absolute inset-4 md:inset-12 flex flex-col bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div class="flex items-center justify-between gap-4 px-5 py-3 border-b border-slate-200 bg-slate-50">
            <h2 id="feature-modal-title" class="text-base font-semibold text-slate-900">Loading…</h2>
            <button type="button" id="feature-modal-close"
                class="text-slate-500 hover:text-slate-900 text-sm flex items-center gap-1.5 px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30"
                aria-label="Close dialog">
                <iconify-icon icon="lucide:x" class="text-base"></iconify-icon>
                Close
            </button>
        </div>
        <div id="feature-modal-body" class="flex-1 overflow-y-auto px-6 py-5">
            <div class="flex items-center justify-center h-32 text-sm text-slate-400">Loading…</div>
        </div>
    </div>
</div>

<script>
    (function() {
        const modal = document.getElementById('feature-modal');
        const titleEl = document.getElementById('feature-modal-title');
        const bodyEl = document.getElementById('feature-modal-body');
        const closeBtn = document.getElementById('feature-modal-close');

        async function openFeatureModal(url, title) {
            titleEl.textContent = title || 'Loading…';
            bodyEl.innerHTML = '<div class="flex items-center justify-center h-32 text-sm text-slate-400">Loading…</div>';
            modal.classList.remove('hidden');
            modal.setAttribute('aria-hidden', 'false');

            const sep = url.includes('?') ? '&' : '?';
            try {
                const resp = await fetch(url + sep + 'modal=1', {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'text/html'
                    },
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

        document.addEventListener('click', (e) => {
            const trigger = e.target.closest('[data-feature-modal-url]');
            if (!trigger) return;

            e.preventDefault();
            openFeatureModal(trigger.dataset.featureModalUrl, trigger.dataset.featureModalTitle);
        });

        function closeModal() {
            modal.classList.add('hidden');
            modal.setAttribute('aria-hidden', 'true');
        }
        closeBtn.addEventListener('click', closeModal);
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeModal();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !modal.classList.contains('hidden')) closeModal();
        });

        window.openFeatureModal = openFeatureModal;
    })();
</script>
