@php
    use App\Services\Billing\Money;
    $format = fn(array $row): array => [
        $row[0],
        $row[1],
        $row[2] === null
            ? (str_starts_with((string) $row[1], 'Their own server')
                ? 'Not billed by Lifna'
                : 'Not decided')
            : ($row[2] === 0
                ? 'Nothing'
                : Money::full($row[2])),
        null,
    ];
    $sides = [
        ['Today', array_map($format, $before), Money::full($beforePence)],
        ['After the move', array_map($format, $after), $afterPence === null ? 'Not known yet' : Money::full($afterPence)],
    ];
    $agreed = collect($steps)->firstWhere('key', 'agreed')['done'];
    $ready = collect($steps)->every('done');
@endphp
<x-app-layout title="Move {{ $user->name }} (Admin)">
    <x-lifna::page-header :title="$user->name . ': move to a workspace plan'" subtitle="A preview. Opening this page changes nothing in Lifna or in Stripe." :breadcrumbs="[['label' => 'Older per-site plans', 'url' => route('admin.older-plans')], ['label' => $user->name]]" />
    @if ($opened)
        <x-lifna::alert tone="info" class="mb-6" title="This move is open">They can start a workspace plan from their billing page. Their per-site plan
            carries on until they do.</x-lifna::alert>
    @endif
    <div class="grid items-start gap-6 lg:grid-cols-2">
        @foreach ($sides as [$title, $rows, $total])
            <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                <h2 class="border-b border-line px-4 py-3 text-sm font-semibold text-fg sm:px-5">{{ $title }}</h2>
                @include('workspace._rows', ['rows' => $rows])
                <div class="flex items-baseline justify-between gap-4 border-t border-line bg-subtle/60 px-4 py-3 sm:px-5">
                    <span
                        class="text-sm font-medium text-fg">{{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'A month, before VAT' : 'A month' }}</span>
                    <span class="font-mono text-lg font-medium text-fg">{{ $total }}</span>
                </div>
            </section>
        @endforeach
    </div>
    <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">What has to be true first</h2>
    <ol class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
        @foreach ($steps as $step)
            <li class="flex items-start gap-3 px-4 py-3 sm:px-5" data-move-step="{{ $step['key'] }}">
                <span
                    class="mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border border-line-strong font-mono text-xs text-fg">{{ $loop->iteration }}</span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-fg">{{ $step['title'] }}</p>
                    <p class="text-sm text-fg-muted">{{ $step['detail'] }}</p>
                </div>
                <x-lifna::badge :tone="$step['done'] ? 'success' : 'warning'">{{ $step['done'] ? 'Done' : 'To do' }}</x-lifna::badge>
            </li>
        @endforeach
    </ol>
    <div class="mt-6 space-y-6">
        @if (!$agreed && $workspace)
            <form method="POST" action="{{ route('admin.older-plans.agree', $user) }}" class="flex flex-wrap items-end gap-3">
                <div class="w-full sm:w-96">
                    <x-lifna::label for="how">How and when they agreed</x-lifna::label>
                    <x-lifna::input id="how" name="how" required maxlength="160" placeholder="Email on 4 January" :value="old('how')"
                        :error="$errors->get('how')" />
                </div>
                <x-lifna::button variant="secondary">Record agreement</x-lifna::button>
                @csrf
            </form>
        @endif
        @unless ($opened)
            <form method="POST" action="{{ route('admin.older-plans.open', $user) }}" class="flex flex-wrap items-center gap-3">
                <x-lifna::button :disabled="!$ready || !$switchedOn">Open the move</x-lifna::button>
                <p class="max-w-xl text-sm text-fg-muted">
                    {{ $switchedOn ? ($ready ? 'Lets them start the new plan themselves. When they do, their per-site plan ends at the end of the time they have paid for.' : 'Available once everything above is done.') : 'Moves are switched off on this install.' }}
                </p>
                @csrf
            </form>
        @endunless
    </div>
</x-app-layout>
