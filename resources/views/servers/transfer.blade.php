@php
    $siteCount = $sites->count();
    $from = $server->workspace?->name();
    $whatMoves =
        $siteCount === 0
            ? 'It has no sites on it.'
            : 'The ' .
                ($siteCount === 1 ? 'site' : $siteCount . ' sites') .
                ' on it ' .
                ($siteCount === 1 ? 'moves' : 'move') .
                ' too, with ' .
                ($siteCount === 1 ? 'its' : 'their') .
                ' environments, variables, domains and backups.';
@endphp
<x-app-layout :title="'Move ' . $server->name">
    <div class="mx-auto max-w-3xl" data-server-transfer>
        <x-lifna::page-header :title="'Move ' . $server->name" :subtitle="'Now in ' . $from . '. ' . $whatMoves . ' Nothing on the server changes, so sites stay online.'" :breadcrumbs="[
            ['label' => 'Servers', 'url' => route('servers.index')],
            ['label' => $server->name, 'url' => route('servers.show', $server)],
            ['label' => 'Move'],
        ]" />

        @if (session('demo_offer_link'))
            <x-lifna::alert tone="info" class="mb-6" title="This demo sends no email">
                Sign in as the new owner, then open <x-lifna::link :href="session('demo_offer_link')">the link they would get</x-lifna::link>
            </x-lifna::alert>
        @endif

        @if ($offer)
            <x-lifna::alert tone="neutral" class="mb-6" :title="'Offered to ' . $offer->recipient_email" data-open-offer>
                It stays with you until they accept. The link works until {{ $offer->expires_at->format('j F') }}.
                <x-slot:actions>
                    <form method="POST" action="{{ route('servers.transfer.destroy', $server) }}">
                        <x-lifna::button size="sm" variant="secondary">Cancel the offer</x-lifna::button>
                        @method('DELETE')
                        @csrf
                    </form>
                </x-slot:actions>
            </x-lifna::alert>
        @endif

        @if ($refusal)
            <x-lifna::alert tone="warning" :live="false" title="It can’t move yet">{{ $refusal }}</x-lifna::alert>
        @else
            <form method="POST" action="{{ route('servers.transfer.store', $server) }}" class="space-y-6">
                <fieldset>
                    <legend class="mb-3 text-sm font-semibold text-fg">Where should it go?</legend>
                    <div class="space-y-2">
                        @include('servers._transfer_choices')
                        <x-lifna::choice-card name="to" value="person" label="Someone else" description="They get an email, and it moves once they accept."
                            :checked="old('to') === 'person'" />
                    </div>
                    @error('to')
                        <x-lifna::field-error id="to-error" :messages="[$message]" />
                    @enderror
                    <div class="mt-4 hidden [fieldset:has(input[value=person]:checked)_&]:block">
                        <x-lifna::label for="transfer-email">Email of the new owner</x-lifna::label>
                        <x-lifna::input id="transfer-email" name="email" type="email" maxlength="255" autocomplete="off" :value="old('email')"
                            :error="$errors->get('email')" />
                    </div>
                </fieldset>

                <section class="rounded-card border border-line bg-surface p-5 shadow-surface" aria-labelledby="transfer-effects">
                    <h2 id="transfer-effects" class="text-sm font-semibold text-fg">What changes</h2>
                    <ul class="mt-3 list-disc space-y-2 pl-4 text-sm text-fg-muted">
                        <li>People in the new workspace can open the server and its sites, including their variables and secrets. People who are only in
                            {{ $from }} no longer can.</li>
                        <li>Billing for the server moves on the day it moves. Days before that stay on the present bill.</li>
                        <li>If it goes to someone else, sites connected to GitHub through your own account need the new owner to connect theirs before the next
                            deploy.</li>
                        @if ($hasPlannedSizes)
                            <li>If it goes to someone else, bigger sizes planned for later are cancelled.</li>
                        @endif
                        @if ($server->provider === 'manual')
                            <li>Lifna doesn’t change who can sign in to the machine, or who pays its provider. Hand those over yourself.</li>
                        @endif
                    </ul>
                    @if ($siteCount > 0)
                        <h3 class="mt-5 text-sm font-semibold text-fg">Sites that move</h3>
                        <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-fg-muted" data-transfer-sites>
                            @foreach ($sites as $site)
                                <li>{{ $site->name }}</li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <div class="flex flex-wrap gap-3">
                    <x-lifna::button>
                        <span class="[form:has(input[value=person]:checked)_&]:hidden">Move server</span>
                        <span class="hidden [form:has(input[value=person]:checked)_&]:inline">Send offer</span>
                    </x-lifna::button>
                    <x-lifna::button variant="secondary" :href="route('servers.show', $server)">Cancel</x-lifna::button>
                </div>
                @csrf
            </form>
        @endif
    </div>
</x-app-layout>
