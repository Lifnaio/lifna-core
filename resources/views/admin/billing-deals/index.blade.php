@php
    $th = 'px-5 py-2 text-left text-xs text-fg-muted';
    $kindTone = fn(\App\Models\BillingDeal $deal): string => $deal->isFree() ? 'success' : 'purple';
    $targetIcon = fn(\App\Models\BillingDeal $deal): string => match ($deal->targetType()) {
        'site' => 'lucide:globe',
        'team' => 'lucide:users',
        default => 'lucide:user',
    };
    $targetType = old('target_type', $prefill['target_type']);
    $kind = old('kind', $prefill['kind']);
    $duration = old('duration', 'forever');
@endphp
<x-app-layout title="Billing deals (Admin)">
    <x-page-header title="Billing deals"
        subtitle="Give a customer, a team or a single site a free plan, a discount or a fixed price on the Live plan. The most specific deal wins: a site's own deal beats its team's, which beats its owner's." />
    @include('admin.partials.tabs', ['group' => 'billing'])

    <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,24rem)_minmax(0,1fr)]">
        <x-card title="Give a deal" subtitle="Replaces any deal the same customer, team or site already has.">
            <form method="POST" action="{{ route('admin.billing-deals.store') }}" class="space-y-4" data-deal-form>
                @csrf
                <fieldset class="min-w-0">
                    <legend class="text-sm font-medium text-fg-muted">Who gets it</legend>
                    <div class="mt-2 grid grid-cols-3 gap-2">
                        @foreach (['customer' => ['lucide:user', 'Customer'], 'team' => ['lucide:users', 'Team'], 'site' => ['lucide:globe', 'Site']] as $value => [$icon, $label])
                            <label
                                class="flex cursor-pointer items-center justify-center gap-1.5 rounded-control border border-line px-3 py-2 text-sm font-medium text-fg-muted hover:border-line-control has-[:checked]:border-accent has-[:checked]:bg-accent-soft has-[:checked]:text-accent-fg">
                                <input type="radio" name="target_type" value="{{ $value }}" @checked($targetType === $value) data-deal-type
                                    class="sr-only">
                                <iconify-icon icon="{{ $icon }}"></iconify-icon> {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <div>
                    <x-label for="deal-target">
                        <span data-deal-field="customer">Customer email</span>
                        <span data-deal-field="team">Team slug</span>
                        <span data-deal-field="site">Site slug</span>
                    </x-label>
                    <x-input id="deal-target" name="target" :value="old('target', $prefill['target'])" required autocomplete="off" list="deal-{{ $targetType }}s" data-deal-target
                        :invalid="$errors->has('target')" />
                    <x-field-error :messages="$errors->get('target')" />
                    <datalist id="deal-customers">
                        @foreach ($customers as $email)
                            <option value="{{ $email }}"></option>
                        @endforeach
                    </datalist>
                    <datalist id="deal-teams">
                        @foreach ($teams as $slug)
                            <option value="{{ $slug }}"></option>
                        @endforeach
                    </datalist>
                    <datalist id="deal-sites">
                        @foreach ($sites as $slug)
                            <option value="{{ $slug }}"></option>
                        @endforeach
                    </datalist>
                </div>

                <fieldset class="min-w-0">
                    <legend class="text-sm font-medium text-fg-muted">Deal</legend>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        @foreach (['free' => 'Free plan', 'percent' => '% off', 'fixed' => '£ off', 'price' => 'Fixed price'] as $value => $label)
                            <label
                                class="flex cursor-pointer items-center justify-center gap-1.5 rounded-control border border-line px-3 py-2 text-sm font-medium text-fg-muted hover:border-line-control has-[:checked]:border-accent has-[:checked]:bg-accent-soft has-[:checked]:text-accent-fg">
                                <input type="radio" name="kind" value="{{ $value }}" @checked($kind === $value) data-deal-kind class="sr-only">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-fg-muted" data-deal-field="free">No Live plan charge and no add-on or overage charges for the sites it covers.
                    </p>
                    <div class="mt-2" data-deal-field="percent">
                        <x-label for="deal-percent">Percent off each site's Live plan</x-label>
                        <div class="relative">
                            <x-input id="deal-percent" name="percent_off" type="number" step="0.01" min="0.01" max="99.99" :value="old('percent_off')"
                                class="pr-8" :invalid="$errors->has('percent_off')" />
                            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-fg-subtle">%</span>
                        </div>
                        <x-field-error :messages="$errors->get('percent_off')" />
                    </div>
                    <div class="mt-2" data-deal-field="fixed">
                        <x-label for="deal-amount">Amount off each site, per month</x-label>
                        <div class="relative">
                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-fg-subtle">£</span>
                            <x-input id="deal-amount" name="amount_off" type="number" step="0.01" min="0.01" :value="old('amount_off')" class="pl-7"
                                :invalid="$errors->has('amount_off')" />
                        </div>
                        <p class="mt-1 text-xs text-fg-muted">Never takes a site below £0.</p>
                        <x-field-error :messages="$errors->get('amount_off')" />
                    </div>
                    <div class="mt-2" data-deal-field="price">
                        <x-label for="deal-price">Price for each site, per month</x-label>
                        <div class="relative">
                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-fg-subtle">£</span>
                            <x-input id="deal-price" name="price" type="number" step="0.01" min="0.01" :value="old('price')" class="pl-7"
                                :invalid="$errors->has('price')" />
                        </div>
                        <p class="mt-1 text-xs text-fg-muted">Replaces the standard £{{ number_format(config()->integer('lifna.base_price_pence') / 100, 2) }},
                            and stays the same if that goes up.</p>
                        <x-field-error :messages="$errors->get('price')" />
                    </div>
                    <p class="mt-2 text-xs text-fg-muted">Discounts and fixed prices change the per-site Live plan only, not server bills, add-ons or overage. A
                        site
                        that isn't paying yet gets its deal when its Live plan starts.</p>
                </fieldset>

                <div>
                    <x-label for="deal-duration">How long</x-label>
                    <x-lifna::select id="deal-duration" name="duration" data-deal-duration>
                        <option value="forever" @selected($duration === 'forever')>No end date</option>
                        <option value="months" @selected($duration === 'months')>For a number of months</option>
                        <option value="until" @selected($duration === 'until')>Until a date</option>
                    </x-lifna::select>
                    <div class="mt-2" data-deal-field="months">
                        <x-input name="months" type="number" min="1" max="60" placeholder="Months" :value="old('months')" aria-label="Months"
                            :invalid="$errors->has('months')" />
                        <x-field-error :messages="$errors->get('months')" />
                    </div>
                    <div class="mt-2" data-deal-field="until">
                        <x-input name="until" type="date" :value="old('until')" aria-label="End date" :invalid="$errors->has('until')" />
                        <x-field-error :messages="$errors->get('until')" />
                    </div>
                </div>

                <div>
                    <x-label for="deal-reason">Reason</x-label>
                    <x-lifna::textarea id="deal-reason" name="reason" rows="2" required maxlength="500"
                        placeholder="e.g. Charity, launch partner, goodwill after outage">{{ old('reason') }}</x-lifna::textarea>
                    <p class="mt-1 text-xs text-fg-muted">Kept in the history below. Customers don't see it.</p>
                    <x-field-error :messages="$errors->get('reason')" />
                </div>

                <x-button type="submit" icon="lucide:check" class="w-full justify-center">Give deal</x-button>
            </form>
        </x-card>

        <div class="space-y-5">
            <x-card title="Active deals" subtitle="Agency volume discounts approved under Discount applications also apply to agency sites." padding="p-0"
                data-active-deals>
                @if ($active->isEmpty())
                    <x-empty-state icon="lucide:badge-percent" title="No deals yet" description="Free plans and discounts you give show here." />
                @else
                    <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
                        <table class="min-w-full divide-y divide-line text-sm">
                            <thead class="bg-subtle">
                                <tr>
                                    <th class="{{ $th }}">For</th>
                                    <th class="{{ $th }}">Deal</th>
                                    <th class="{{ $th }}">Ends</th>
                                    <th class="{{ $th }}">Given by</th>
                                    <th class="{{ $th }}"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($active as $deal)
                                    <tr class="align-top" data-deal="{{ $deal->id }}">
                                        <td class="px-5 py-3">
                                            <p class="flex items-center gap-1.5 font-semibold text-fg">
                                                <iconify-icon icon="{{ $targetIcon($deal) }}" class="text-fg-subtle"></iconify-icon>
                                                {{ $deal->targetName() }}
                                            </p>
                                            <p class="mt-0.5 text-xs capitalize text-fg-muted">{{ $deal->targetType() }}</p>
                                        </td>
                                        <td class="px-5 py-3">
                                            <x-badge :tone="$kindTone($deal)">{{ $deal->label() }}</x-badge>
                                            <p class="mt-1 max-w-xs text-xs text-fg-muted">{{ $deal->reason }}</p>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-3 text-fg-muted">{{ $deal->ends_at?->format('j M Y') ?? 'No end date' }}</td>
                                        <td class="whitespace-nowrap px-5 py-3 text-xs text-fg-muted">
                                            <p>{{ $deal->createdBy?->name ?? 'Lifna' }}</p>
                                            <p>{{ $deal->created_at->format('j M Y') }}</p>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-3 text-right">
                                            <form method="POST" action="{{ route('admin.billing-deals.end', $deal) }}">
                                                @csrf
                                                <x-button size="sm" variant="secondary" icon="lucide:circle-stop">End now</x-button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>

            <x-card title="History" subtitle="Every deal that has ended, and who ended it." padding="p-0" data-deal-history>
                @if ($history->isEmpty())
                    <x-empty-state icon="lucide:history" title="Nothing has ended yet" description="Ended and expired deals stay here as a record." />
                @else
                    <ul class="divide-y divide-line text-sm">
                        @foreach ($history as $deal)
                            <li class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3">
                                <iconify-icon icon="{{ $targetIcon($deal) }}" class="text-fg-subtle"></iconify-icon>
                                <span class="font-medium text-fg">{{ $deal->targetName() }}</span>
                                <x-badge tone="neutral">{{ $deal->label() }}</x-badge>
                                <span class="text-xs text-fg-muted">
                                    {{ $deal->created_at->format('j M Y') }} to {{ ($deal->ended_at ?? $deal->ends_at)?->format('j M Y') }} ·
                                    given by {{ $deal->createdBy?->name ?? 'Lifna' }} ·
                                    {{ $deal->endedBy ? 'ended by ' . $deal->endedBy->name : 'expired' }}
                                </span>
                                <span class="w-full text-xs text-fg-subtle">{{ $deal->reason }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="px-5 py-3">{{ $history->links() }}</div>
                @endif
            </x-card>
        </div>
    </div>

    @vite('resources/js/billing-deal-form.js')
</x-app-layout>
