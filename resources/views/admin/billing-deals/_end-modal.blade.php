@if ($deal)
    <x-confirm-modal id="end-deal-{{ $deal->id }}" title="End {{ $deal->label() }} for {{ $name }}?"
        message="Their plan, and any site on an older per-site plan, goes back to the standard price." confirmLabel="End it" confirmTone="warning"
        :action="route('admin.billing-deals.end', $deal)" />
@endif
