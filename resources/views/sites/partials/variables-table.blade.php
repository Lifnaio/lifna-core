@php
    $labels = app(\App\Services\SiteOverview::class);
    $scopeName = $varsEnv ? $labels->environmentLabel($varsEnv) : 'Site-wide';
    $setUrl = $varsEnv ? route('environments.set-env-var', [$site->slug, $varsEnv->slug]) : route('sites.set-env-var', $site->slug);
    $deleteUrl = fn(string $key) => $varsEnv
        ? route('environments.delete-env-var', [$site->slug, $varsEnv->slug, $key])
        : route('sites.delete-env-var', [$site->slug, $key]);
    $pending = $varsEnv ? $varsEnv->envVarPendingDiff() : ['added' => [], 'changed' => [], 'removed' => []];
    $pendingCount = count($pending['added']) + count($pending['changed']) + count($pending['removed']);
    $pendingNote = fn(string $key) => match (true) {
        in_array($key, $pending['changed'], true) => 'Changed, waiting for release',
        in_array($key, $pending['removed'], true) => 'Removed, waiting for release',
        default => null,
    };
    $rows = collect($varRows['own'])
        ->map(fn($row) => $row + ['set_on' => $scopeName, 'own' => true])
        ->concat(
            collect($varRows['inherited'])->map(
                fn($row) => $row + ['set_on' => $row['note'] === 'From project' ? 'Site-wide' : str_replace('From ', '', $row['note']), 'own' => false],
            ),
        )
        ->sortBy('key')
        ->values();
@endphp
<div id="variables" class="scroll-mt-6" data-variables-table>
    <form method="GET" action="{{ route('sites.settings', $site->slug) }}"
        class="mb-5 flex flex-wrap items-end gap-x-4 gap-y-2 rounded-card border border-line bg-surface p-3" data-environment-picker>
        <input type="hidden" name="tab" value="variables">
        <div class="w-full sm:w-64">
            <x-lifna::label for="variables-scope">Environment</x-lifna::label>
            <x-lifna::select id="variables-scope" name="vars" data-auto-submit>
                <option value="site" @selected(!$varsEnv)>Site-wide, every environment</option>
                @foreach ($varsEnvironments as $environment)
                    <option value="{{ $environment->slug }}" @selected($varsEnv?->id === $environment->id)>{{ $labels->environmentLabel($environment) }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <x-lifna::button variant="secondary" type="submit" data-auto-submit-fallback>Show</x-lifna::button>
        <p class="flex min-h-9 flex-1 flex-wrap items-center gap-2 text-fg-muted">
            @if (!$varsEnv)
                Every environment uses these unless it sets its own value.
            @elseif ($varsEnv->isProduction())
                <x-lifna::badge tone="warning" icon="lucide:globe">Live site</x-lifna::badge> Changes here reach your visitors.
            @else
                Changes here restart {{ $scopeName }}.
            @endif
        </p>
    </form>
    @include('components.partials.auto-submit')

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-fg-muted">
            @if ($varsEnv)
                Variables that apply to <span class="font-medium text-fg">{{ $scopeName }}</span>, including the ones it inherits.
            @else
                Variables every environment inherits.
            @endif
        </p>
        <div class="flex flex-wrap gap-2">
            @if ($varsEnv)
                <x-lifna::button variant="secondary" icon="lucide:clipboard-paste" :href="route('environments.env-vars', [$site->slug, $varsEnv->slug])">Paste a .env file</x-lifna::button>
            @else
                <x-lifna::button variant="secondary" icon="lucide:clipboard-paste" href="#paste-env" data-open-paste>Paste a .env file</x-lifna::button>
            @endif
            <x-lifna::button icon="lucide:plus" type="button" data-lifna-open="variable-add">Add variable</x-lifna::button>
        </div>
    </div>

    @if ($pendingCount > 0)
        <x-lifna::alert tone="info" :live="false" class="mb-5" data-variables-pending :title="$pendingCount . ' ' . Str::plural('change', $pendingCount) . ' ' . ($pendingCount === 1 ? 'is' : 'are') . ' waiting to be applied'">
            {{ $scopeName }} is released by hand, so changes to its variables are held until you apply them. Applying restarts {{ $scopeName }}.
            <x-slot:actions>
                <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $varsEnv->slug]) }}">@csrf
                    <x-lifna::button size="sm" icon="lucide:rocket" type="submit">Apply changes</x-lifna::button>
                </form>
                <form method="POST" action="{{ route('environments.discard-pending-env-vars', [$site->slug, $varsEnv->slug]) }}">@csrf
                    <x-lifna::button size="sm" variant="secondary" type="submit">Discard changes</x-lifna::button>
                </form>
            </x-slot:actions>
        </x-lifna::alert>
    @endif

    @if ($rows->isEmpty() && $pending['added'] === [])
        <x-lifna::empty-state :level="3" icon="lucide:key-round" title="No variables yet"
            description="Add API keys and other settings here. Drupal reads them with getenv(), and they are stored encrypted."
            class="rounded-card border border-line bg-surface" />
    @else
        <x-lifna::table caption="Variables for {{ $scopeName }}">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Name</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Value</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Set on</th>
                    <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($rows as $row)
                    @php
                        $menuId = 'var-' . md5($row['key'] . $row['set_on']);
                        $note = $row['own'] ? $pendingNote($row['key']) : null;
                        $sourceSlug = $row['set_on'] === 'Site-wide' ? null : $varsEnvironments->firstWhere('name', $row['set_on'])?->slug;
                        $sourceUrl = route('sites.settings', array_filter([$site->slug, 'tab' => 'variables', 'vars' => $sourceSlug]));
                    @endphp
                    <tr class="max-sm:relative" data-variable-row="{{ $row['key'] }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-10">
                            <span class="break-all font-mono text-xs font-medium text-fg">{{ $row['key'] }}</span>
                            @if ($note)
                                <span class="mt-1 block"><x-lifna::badge tone="warning">{{ $note }}</x-lifna::badge></span>
                            @elseif ($row['own'] && $row['note'])
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $row['note'] }}</span>
                            @endif
                        </td>
                        <td data-label="Value" class="px-4 py-3">
                            <span class="flex min-w-0 items-center gap-2">
                                <span class="break-all font-mono text-xs text-fg-muted" data-variable-value>{{ $row['masked'] }}</span>
                                <button type="button"
                                    class="shrink-0 rounded-control px-1.5 text-xs font-medium text-fg-muted underline-offset-4 hover:text-fg hover:underline"
                                    data-reveal-url="{{ $row['reveal_url'] }}" aria-label="Show the value of {{ $row['key'] }}">Show</button>
                            </span>
                        </td>
                        <td data-label="Set on" class="px-4 py-3 text-fg-muted">{{ $row['set_on'] }}</td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            <x-lifna::dropdown :id="$menuId" icon="lucide:ellipsis" ariaLabel="Actions for {{ $row['key'] }}" align="right"
                                size="sm" variant="ghost">
                                @if ($row['own'])
                                    <x-lifna::dropdown-item icon="lucide:pencil" data-variable-edit="{{ $row['key'] }}">Edit</x-lifna::dropdown-item>
                                    <x-lifna::dropdown-item icon="lucide:trash-2"
                                        onclick="openConfirmModal('{{ $menuId }}-remove')">Remove…</x-lifna::dropdown-item>
                                @else
                                    <x-lifna::dropdown-item icon="lucide:split" data-variable-edit="{{ $row['key'] }}">Override on
                                        {{ $scopeName }}</x-lifna::dropdown-item>
                                    <x-lifna::dropdown-item icon="lucide:arrow-up-right" :href="$sourceUrl">Change where it is set</x-lifna::dropdown-item>
                                @endif
                            </x-lifna::dropdown>
                            @if ($row['own'])
                                <x-confirm-modal :id="$menuId . '-remove'" :title="'Remove ' . $row['key'] . '?'" :message="$varsEnv
                                    ? ($varsEnv->envVarsAreStaged()
                                        ? 'The removal waits until you apply changes on ' . $scopeName . '.'
                                        : $scopeName . ' restarts without it.')
                                    : 'Environments stop using it on their next restart, unless they set their own value.'" confirmLabel="Remove" :action="$deleteUrl($row['key'])"
                                    method="DELETE" />
                            @endif
                        </td>
                    </tr>
                @endforeach
                @foreach ($pending['added'] as $key)
                    <tr data-variable-row="{{ $key }}">
                        <td data-primary class="px-4 py-3">
                            <span class="break-all font-mono text-xs font-medium text-fg">{{ $key }}</span>
                            <span class="mt-1 block"><x-lifna::badge tone="warning">Added, waiting for release</x-lifna::badge></span>
                        </td>
                        <td data-label="Value" class="px-4 py-3 text-fg-muted">Hidden</td>
                        <td data-label="Set on" class="px-4 py-3 text-fg-muted">{{ $scopeName }}</td>
                        <td class="px-4 py-3"></td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
    @endif
    <p class="mt-3 text-xs text-fg-muted">An environment uses its own value first, then the one it was copied from, then the site-wide value. Values are stored
        encrypted and only load when you choose Show.</p>

    <x-lifna::dialog id="variable-add" title="Add a variable" :description="'Set on ' . $scopeName . '.'">
        <form method="POST" action="{{ $setUrl }}" class="space-y-4 p-5" data-variable-form>
            @csrf
            <div>
                <x-lifna::label for="variable-key">Name</x-lifna::label>
                <x-lifna::input id="variable-key" name="key" required pattern="[A-Z][A-Z0-9_]*" placeholder="STRIPE_SECRET_KEY" autocomplete="off"
                    spellcheck="false" class="font-mono" hint="Capital letters, digits and underscores." :error="$errors->get('key')" />
            </div>
            <div>
                <x-lifna::label for="variable-value">Value</x-lifna::label>
                <x-lifna::textarea id="variable-value" name="value" required rows="3" autocomplete="off" spellcheck="false" :mono="true"
                    :error="$errors->get('value')" />
            </div>
            <div class="flex justify-end gap-2">
                <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                <x-lifna::button type="submit">Save</x-lifna::button>
            </div>
        </form>
    </x-lifna::dialog>
</div>

@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.addEventListener('click', async event => {
            const reveal = event.target.closest('[data-reveal-url]');
            if (reveal) {
                const cell = reveal.parentElement.querySelector('[data-variable-value]');
                if (reveal.dataset.revealed) {
                    cell.textContent = reveal.dataset.masked;
                    reveal.textContent = 'Show';
                    delete reveal.dataset.revealed;
                    return;
                }
                const response = await fetch(reveal.dataset.revealUrl, {
                    headers: {
                        Accept: 'application/json'
                    }
                });
                if (!response.ok) return;
                reveal.dataset.masked = cell.textContent;
                cell.textContent = (await response.json()).value;
                reveal.textContent = 'Hide';
                reveal.dataset.revealed = '1';
                return;
            }
            const edit = event.target.closest('[data-variable-edit]');
            if (edit) {
                const dialog = document.getElementById('variable-add');
                document.getElementById('variable-add-title').textContent = 'Change ' + edit.dataset.variableEdit;
                dialog.querySelector('[name=key]').value = edit.dataset.variableEdit;
                dialog.querySelector('[name=value]').value = '';
                dialog.showModal();
                dialog.querySelector('[name=value]').focus();
                return;
            }
            const paste = event.target.closest('[data-open-paste]');
            if (paste) {
                const details = document.getElementById('paste-env');
                if (details) details.open = true;
            }
        });
        document.querySelector('[data-lifna-open="variable-add"]')?.addEventListener('click', () => {
            const dialog = document.getElementById('variable-add');
            document.getElementById('variable-add-title').textContent = 'Add a variable';
            dialog.querySelector('[name=key]').value = '';
            dialog.querySelector('[name=value]').value = '';
        });
        @if ($errors->has('key') || $errors->has('value'))
            document.addEventListener('DOMContentLoaded', () => document.getElementById('variable-add')?.showModal());
        @endif
    </script>
@endonce
