@php
    $canManage = auth()->user()?->can('manageSupportAccess', $site) ?? false;
    $active = $grant !== null;
    $time = fn($at): string => $at->format('j M Y, H:i') . ' ' . $at->format('T');
@endphp
<x-app-layout :title="$site->name . ' support access'" :currentSite="$site">
    <x-page-header title="Support access" subtitle="Lifna can't open this site from the dashboard unless you allow it here." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Support access'],
    ]" />

    <div class="space-y-6">
        <x-card :level="2" title="Lifna support" data-support-access="{{ $active ? 'on' : 'off' }}">
            <x-slot:actions>
                <x-badge :tone="$active ? 'warning' : 'neutral'" :icon="$active ? 'lucide:lock-open' : 'lucide:lock'">{{ $active ? 'Allowed' : 'Not allowed' }}</x-badge>
            </x-slot:actions>

            @if ($active)
                <p class="text-sm text-fg">Lifna support can open this site until <strong class="font-medium">{{ $time($grant->expires_at) }}</strong>.</p>
                <p class="mt-1 text-sm text-fg-muted">They can see and change what you can, including the database, files, logs and variables. They can't delete
                    the
                    site, move it to another team or extend their own access.</p>
                @if ($canManage)
                    <form method="POST" action="{{ route('sites.support-access.destroy', $site->slug) }}" class="mt-4">
                        @csrf
                        @method('DELETE')
                        <x-button type="submit" variant="secondary" icon="lucide:lock">End access now</x-button>
                    </form>
                    <p class="mt-3 text-xs text-fg-muted">Ending access can't take back a file that was already downloaded, or sign someone out of your Drupal
                        site if they
                        used an admin sign-in link.</p>
                @endif
            @elseif ($canManage)
                <p class="text-sm text-fg-muted">If you've asked for help, you can let Lifna support open this site for a while. They can then see and change
                    what you can,
                    including the database, files, logs and variables. They can't delete the site or move it to another team.</p>
                <form method="POST" action="{{ route('sites.support-access.store', $site->slug) }}" class="mt-4 max-w-lg space-y-4">
                    @csrf
                    <div>
                        <x-lifna::label for="hours">Allow access for</x-lifna::label>
                        <x-lifna::select id="hours" name="hours" class="!w-auto" :error="$errors->get('hours')">
                            @foreach (\App\Services\SupportAccess::DURATIONS as $hours => $label)
                                <option value="{{ $hours }}" @selected((int) old('hours', 24) === $hours)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <div>
                        <x-lifna::label for="note" :optional="true">What should they look at?</x-lifna::label>
                        <x-lifna::input id="note" name="note" :value="old('note')" maxlength="500" :error="$errors->get('note')" />
                    </div>
                    <x-button type="submit" icon="lucide:lock-open">Allow access</x-button>
                </form>
                <p class="mt-4 text-xs text-fg-muted">This doesn't send a message. <x-lifna::link :href="route('support.create', ['site_id' => $site->id])">Contact support</x-lifna::link> to
                    say what you need.</p>
            @else
                <p class="text-sm text-fg-muted">Ask someone who can change this site if Lifna support needs to open it.</p>
            @endif
        </x-card>

        <section aria-labelledby="opened-heading">
            <h2 id="opened-heading" class="mb-3 text-sm font-semibold text-fg">What Lifna opened</h2>
            @if ($events->isEmpty())
                <x-card>
                    <p class="text-sm text-fg-muted">Lifna support hasn't opened this site.</p>
                </x-card>
            @else
                <x-lifna::table caption="What Lifna support opened or changed" data-support-access-log>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">What</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Type</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Who</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($events as $event)
                            <tr>
                                <td data-primary class="px-4 py-3 font-medium text-fg [overflow-wrap:anywhere]">{{ $event->description }}</td>
                                <td data-label="Type" class="px-4 py-3">
                                    <span><x-badge :tone="$event->is_change ? 'warning' : 'neutral'">{{ $event->is_change ? 'Action' : 'Viewed' }}</x-badge>
                                        @if ($event->times > 1)
                                            <span class="text-xs text-fg-muted">{{ $event->times }} times</span>
                                        @endif
                                    </span>
                                </td>
                                <td data-label="Who" class="px-4 py-3">{{ $event->user?->name ?? 'Former administrator' }}, Lifna</td>
                                <td data-label="When" class="px-4 py-3 text-fg-muted">{{ $time($event->created_at) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
                <div class="mt-4">{{ $events->links() }}</div>
            @endif
            <p class="mt-3 text-xs text-fg-muted">This lists what Lifna's administrators open and do through Lifna. Work on the servers themselves, such as
                repairs, is not listed.</p>
        </section>

        @if ($grants->isNotEmpty())
            <section aria-labelledby="allowed-heading">
                <h2 id="allowed-heading" class="mb-3 text-sm font-semibold text-fg">When access was allowed</h2>
                <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm">
                    @foreach ($grants as $past)
                        <li class="px-4 py-3">
                            <p class="text-fg">{{ $time($past->created_at) }} to {{ $time($past->ended_at ?? $past->expires_at) }}</p>
                            <p class="mt-0.5 text-xs text-fg-muted">Allowed by
                                {{ $past->grantedBy?->name ?? 'a deleted account' }}{{ $past->ended_at ? ', ended early by ' . ($past->endedBy?->name ?? 'a deleted account') : '' }}
                            </p>
                            @if ($past->note)
                                <p class="mt-0.5 text-xs text-fg-muted">{{ $past->note }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-app-layout>
