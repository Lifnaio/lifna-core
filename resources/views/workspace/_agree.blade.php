{{-- One agreement for every plan below: each plan's button submits this form to its own address. --}}
<form id="choose-plan" method="POST" class="mb-4" data-agree-terms>
    @csrf
    <input type="hidden" name="billing" value="{{ $billing->value }}">
    <label class="flex items-start gap-2.5 text-sm text-fg">
        <input type="checkbox" name="terms_accepted" value="1" required
            class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
        <span>I agree to the <x-lifna::link :href="route('terms')" :external="true">terms</x-lifna::link>, including <x-lifna::link :href="route('marketing.responsibilities')"
                :external="true">what Lifna does and what I do</x-lifna::link>.</span>
    </label>
    @error('terms_accepted')
        <p class="mt-1 text-xs font-medium text-danger-fg">{{ $message }}</p>
    @enderror
</form>
