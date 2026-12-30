{{-- The name, address and tax number printed on invoices. --}}
@php
    use App\Services\Billing\Workspaces\BillingCountries;
    $country = old('country', $details?->country ?: 'GB');
@endphp
@if ($detailsFailed)
    <x-lifna::alert tone="warning">We could not load your billing details from Stripe just now. Refresh the page to try again.</x-lifna::alert>
@elseif ($details)
    <section class="rounded-card border border-line bg-surface shadow-surface" aria-labelledby="details-h">
        <div class="border-b border-line p-4 sm:px-5">
            <h2 id="details-h" class="text-sm font-semibold text-fg">Billing details</h2>
            <p class="text-sm text-fg-muted">Shown on your invoices from the next one.</p>
        </div>
        <form method="POST" action="{{ route('workspace.billing.details') }}">
            @csrf
            @method('PUT')
            <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
                <div>
                    <x-lifna::label for="billing_name">Company or name</x-lifna::label>
                    <x-lifna::input id="billing_name" name="billing_name" :value="old('billing_name', $details->name)" required maxlength="150" autocomplete="organization"
                        :error="$errors->get('billing_name')" />
                </div>
                <div>
                    <x-lifna::label for="billing_email">Invoice email</x-lifna::label>
                    <x-lifna::input id="billing_email" name="billing_email" type="email" :value="old('billing_email', $details->email)" required autocomplete="email" :error="$errors->get('billing_email')" />
                </div>
                <div>
                    <x-lifna::label for="line1">Address</x-lifna::label>
                    <x-lifna::input id="line1" name="line1" :value="old('line1', $details->line1)" required autocomplete="address-line1" :error="$errors->get('line1')" />
                </div>
                <div>
                    <x-lifna::label for="line2" :optional="true">Address line 2</x-lifna::label>
                    <x-lifna::input id="line2" name="line2" :value="old('line2', $details->line2)" autocomplete="address-line2" :error="$errors->get('line2')" />
                </div>
                <div>
                    <x-lifna::label for="city">Town or city</x-lifna::label>
                    <x-lifna::input id="city" name="city" :value="old('city', $details->city)" required autocomplete="address-level2" :error="$errors->get('city')" />
                </div>
                <div>
                    <x-lifna::label for="state" :optional="true">County or state</x-lifna::label>
                    <x-lifna::input id="state" name="state" :value="old('state', $details->state)" autocomplete="address-level1" :error="$errors->get('state')" />
                </div>
                <div>
                    <x-lifna::label for="postal_code">Postcode</x-lifna::label>
                    <x-lifna::input id="postal_code" name="postal_code" :value="old('postal_code', $details->postalCode)" autocomplete="postal-code" :error="$errors->get('postal_code')" />
                </div>
                <div>
                    <x-lifna::label for="country">Country</x-lifna::label>
                    <x-lifna::select id="country" name="country" required autocomplete="country" :error="$errors->get('country')">
                        @foreach (BillingCountries::NAMES as $code => $name)
                            <option value="{{ $code }}" @selected($country === $code)>{{ $name }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                <div class="sm:col-span-2">
                    <x-lifna::label for="tax_number" :optional="true">VAT or tax number</x-lifna::label>
                    <x-lifna::input id="tax_number" name="tax_number" :value="old('tax_number', $details->taxNumber)" maxlength="40" autocomplete="off"
                        hint="Leave empty if you don’t have one." :error="$errors->get('tax_number')" />
                </div>
            </div>
            <div class="flex justify-end border-t border-line px-4 py-3 sm:px-5"><x-lifna::button>Save billing details</x-lifna::button></div>
        </form>
    </section>
@endif
