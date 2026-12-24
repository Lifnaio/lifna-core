@php
    $ends = $subscription->current_period_ends_at;
    $endsOn = $ends?->format('j M Y') ?? 'the end of this period';
    $stopsOn = $ends?->copy()->addDays($graceDays)->format('j M Y');
    $billed = array_values(array_filter($servers, fn($row) => $row['through_lifna']));
    $lists = [
        [
            'Carries on after ' . $endsOn,
            'lucide:check',
            [
                'Your live websites and their scheduled jobs',
                'Certificates, nightly backups and security checks, for as long as the servers are connected',
                'Deploying when you press Deploy',
                'Downloading backups and exporting your data',
            ],
        ],
        [
            $stopsOn && $graceDays > 0 ? 'Stops ' . $graceDays . ' days later, on ' . $stopsOn : 'Stops when the plan ends',
            'lucide:pause',
            ['Adding servers, websites or environments', 'Deployments that start on their own from a push', 'New preview environments'],
        ],
    ];
@endphp
<x-app-layout title="Cancel subscription">
    <div class="mx-auto max-w-2xl">
        <x-lifna::page-header title="Cancel your subscription?" :subtitle="($plan?->label ?? 'Your plan') . ' stays on until ' . $endsOn . ', and you are not charged again. You can change your mind before then.'" :breadcrumbs="[['label' => 'Subscription', 'url' => route('workspace.subscription')], ['label' => 'Cancel']]" />
        <div class="grid gap-6 sm:grid-cols-2">
            @foreach ($lists as [$title, $icon, $items])
                <section class="rounded-card border border-line bg-surface p-5 shadow-surface">
                    <h2 class="text-sm font-semibold text-fg">{{ $title }}</h2>
                    <ul class="mt-3 space-y-2 text-sm text-fg-muted">
                        @foreach ($items as $item)
                            <li class="flex gap-2"><iconify-icon icon="{{ $icon }}" class="mt-0.5 flex-shrink-0 text-fg-subtle"
                                    aria-hidden="true"></iconify-icon>{{ $item }}</li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
        @if ($billed !== [])
            <x-lifna::alert tone="warning" class="mt-6"
                title="{{ count($billed) === 1 ? $billed[0]['server']->name . ' is' : count($billed) . ' servers are' }} billed through Lifna">
                Cancelling does not delete {{ count($billed) === 1 ? 'it' : 'them' }}, and you keep paying
                {{ \App\Services\Billing\Money::full($lifnaServersPence) }} a
                month{{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? ' before VAT' : '' }} until you delete
                {{ count($billed) === 1 ? 'it' : 'them' }}.</x-lifna::alert>
        @endif
        <p class="mt-4 text-sm text-fg-muted">Lifna does not delete your websites, backups or servers because a subscription ends.</p>
        <form method="POST" action="{{ route('workspace.subscription.cancel.store') }}" class="mt-6 flex flex-wrap gap-3">
            <x-lifna::button variant="danger">Cancel on {{ $endsOn }}</x-lifna::button>
            <x-lifna::button variant="ghost" :href="route('workspace.subscription')">Keep my subscription</x-lifna::button>
            @csrf
        </form>
    </div>
</x-app-layout>
