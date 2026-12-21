@include('components.action-log-modal')

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const actionSlot = document.querySelector('[data-live-action-slot]');
        let releasedFromBanner = false;
        // Environments, the status badge and the URL are rendered server-side, so a page
        // opened mid-provisioning still says "No environments yet" until it reloads.
        const reloadWhenProvisioned = @json($site->status === 'provisioning');

        // The banner is stale once its deploy finishes; the progress card keeps the result visible after reload.
        document.addEventListener('lifna:action-complete', () => {
            if (releasedFromBanner || reloadWhenProvisioned) window.location.reload();
        });

        document.addEventListener('submit', async event => {
            const deployForm = event.target.closest?.('[data-deploy-form]');
            if (!deployForm || !actionSlot) return;
            event.preventDefault();

            const button = deployForm.querySelector('button[type="submit"]');
            const originalContent = button?.innerHTML;
            button?.setAttribute('disabled', 'disabled');

            try {
                const response = await fetch(deployForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                    },
                });
                const payload = await response.json();
                if (!response.ok) throw new Error(payload.message || 'Could not start the deployment.');

                releasedFromBanner = true;
                actionSlot.classList.add('mb-5');
                actionSlot.innerHTML = payload.status_html;
                document.querySelectorAll('[data-deploy-form] button[type="submit"]').forEach(other => {
                    other.setAttribute('disabled', 'disabled');
                    other.innerHTML =
                        '<iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon> Deploying…';
                });
                const panel = actionSlot.querySelector('[data-live-action]');
                panel?.scrollIntoView({
                    block: 'nearest',
                    behavior: 'smooth'
                });
                window.lifnaPollLiveAction?.(panel);
            } catch (error) {
                button?.removeAttribute('disabled');
                if (button && originalContent) button.innerHTML = originalContent;
                window.alert(error instanceof Error ? error.message : 'Could not start the deployment.');
            }
        });
    });
</script>
