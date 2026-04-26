<x-app-layout :title="$env->name . ' — Environment variables'">
    <div class="max-w-3xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-gray-900">{{ $env->name }}</a>
            <span>›</span>
            <span>Environment variables</span>
        </div>

        <div>
            <h1 class="text-2xl font-bold text-gray-900">Environment variables</h1>
            <p class="text-sm text-gray-500 mt-1">
                Encrypted at rest. Available to your Drupal site via <code class="bg-gray-100 px-1 rounded">getenv('NAME')</code>.
                The container restarts automatically when you save or remove a variable (volume preserves your data).
            </p>
        </div>

        {{-- Existing variables --}}
        <div class="bg-white rounded-xl border border-gray-200">
            @if(empty($envVars))
            <div class="px-6 py-10 text-center text-sm text-gray-500">
                No environment variables set yet.
            </div>
            @else
            <ul class="divide-y divide-gray-100">
                @foreach($envVars as $key => $value)
                <li class="flex items-center gap-4 px-6 py-3">
                    <code class="text-sm font-mono text-gray-900 flex-1 truncate">{{ $key }}</code>
                    <span class="text-xs text-gray-400 font-mono whitespace-nowrap">****{{ substr($value, -4) }}</span>

                    <button type="button"
                            data-action="copy"
                            data-url="{{ route('environments.reveal-env-var', [$site->slug, $env->slug, $key]) }}"
                            data-key="{{ $key }}"
                            class="text-xs text-purple-600 hover:text-purple-800 font-medium">
                        Copy
                    </button>

                    <button type="button"
                            data-action="edit"
                            data-key="{{ $key }}"
                            class="text-xs text-gray-600 hover:text-gray-900 font-medium">
                        Edit
                    </button>

                    <form method="POST" action="{{ route('environments.delete-env-var', [$site->slug, $env->slug, $key]) }}"
                          onsubmit="return confirm('Remove {{ $key }}? The container will restart.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-xs text-red-600 hover:text-red-800 font-medium">Remove</button>
                    </form>
                </li>
                @endforeach
            </ul>
            @endif
        </div>

        {{-- Add or edit --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6" id="env-var-form-card">
            <h2 class="text-base font-semibold text-gray-900 mb-3" id="env-var-form-heading">Add a variable</h2>
            <form id="env-var-form" method="POST" action="{{ route('environments.set-env-var', [$site->slug, $env->slug]) }}" class="space-y-3">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-gray-700 mb-1">Name</label>
                    <input type="text" name="key" id="env-var-key" placeholder="STRIPE_SECRET_KEY" required pattern="[A-Z][A-Z0-9_]*"
                           class="w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm font-mono">
                    <p class="text-xs text-gray-500 mt-1">UPPER_SNAKE_CASE only. Re-using an existing name overwrites it.</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-700 mb-1">Value</label>
                    <input type="password" name="value" id="env-var-value" placeholder="sk_test_..." required autocomplete="new-password"
                           class="w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm font-mono">
                    <p class="text-xs text-gray-500 mt-1">Stored encrypted. Use Copy on existing rows to retrieve a value.</p>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" id="env-var-cancel" class="px-4 py-2 border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 hidden">Cancel</button>
                    <button type="submit" class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                        Save &amp; restart container
                    </button>
                </div>
            </form>
        </div>

        <div id="env-var-toast" class="hidden fixed bottom-6 right-6 bg-gray-900 text-white text-sm px-4 py-2 rounded-lg shadow-lg z-50"></div>

        <script>
            (function () {
                const form     = document.getElementById('env-var-form');
                const heading  = document.getElementById('env-var-form-heading');
                const keyInput = document.getElementById('env-var-key');
                const valInput = document.getElementById('env-var-value');
                const cancel   = document.getElementById('env-var-cancel');
                const toast    = document.getElementById('env-var-toast');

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
                    document.getElementById('env-var-form-card').scrollIntoView({ behavior: 'smooth', block: 'center' });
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

                document.querySelectorAll('[data-action="edit"]').forEach(btn => {
                    btn.addEventListener('click', () => enterEditMode(btn.dataset.key));
                });

                document.querySelectorAll('[data-action="copy"]').forEach(btn => {
                    btn.addEventListener('click', async () => {
                        try {
                            const resp = await fetch(btn.dataset.url, { headers: { 'Accept': 'application/json' } });
                            if (!resp.ok) throw new Error('reveal failed');
                            const data = await resp.json();
                            await navigator.clipboard.writeText(data.value);
                            flash(btn.dataset.key + ' copied to clipboard');
                        } catch (e) {
                            flash('Copy failed: ' + e.message);
                        }
                    });
                });
            })();
        </script>

        <div class="bg-blue-50 border border-blue-200 rounded-xl p-5 text-sm text-blue-900">
            <p class="font-medium mb-1">Using these in Drupal</p>
            <p class="text-blue-800 mb-2">In <code class="bg-blue-100 px-1 rounded">web/sites/default/settings.php</code>:</p>
            <pre class="bg-blue-950 text-blue-100 text-xs p-3 rounded-lg overflow-x-auto">$config['stripe.settings']['secret_key'] = getenv('STRIPE_SECRET_KEY');</pre>
        </div>
    </div>
</x-app-layout>
