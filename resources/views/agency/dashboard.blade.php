<x-app-layout title="Agency Dashboard">
    @php
        $teamMemberships = $agency->memberships->where('user_id', '!=', $agency->owner_id);
        $seatPrice = number_format(config('lifna.agency_seat_price_pence') / 100, 2);
        $billableSeatLabel = $stats['billable_seats'] . ' billable seat' . ($stats['billable_seats'] === 1 ? '' : 's') . ' at £' . $seatPrice . '/user/mo';
        $statCards = [
            ['Total sites', $stats['total_sites'], 'lucide:globe'],
            ['Active paying', $stats['active_sites'], 'lucide:badge-check'],
            ['Team members', $stats['total_members'], 'lucide:users'],
            ['Payout balance', '£' . number_format($stats['payout_balance'], 2), 'lucide:banknote'],
        ];
    @endphp

    <x-page-header :title="$agency->name" subtitle="Agency dashboard." icon="lucide:building-2">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New client site</x-button>
        </x-slot:actions>
    </x-page-header>

    @if (session('temporary_password'))
        <x-card class="mb-5" tone="warning" title="Temporary password generated"
            subtitle="Share this with the team member through a trusted channel. It is only shown once.">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="text-sm font-medium text-slate-900">{{ session('temporary_password_email') }}</p>
                    <code class="mt-2 inline-flex rounded-lg bg-slate-950 px-3 py-2 text-sm font-semibold text-white">{{ session('temporary_password') }}</code>
                </div>
                <x-badge tone="warning" icon="lucide:key-round">One-time display</x-badge>
            </div>
        </x-card>
    @endif

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-5">
        @foreach ($statCards as [$label, $value, $icon])
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5">
                <iconify-icon icon="{{ $icon }}" class="text-purple-700 text-xl"></iconify-icon>
                <p class="text-2xl font-bold text-slate-900 mt-3">{{ $value }}</p>
                <p class="text-xs text-slate-500 mt-0.5">{{ $label }}</p>
            </div>
        @endforeach
    </div>

    @if ($agency->discount_status === 'none' && $agency->isEligibleForDiscount())
        <x-card padding="px-6 py-5" class="mb-5 bg-purple-50 border-purple-200">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-full bg-purple-700 flex items-center justify-center flex-shrink-0">
                    <iconify-icon icon="lucide:percent" class="text-white text-xl"></iconify-icon>
                </div>
                <div class="flex-1">
                    <p class="text-sm font-semibold text-slate-900">You're eligible for a 10% volume discount</p>
                    <p class="text-sm text-slate-700 mt-0.5">You have {{ $stats['active_sites'] }} active paying sites. Apply now to reduce your base costs by
                        10%.</p>
                </div>
                <form method="POST" action="{{ route('agency.discount.apply') }}">
                    @csrf
                    <x-button variant="primary" size="sm">Apply for discount</x-button>
                </form>
            </div>
        </x-card>
    @elseif($agency->discount_status === 'approved')
        <x-card tone="success" padding="px-5 py-3" class="mb-5">
            <p class="text-sm flex items-center gap-2">
                <iconify-icon icon="lucide:badge-check" class="text-emerald-600 text-lg"></iconify-icon>
                Volume discount approved: <strong class="text-slate-900">{{ $agency->discount_percent }}% off</strong> your base costs.
            </p>
        </x-card>
    @elseif($agency->discount_status === 'applied')
        <x-card tone="warning" padding="px-5 py-3" class="mb-5">
            <p class="text-sm flex items-center gap-2">
                <iconify-icon icon="lucide:clock" class="text-amber-600 text-lg"></iconify-icon>
                Your discount application is under review.
            </p>
        </x-card>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <x-card title="Team members" :subtitle="$billableSeatLabel">
            @if ($canManageTeam)
                <form method="POST" action="{{ route('agency.team.store') }}" class="mb-5 grid gap-3 sm:grid-cols-5">
                    @csrf
                    <div class="sm:col-span-2">
                        <label for="team_name" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Name</label>
                        <input id="team_name" name="name" type="text" value="{{ old('name') }}" required
                            class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                    </div>
                    <div class="sm:col-span-2">
                        <label for="team_email" class="text-xs font-semibold uppercase tracking-wider text-slate-500">Email</label>
                        <input id="team_email" name="email" type="email" value="{{ old('email') }}" required
                            class="mt-1 w-full rounded-xl border-slate-200 text-sm shadow-sm focus:border-purple-500 focus:ring-purple-500">
                    </div>
                    <div class="flex items-end">
                        <x-button size="sm" icon="lucide:user-plus" class="w-full">Add</x-button>
                    </div>
                </form>
            @endif

            <div class="divide-y divide-slate-100">
                <div class="flex items-center justify-between gap-3 py-3">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-slate-900 truncate">{{ $agency->owner->name }}</p>
                        <p class="text-xs text-slate-500 truncate">{{ $agency->owner->email }}</p>
                    </div>
                    <x-badge tone="purple" icon="lucide:crown">Owner</x-badge>
                </div>
                @foreach ($teamMemberships as $membership)
                    <div class="flex items-center justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-slate-900 truncate">{{ $membership->user->name }}</p>
                            <p class="text-xs text-slate-500 truncate">{{ $membership->user->email }}</p>
                        </div>
                        <div class="flex flex-shrink-0 items-center gap-2">
                            <x-badge tone="info" icon="lucide:settings">Site manager</x-badge>
                            @if ($canManageTeam)
                                <form method="POST" action="{{ route('agency.team.destroy', $membership) }}"
                                    onsubmit="return confirm('Remove this team member from the agency?');">
                                    @csrf
                                    @method('DELETE')
                                    <x-button size="sm" variant="danger" icon="lucide:user-minus">Remove</x-button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </x-card>

        <x-card title="Client sites" padding="p-0">
            @if ($agency->sites->isEmpty())
                <x-empty-state icon="lucide:globe" title="No client sites yet" description="Create the first one and apply your markup." />
            @else
                <div class="divide-y divide-slate-100">
                    @foreach ($agency->sites as $site)
                        <a href="{{ route('sites.show', $site->slug) }}" class="flex items-center justify-between px-5 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-slate-900 truncate">{{ $site->name }}</p>
                                <p class="text-xs text-slate-500 truncate font-mono">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                            </div>
                            @if ($site->agency_markup)
                                <p class="text-xs text-slate-500 mr-3 hidden sm:block">
                                    Client £{{ number_format(($site->agency_markup['price_pence'] ?? 2500) / 100, 2) }} · Markup
                                    £{{ number_format(($site->agency_markup['markup_pence'] ?? 0) / 100, 2) }}
                                </p>
                            @endif
                            <iconify-icon icon="lucide:chevron-right" class="text-slate-400 flex-shrink-0"></iconify-icon>
                        </a>
                    @endforeach
                </div>
            @endif
        </x-card>

        <x-card title="Recent payout ledger" padding="p-0">
            @if ($agency->payoutLedger->isEmpty())
                <x-empty-state icon="lucide:banknote" title="No ledger entries yet" />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($agency->payoutLedger->take(10) as $entry)
                        <li class="flex items-center justify-between px-5 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="text-slate-900 truncate">{{ $entry->description ?? ucfirst($entry->type) }}</p>
                                <p class="text-xs text-slate-400">{{ $entry->period }} · {{ $entry->created_at->format('d M Y') }}</p>
                            </div>
                            <span class="font-semibold {{ $entry->amount > 0 ? 'text-emerald-700' : 'text-red-600' }}">
                                {{ $entry->amount > 0 ? '+' : '' }}£{{ number_format(abs($entry->amount), 2) }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
</x-app-layout>
