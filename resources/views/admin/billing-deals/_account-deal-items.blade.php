<x-lifna::dropdown-item :href="route('admin.billing-deals', ['target_type' => $type, 'target' => $target])"
    icon="lucide:badge-percent">{{ $deal ? 'Change free billing or discount…' : 'Give free billing or a discount…' }}</x-lifna::dropdown-item>
@if ($deal)
    <x-lifna::dropdown-item icon="lucide:circle-stop" onclick="openConfirmModal('end-deal-{{ $deal->id }}')">End
        {{ $deal->isFree() ? 'free billing' : 'discount' }}…</x-lifna::dropdown-item>
@endif
