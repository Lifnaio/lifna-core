<x-app-layout :title="$site->name . ' — Project variables'" :currentSite="$site">
    <x-page-header title="Project variables" icon="lucide:key-round"
                   subtitle="Encrypted at rest. Inherited by every environment unless overridden."
                   :breadcrumbs="[
                        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                        ['label' => 'Project variables'],
                   ]" />

    <div class="max-w-3xl space-y-5">
        <x-card padding="p-0">
            @if(empty($envVars))
            <x-empty-state icon="lucide:key-round" title="No project variables yet"
                           description="Add a variable below to share a value across all environments." />
            @else
            <ul class="divide-y divide-slate-100">
                @foreach($envVars as $key => $value)
                <li class="flex items-center gap-3 px-5 py-3">
                    <code class="text-sm font-mono text-slate-900 flex-1 truncate">{{ $key }}</code>
                    <span class="text-xs text-slate-400 font-mono whitespace-nowrap">****{{ substr($value, -4) }}</span>

                    <button type="button" data-action="copy"
                            data-url="{{ route('sites.reveal-env-var', [$site->slug, $key]) }}"
                            data-key="{{ $key }}"
                            class="text-xs text-purple-700 hover:text-purple-900 font-medium px-2 py-1">Copy</button>

                    <button type="button" data-action="edit" data-key="{{ $key }}"
                            class="text-xs text-slate-600 hover:text-slate-900 font-medium px-2 py-1">Edit</button>

                    <form method="POST" action="{{ route('sites.delete-env-var', [$site->slug, $key]) }}"
                          onsubmit="return confirm('Remove project variable {{ $key }}? Environments without their own override will lose this value on next restart.')">
                        @csrf @method('DELETE')
                        <button type="submit" class="text-xs text-red-700 hover:text-red-900 font-medium px-2 py-1">Remove</button>
                    </form>
                </li>
                @endforeach
            </ul>
            @endif
        </x-card>

        <x-card title="Add a project variable" id="env-var-form-card">
            <form id="env-var-form" method="POST" action="{{ route('sites.set-env-var', $site->slug) }}" class="space-y-3">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Name</label>
                    <input type="text" name="key" id="env-var-key" placeholder="STRIPE_SECRET_KEY" required pattern="[A-Z][A-Z0-9_]*"
                           class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                    <p class="text-xs text-slate-500 mt-1">UPPER_SNAKE_CASE only. Re-using an existing name overwrites it.</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Value</label>
                    <input type="password" name="value" id="env-var-value" placeholder="sk_test_..." required autocomplete="new-password"
                           class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
                    <p class="text-xs text-slate-500 mt-1">Stored encrypted. Use Copy on existing rows to retrieve a value.</p>
                </div>
                <div class="flex justify-end gap-2">
                    <x-button type="button" id="env-var-cancel" variant="ghost" class="hidden">Cancel</x-button>
                    <x-button variant="primary" id="env-var-form-heading">Save</x-button>
                </div>
            </form>
        </x-card>

        <x-card>
            <p class="font-medium text-slate-900 mb-1">Inheritance</p>
            <p class="text-sm text-slate-600">
                Variables resolve in this order: <strong>project (here)</strong> → <strong>parent environment chain</strong> → <strong>environment-specific value</strong>.
                Set a value on a child environment to override the project default for that environment only.
            </p>
        </x-card>

        <div id="env-var-toast" class="hidden fixed bottom-6 right-6 bg-slate-900 text-white text-sm px-4 py-2 rounded-lg shadow-lg z-50"></div>
    </div>

    <script>
    (function () {
        const form    = document.getElementById('env-var-form');
        const submit  = document.getElementById('env-var-form-heading');
        const keyInp  = document.getElementById('env-var-key');
        const valInp  = document.getElementById('env-var-value');
        const cancel  = document.getElementById('env-var-cancel');
        const toast   = document.getElementById('env-var-toast');

        function flash(msg) {
            toast.textContent = msg;
            toast.classList.remove('hidden');
            setTimeout(() => toast.classList.add('hidden'), 2500);
        }
        function enterEdit(key) {
            keyInp.value = key; keyInp.readOnly = true; valInp.value = '';
            valInp.placeholder = 'New value (current is encrypted)';
            cancel.classList.remove('hidden');
            valInp.focus();
            document.getElementById('env-var-form-card').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        function exitEdit() {
            keyInp.value = ''; keyInp.readOnly = false; valInp.value = '';
            valInp.placeholder = 'sk_test_...';
            cancel.classList.add('hidden');
        }
        cancel.addEventListener('click', exitEdit);
        document.querySelectorAll('[data-action="edit"]').forEach(b => b.addEventListener('click', () => enterEdit(b.dataset.key)));
        document.querySelectorAll('[data-action="copy"]').forEach(b => b.addEventListener('click', async () => {
            try {
                const r = await fetch(b.dataset.url, { headers: { 'Accept': 'application/json' } });
                if (!r.ok) throw new Error('reveal failed');
                const d = await r.json();
                await navigator.clipboard.writeText(d.value);
                flash(b.dataset.key + ' copied to clipboard');
            } catch (e) { flash('Copy failed: ' + e.message); }
        }));
    })();
    </script>
</x-app-layout>
