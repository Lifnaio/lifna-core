@php
    use App\Services\Billing\Money;
    $chargesVat = app(\App\Services\Billing\PlanCatalogue::class)->chargesVat();
@endphp
@foreach ($choices as $choice)
    @php
        $workspace = $choice['workspace'];
        $kind = $workspace->team_id === null ? 'Your personal workspace' : 'Team';
        $cost =
            $choice['pence'] === null
                ? ($server->costIsPassedThrough()
                    ? null
                    : 'its provider bills it, not Lifna')
                : 'about ' . Money::full($choice['pence']) . ' a month' . ($chargesVat ? ' before VAT' : '');
    @endphp
    @if ($choice['refusal'] === null)
        <x-lifna::choice-card name="to" :value="(string) $workspace->id" :label="$workspace->name()" :description="implode(' · ', array_filter([$kind, $cost]))" :checked="old('to') === (string) $workspace->id"
            data-transfer-choice="{{ $workspace->id }}" />
    @else
        <div class="rounded-control border border-line bg-subtle px-3 py-2.5" data-transfer-refused="{{ $workspace->id }}">
            <p class="text-sm font-medium text-fg">{{ $workspace->name() }}</p>
            <p class="mt-0.5 text-xs text-fg-muted">{{ $choice['refusal'] }}</p>
        </div>
    @endif
@endforeach
