<x-app-layout title="Client records">
    @php
        $offered = (bool) config('lifna.features.client_access');
        $teamMemberships = $agency->memberships->where('user_id', '!=', $agency->owner_id);
        $seatPrice = number_format(config('lifna.agency_seat_price_pence') / 100, 2);
        $billableSeatLabel = $stats['billable_seats'] . ' billable seat' . ($stats['billable_seats'] === 1 ? '' : 's') . ' at £' . $seatPrice . '/user/mo';
        $stats = [
            ['label' => 'Client sites', 'value' => $stats['total_sites']],
            ['label' => 'Live and paying', 'value' => $stats['active_sites']],
            ['label' => 'Team members', 'value' => $stats['total_members']],
            ['label' => 'Payout balance', 'value' => '£' . number_format($stats['payout_balance'], 2)],
        ];
        $payingSites = $stats[1]['value'];
    @endphp

    <x-page-header :title="$agency->name" subtitle="Your client sites, team and payouts." />

    @unless ($offered)
        <x-lifna::alert tone="info" class="mb-6" title="Client accounts are no longer offered">Everyone here keeps the access they have, and these records stay.
            To work with other people
            on sites, use a team.
            <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="route('workspace.members')">Go to members</x-lifna::button></x-slot:actions>
        </x-lifna::alert>
    @endunless

    @if (session('temporary_password'))
        <x-lifna::alert tone="warning" title="Temporary password for {{ session('temporary_password_email') }}" class="mb-6">
            <p>Send it to them privately. It is shown once.</p>
            <x-lifna::log-viewer class="mt-3" :log="session('temporary_password')" source="Temporary password" :compact="true" />
        </x-lifna::alert>
    @endif

    <x-lifna::stats :items="$stats" class="mb-6" />

    @if ($offered && $agency->discount_status === 'none' && $agency->isEligibleForDiscount())
        <x-lifna::alert tone="info" title="You can apply for a 10% volume discount" class="mb-6">
            <p>You have {{ $payingSites }} live and paying sites, which is enough to ask for 10% off your base costs.</p>
            <form method="POST" action="{{ route('agency.discount.apply') }}" class="mt-3">
                @csrf
                <x-lifna::button type="submit" size="sm" variant="secondary">Apply for discount</x-lifna::button>
            </form>
        </x-lifna::alert>
    @elseif($agency->discount_status === 'approved')
        <x-lifna::alert tone="success" class="mb-6">Volume discount approved: {{ $agency->discount_percent }}% off your base costs.</x-lifna::alert>
    @elseif($agency->discount_status === 'applied')
        <x-lifna::alert tone="info" class="mb-6">Your discount application is being reviewed.</x-lifna::alert>
    @endif

    @if ($offered)
        <x-card title="AI client tasks" :subtitle="$clientTaskAiConfigured
            ? 'Generate a task list for your client sites, or copy the prompt into your own AI assistant.'
            : 'Copy this prompt into your own AI assistant to get a task list for your client sites.'" class="mb-6">
            <div class="space-y-3">
                <x-lifna::textarea id="client-task-prompt" rows="8" readonly aria-label="Prompt"
                    class="font-mono text-xs">{{ $clientTaskPrompt }}</x-lifna::textarea>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-fg-muted">
                        @if ($clientTaskAiConfigured)
                            Generated tasks are not saved. Review before sharing if site names or URLs are client-sensitive.
                        @else
                            The prompt includes your client site names and addresses.
                        @endif
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($clientTaskAiConfigured)
                            <x-button type="button" variant="primary" size="sm" icon="lucide:sparkles" data-client-task-generate
                                data-url="{{ route('agency.client-task-suggestions.store') }}">
                                <span data-generate-label>Generate tasks</span>
                            </x-button>
                        @endif
                        <x-button type="button" variant="secondary" size="sm" icon="lucide:copy" data-copy-target="client-task-prompt">
                            <span data-copy-label>Copy prompt</span>
                        </x-button>
                    </div>
                </div>
                <div id="client-task-output" class="hidden rounded-card border border-line bg-surface">
                    <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
                        <p class="text-sm font-semibold text-fg">Generated client tasks</p>
                        <x-button type="button" variant="ghost" size="sm" icon="lucide:copy" data-copy-target="client-task-result">
                            <span data-copy-label>Copy result</span>
                        </x-button>
                    </div>
                    <pre id="client-task-result" class="max-h-96 overflow-auto whitespace-pre-wrap px-4 py-3 text-sm leading-6 text-fg-muted"></pre>
                </div>
                <div id="client-task-error" class="hidden rounded-card border border-danger-line bg-danger-soft px-4 py-3 text-sm text-danger-fg"></div>
            </div>
        </x-card>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <x-card title="Team members" :subtitle="$billableSeatLabel">
            @if ($offered && $canManageTeam)
                <form method="POST" action="{{ route('agency.team.store') }}" class="mb-5 grid gap-3 sm:grid-cols-5">
                    @csrf
                    <div class="sm:col-span-2">
                        <x-lifna::label for="team_name">Name</x-lifna::label>
                        <x-lifna::input id="team_name" name="name" value="{{ old('name') }}" :error="$errors->get('name')" required />
                    </div>
                    <div class="sm:col-span-2">
                        <x-lifna::label for="team_email">Email</x-lifna::label>
                        <x-lifna::input id="team_email" name="email" type="email" value="{{ old('email') }}" :error="$errors->get('email')" required />
                    </div>
                    <div class="flex items-end">
                        <x-button size="sm" icon="lucide:user-plus" class="w-full">Add</x-button>
                    </div>
                </form>
            @endif

            <div class="divide-y divide-line">
                <div class="flex items-center justify-between gap-3 py-3">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-fg truncate">{{ $agency->owner->name }}</p>
                        <p class="text-xs text-fg-muted truncate">{{ $agency->owner->email }}</p>
                    </div>
                    <x-lifna::badge>Owner</x-lifna::badge>
                </div>
                @foreach ($teamMemberships as $membership)
                    <div class="flex items-center justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-fg truncate">{{ $membership->user->name }}</p>
                            <p class="text-xs text-fg-muted truncate">{{ $membership->user->email }}</p>
                        </div>
                        <div class="flex flex-shrink-0 items-center gap-2">
                            <x-lifna::badge>Site manager</x-lifna::badge>
                            @if ($canManageTeam)
                                <form method="POST" action="{{ route('agency.team.destroy', $membership) }}"
                                    data-confirm="They lose access to the agency and its client sites."
                                    data-confirm-title="Remove {{ $membership->user->name }}?" data-confirm-label="Remove">
                                    @csrf
                                    @method('DELETE')
                                    <x-button size="sm" variant="ghost">Remove</x-button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </x-card>

        <x-card title="Client sites" padding="p-0">
            @if ($agency->sites->isEmpty())
                <x-empty-state icon="lucide:globe" title="No client sites yet" description="Sites linked to this agency are listed here." />
            @else
                <div class="divide-y divide-line">
                    @foreach ($agency->sites as $site)
                        <a href="{{ route('sites.show', $site->slug) }}" class="flex items-center justify-between px-5 py-3 hover:bg-subtle">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-fg truncate">{{ $site->name }}</p>
                                <p class="text-xs text-fg-muted truncate font-mono">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                            </div>
                            @if ($site->agency_markup)
                                <p class="text-xs text-fg-muted mr-3 hidden sm:block">
                                    Client £{{ number_format(($site->agency_markup['price_pence'] ?? config('lifna.base_price_pence')) / 100, 2) }} · Markup
                                    £{{ number_format(($site->agency_markup['markup_pence'] ?? 0) / 100, 2) }}
                                </p>
                            @endif
                            <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle flex-shrink-0"></iconify-icon>
                        </a>
                    @endforeach
                </div>
            @endif
        </x-card>

        <x-card title="Recent payout ledger" padding="p-0">
            @if ($agency->payoutLedger->isEmpty())
                <x-empty-state icon="lucide:banknote" title="No ledger entries yet" />
            @else
                <ul class="divide-y divide-line">
                    @foreach ($agency->payoutLedger->take(10) as $entry)
                        <li class="flex items-center justify-between px-5 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="text-fg truncate">{{ $entry->description ?? ucfirst($entry->type) }}</p>
                                <p class="text-xs text-fg-muted">{{ $entry->period }} · {{ $entry->created_at->format('d M Y') }}</p>
                            </div>
                            <span class="font-mono {{ $entry->amount > 0 ? 'text-success-fg' : 'text-danger-fg' }}">
                                {{ $entry->amount > 0 ? '+' : '' }}£{{ number_format(abs($entry->amount), 2) }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>

    @if ($offered)
        <script>
            document.querySelectorAll('[data-copy-target]').forEach(button => {
                button.addEventListener('click', async () => {
                    const target = document.getElementById(button.dataset.copyTarget);
                    if (!target) return;

                    await navigator.clipboard.writeText(target.value ?? target.innerText);
                    const label = button.querySelector('[data-copy-label]');
                    if (!label) return;

                    const original = label.textContent;
                    label.textContent = 'Copied';
                    setTimeout(() => label.textContent = original, 2000);
                });
            });

            document.querySelector('[data-client-task-generate]')?.addEventListener('click', async event => {
                const button = event.currentTarget;
                const label = button.querySelector('[data-generate-label]');
                const output = document.getElementById('client-task-output');
                const result = document.getElementById('client-task-result');
                const error = document.getElementById('client-task-error');
                const original = label?.textContent ?? 'Generate tasks';

                button.disabled = true;
                if (label) label.textContent = 'Generating…';
                error?.classList.add('hidden');

                try {
                    const response = await fetch(button.dataset.url, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({}),
                    });
                    const data = await response.json();

                    if (!response.ok) throw new Error(data.message || 'Unable to generate tasks.');

                    result.textContent = data.tasks;
                    output?.classList.remove('hidden');
                } catch (e) {
                    if (error) {
                        error.textContent = e.message || 'Unable to generate tasks.';
                        error.classList.remove('hidden');
                    }
                } finally {
                    button.disabled = false;
                    if (label) label.textContent = original;
                }
            });
        </script>
    @endif
</x-app-layout>
