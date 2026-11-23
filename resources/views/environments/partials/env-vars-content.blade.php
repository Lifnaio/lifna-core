{{-- Inner content shared by /env-vars page (full) and the env-show modal. --}}
<div class="space-y-5">
    <p class="text-sm text-slate-600">
        Encrypted at rest. Available to your Drupal site via <code class="bg-slate-100 px-1 rounded font-mono">getenv('NAME')</code>.
        Container restarts automatically on save.
    </p>

    <div class="rounded-lg bg-slate-50 border border-slate-200 px-4 py-3 text-xs text-slate-600">
        <p class="font-medium text-slate-900 mb-1">Inheritance order</p>
        <p>project (site-level) → parent environment chain → this environment. Later layers win.</p>
        <a href="{{ route('sites.env-vars', $site->slug) }}"
            class="text-purple-700 hover:text-purple-900 mt-1 inline-block focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">Edit project-level
            variables →</a>
    </div>

    {{-- Effective (resolved) variables, including inherited --}}
    <x-card>
        <x-slot:title>Effective variables ({{ count($resolvedVars) }})</x-slot:title>
        @if (empty($resolvedVars))
            <x-empty-state icon="lucide:key-round" title="No environment variables set"
                description="Add a variable below to make it available to Drupal at runtime." />
        @else
            <ul class="-mx-6 divide-y divide-slate-100">
                @foreach ($resolvedVars as $key => $info)
                    @php
                        [$scopeTone, $scopeLabel] = match (true) {
                            $info['source'] === 'self' => ['purple', 'this env'],
                            $info['source'] === 'site' => ['info', 'project'],
                            default => ['neutral', 'inherited ' . str_replace('parent:', '↑ ', $info['source'])],
                        };
                    @endphp
                    <li class="flex items-center gap-3 px-6 py-2.5">
                        <code class="text-sm font-mono text-slate-900 flex-shrink-0 max-w-[200px] truncate">{{ $key }}</code>
                        <span data-envvar-value="{{ $key }}"
                            class="flex-1 text-xs text-slate-500 font-mono truncate">****{{ substr($info['value'], -4) }}</span>
                        <x-badge :tone="$scopeTone">{{ $scopeLabel }}</x-badge>

                        @if (array_key_exists($key, $envVars))
                            <button type="button" data-envvar-action="reveal"
                                data-url="{{ route('environments.reveal-env-var', [$site->slug, $env->slug, $key]) }}" data-key="{{ $key }}"
                                title="Show / hide value"
                                class="text-slate-500 hover:text-slate-900 px-1.5 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                <iconify-icon icon="lucide:eye" class="text-sm"></iconify-icon><span class="sr-only">Reveal</span>
                            </button>
                            <button type="button" data-envvar-action="copy"
                                data-url="{{ route('environments.reveal-env-var', [$site->slug, $env->slug, $key]) }}" data-key="{{ $key }}"
                                title="Copy to clipboard"
                                class="text-slate-500 hover:text-slate-900 px-1.5 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                <iconify-icon icon="lucide:copy" class="text-sm"></iconify-icon><span class="sr-only">Copy</span>
                            </button>
                            <a href="{{ route('environments.env-vars', ['slug' => $site->slug, 'envSlug' => $env->slug, 'edit' => $key]) }}"
                                data-envvar-action="edit" data-key="{{ $key }}"
                                class="text-xs text-slate-600 hover:text-slate-900 font-medium px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">Edit</a>
                            <form method="POST" action="{{ route('environments.delete-env-var', [$site->slug, $env->slug, $key]) }}"
                                onsubmit="return confirm('Remove {{ $key }} override? The inherited value (if any) will take effect after container restart.')">
                                @csrf @method('DELETE')
                                <button type="submit"
                                    class="text-xs text-red-700 hover:text-red-900 font-medium px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-red-500/30">Remove</button>
                            </form>
                        @else
                            <a href="{{ route('environments.env-vars', ['slug' => $site->slug, 'envSlug' => $env->slug, 'edit' => $key]) }}"
                                data-envvar-action="edit" data-key="{{ $key }}"
                                class="text-xs text-slate-600 hover:text-slate-900 font-medium px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30">Override</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    {{-- Add or edit --}}
    <x-card id="env-var-form-card">
        <x-slot:title id="env-var-form-heading">{{ $editKey ? 'Edit ' . $editKey : 'Add a variable' }}</x-slot:title>
        <form id="env-var-form" method="POST" action="{{ route('environments.set-env-var', [$site->slug, $env->slug]) }}" class="space-y-3">
            @csrf
            <div>
                <label for="env-var-key" class="block text-xs font-medium text-slate-700 mb-1">Name</label>
                <input type="text" name="key" id="env-var-key" value="{{ $editKey }}" placeholder="STRIPE_SECRET_KEY" required
                    pattern="[A-Z][A-Z0-9_]*" @readonly($editKey) aria-describedby="env-var-key-hint"
                    class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                <p id="env-var-key-hint" class="text-xs text-slate-500 mt-1 flex items-center gap-1">
                    <iconify-icon icon="lucide:info" class="text-xs"></iconify-icon>
                    UPPER_SNAKE_CASE only. Re-using an existing name overwrites it.
                </p>
            </div>
            <div>
                <label for="env-var-value" class="block text-xs font-medium text-slate-700 mb-1">Value</label>
                <input type="password" name="value" id="env-var-value" placeholder="{{ $editKey ? 'New value (current is encrypted)' : 'sk_test_...' }}"
                    required autocomplete="new-password" aria-describedby="env-var-value-hint"
                    class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                <p id="env-var-value-hint" class="text-xs text-slate-500 mt-1 flex items-center gap-1">
                    <iconify-icon icon="lucide:lock" class="text-xs"></iconify-icon>
                    Stored encrypted at rest.
                </p>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" id="env-var-cancel"
                    class="px-4 py-2 border border-slate-300 text-slate-700 text-sm font-medium rounded-lg hover:bg-slate-50 {{ $editKey ? '' : 'hidden' }} focus:outline-none focus:ring-2 focus:ring-purple-500/30">Cancel</button>
                <x-button variant="primary">Save &amp; restart container</x-button>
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
        if (!form) return;
        const heading = document.getElementById('env-var-form-heading');
        const keyInput = document.getElementById('env-var-key');
        const valInput = document.getElementById('env-var-value');
        const cancel = document.getElementById('env-var-cancel');
        const toast = document.getElementById('env-var-toast');

        function flash(msg) {
            toast.textContent = msg;
            toast.classList.remove('hidden');
            setTimeout(() => toast.classList.add('hidden'), 2500);
        }

        function enterEditMode(key) {
            heading.textContent = 'Edit ' + key;
            keyInput.value = key;
            keyInput.readOnly = true;
            valInput.value = '';
            valInput.placeholder = 'New value (current is encrypted)';
            cancel.classList.remove('hidden');
            valInput.focus();
            document.getElementById('env-var-form-card').scrollIntoView({
                behavior: 'smooth',
                block: 'center'
            });
        }

        function exitEditMode() {
            heading.textContent = 'Add a variable';
            keyInput.value = '';
            keyInput.readOnly = false;
            valInput.value = '';
            valInput.placeholder = 'sk_test_...';
            cancel.classList.add('hidden');
        }

        cancel.addEventListener('click', exitEditMode);
        document.querySelectorAll('[data-envvar-action="edit"]').forEach(btn => {
            btn.addEventListener('click', (event) => {
                event.preventDefault();
                enterEditMode(btn.dataset.key);
            });
        });
        document.querySelectorAll('[data-envvar-action="copy"]').forEach(btn => {
            btn.addEventListener('click', async () => {
                try {
                    const resp = await fetch(btn.dataset.url, {
                        headers: {
                            'Accept': 'application/json'
                        }
                    });
                    if (!resp.ok) throw new Error('reveal failed');
                    const data = await resp.json();
                    await navigator.clipboard.writeText(data.value);
                    flash(btn.dataset.key + ' copied to clipboard');
                } catch (e) {
                    flash('Copy failed: ' + e.message);
                }
            });
        });
        document.querySelectorAll('[data-envvar-action="reveal"]').forEach(btn => {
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
                    const resp = await fetch(btn.dataset.url, {
                        headers: {
                            'Accept': 'application/json'
                        }
                    });
                    if (!resp.ok) throw new Error('reveal failed');
                    const data = await resp.json();
                    valEl.textContent = data.value;
                    btn.querySelector('iconify-icon').setAttribute('icon', 'lucide:eye-off');
                    revealed = true;
                } catch (e) {
                    flash('Reveal failed: ' + e.message);
                }
            });
        });
    })();
</script>
