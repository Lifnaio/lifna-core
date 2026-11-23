<x-app-layout :title="$site->name . ' — Project variables'" :currentSite="$site">
    <x-page-header title="Project variables" icon="lucide:key-round" subtitle="Encrypted at rest. Inherited by every environment unless overridden."
        :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Project variables']]" />

    <div class="max-w-3xl space-y-5">
        <div class="rounded-lg bg-slate-50 border border-slate-200 px-4 py-3 text-xs text-slate-600">
            <p class="font-medium text-slate-900 mb-1">Inheritance order</p>
            <p>project (here) → parent environment chain → environment-specific value. Later layers win.</p>
        </div>

        <x-card>
            <x-slot:title>Project variables ({{ count($envVars) }})</x-slot:title>
            @if (empty($envVars))
                <x-empty-state icon="lucide:key-round" title="No project variables yet"
                    description="Add a shared value once and inherit it across all environments." />
            @else
                <ul class="-mx-6 divide-y divide-slate-100">
                    @foreach ($envVars as $key => $value)
                        <li class="flex items-center gap-3 px-6 py-2.5">
                            <code class="text-sm font-mono text-slate-900 flex-shrink-0 max-w-[220px] truncate">{{ $key }}</code>
                            <span data-envvar-value="{{ $key }}"
                                class="flex-1 text-xs text-slate-500 font-mono truncate">****{{ substr($value, -4) }}</span>
                            <x-badge tone="info">project</x-badge>

                            <button type="button" data-action="reveal" data-url="{{ route('sites.reveal-env-var', [$site->slug, $key]) }}"
                                data-key="{{ $key }}" title="Show / hide value"
                                class="text-slate-500 hover:text-slate-900 px-1.5 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                <iconify-icon icon="lucide:eye" class="text-sm"></iconify-icon><span class="sr-only">Reveal</span>
                            </button>
                            <button type="button" data-action="copy" data-url="{{ route('sites.reveal-env-var', [$site->slug, $key]) }}"
                                data-key="{{ $key }}" title="Copy to clipboard"
                                class="text-slate-500 hover:text-slate-900 px-1.5 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                <iconify-icon icon="lucide:copy" class="text-sm"></iconify-icon><span class="sr-only">Copy</span>
                            </button>
                            <a href="{{ route('sites.env-vars', ['slug' => $site->slug, 'edit' => $key]) }}" data-action="edit" data-key="{{ $key }}"
                                class="text-xs text-slate-600 hover:text-slate-900 font-medium px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">Edit</a>
                            <form method="POST" action="{{ route('sites.delete-env-var', [$site->slug, $key]) }}"
                                onsubmit="return confirm('Remove project variable {{ $key }}? Environments without their own override will lose this value on next restart.')">
                                @csrf @method('DELETE')
                                <button type="submit"
                                    class="text-xs text-red-700 hover:text-red-900 font-medium px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-red-500/30">Remove</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card id="env-var-form-card">
            <x-slot:title id="env-var-form-title">{{ $editKey ? 'Edit ' . $editKey : 'Add a project variable' }}</x-slot:title>
            <form id="env-var-form" method="POST" action="{{ route('sites.set-env-var', $site->slug) }}" class="space-y-3">
                @csrf
                <div>
                    <label for="env-var-key" class="block text-xs font-medium text-slate-700 mb-1">Name</label>
                    <input type="text" name="key" id="env-var-key" value="{{ $editKey }}" placeholder="STRIPE_SECRET_KEY" required pattern="[A-Z][A-Z0-9_]*" @readonly($editKey)
                        aria-describedby="env-var-key-hint"
                        class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                    <p id="env-var-key-hint" class="text-xs text-slate-500 mt-1 flex items-center gap-1">
                        <iconify-icon icon="lucide:info" class="text-xs"></iconify-icon>
                        UPPER_SNAKE_CASE only. Re-using an existing name overwrites it.
                    </p>
                </div>
                <div>
                    <label for="env-var-value" class="block text-xs font-medium text-slate-700 mb-1">Value</label>
                    <input type="password" name="value" id="env-var-value" placeholder="{{ $editKey ? 'New value (current is encrypted)' : 'sk_test_...' }}" required autocomplete="new-password"
                        aria-describedby="env-var-value-hint"
                        class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                    <p id="env-var-value-hint" class="text-xs text-slate-500 mt-1 flex items-center gap-1">
                        <iconify-icon icon="lucide:lock" class="text-xs"></iconify-icon>
                        Stored encrypted at rest.
                    </p>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" id="env-var-cancel"
                        class="px-4 py-2 border border-slate-300 text-slate-700 text-sm font-medium rounded-lg hover:bg-slate-50 {{ $editKey ? '' : 'hidden' }} focus:outline-none focus:ring-2 focus:ring-purple-500/30">Cancel</button>
                    <x-button variant="primary">Save</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Using these in Drupal" subtitle="Read variables in web/sites/default/settings.php">
            <x-code-log-viewer
                log="$config['stripe.settings']['secret_key'] = getenv('STRIPE_SECRET_KEY');
$databases['default']['default']['password'] = getenv('DB_PASSWORD');"
                filename="settings.php" :show-download="false" :max-height="''" />
        </x-card>

        <div id="env-var-toast" class="hidden fixed bottom-6 right-6 bg-slate-900 text-white text-sm px-4 py-2 rounded-lg shadow-lg z-50" role="status"
            aria-live="polite"></div>
    </div>

    <script>
        (function() {
            const form = document.getElementById('env-var-form');
            const title = document.getElementById('env-var-form-title');
            const keyInp = document.getElementById('env-var-key');
            const valInp = document.getElementById('env-var-value');
            const cancel = document.getElementById('env-var-cancel');
            const toast = document.getElementById('env-var-toast');

            function flash(msg) {
                toast.textContent = msg;
                toast.classList.remove('hidden');
                setTimeout(() => toast.classList.add('hidden'), 2500);
            }

            function enterEdit(key) {
                if (title) title.textContent = 'Edit ' + key;
                keyInp.value = key;
                keyInp.readOnly = true;
                valInp.value = '';
                valInp.placeholder = 'New value (current is encrypted)';
                cancel.classList.remove('hidden');
                valInp.focus();
                document.getElementById('env-var-form-card').scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
            }

            function exitEdit() {
                if (title) title.textContent = 'Add a project variable';
                keyInp.value = '';
                keyInp.readOnly = false;
                valInp.value = '';
                valInp.placeholder = 'sk_test_...';
                cancel.classList.add('hidden');
            }
            cancel.addEventListener('click', exitEdit);
            document.querySelectorAll('[data-action="edit"]').forEach(b => b.addEventListener('click', (event) => {
                event.preventDefault();
                enterEdit(b.dataset.key);
            }));
            document.querySelectorAll('[data-action="copy"]').forEach(b => b.addEventListener('click', async () => {
                try {
                    const r = await fetch(b.dataset.url, {
                        headers: {
                            'Accept': 'application/json'
                        }
                    });
                    if (!r.ok) throw new Error('reveal failed');
                    const d = await r.json();
                    await navigator.clipboard.writeText(d.value);
                    flash(b.dataset.key + ' copied to clipboard');
                } catch (e) {
                    flash('Copy failed: ' + e.message);
                }
            }));
            document.querySelectorAll('[data-action="reveal"]').forEach(btn => {
                const key = btn.dataset.key;
                const valEl = document.querySelector('[data-envvar-value="' + CSS.escape(key) + '"]');
                let revealed = false;
                let masked = valEl ? valEl.textContent : '';
                btn.addEventListener('click', async () => {
                    if (!valEl) return;
                    if (revealed) {
                        valEl.textContent = masked;
                        btn.querySelector('iconify-icon').setAttribute('icon', 'lucide:eye');
                        revealed = false;
                        return;
                    }
                    try {
                        const r = await fetch(btn.dataset.url, {
                            headers: {
                                'Accept': 'application/json'
                            }
                        });
                        if (!r.ok) throw new Error('reveal failed');
                        const d = await r.json();
                        valEl.textContent = d.value;
                        btn.querySelector('iconify-icon').setAttribute('icon', 'lucide:eye-off');
                        revealed = true;
                    } catch (e) {
                        flash('Reveal failed: ' + e.message);
                    }
                });
            });
        })();
    </script>
</x-app-layout>
