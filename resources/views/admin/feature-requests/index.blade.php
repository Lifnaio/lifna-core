<x-app-layout title="Feature requests">
    <x-page-header title="Feature requests" subtitle="What members asked for. Their words stay here until you write a public issue yourself.">
        <x-slot:actions>
            <x-button :href="route('feature-requests.index')" variant="secondary" icon="lucide:list-ordered">See the votes</x-button>
            <x-button :href="$backlog->newIssueUrl()" target="_blank" rel="noopener" icon="lucide:external-link">Write an issue</x-button>
        </x-slot:actions>
    </x-page-header>

    <section aria-labelledby="waiting-heading">
        <h2 id="waiting-heading" class="mb-3 text-sm font-semibold text-fg">Waiting for you</h2>
        @if ($waiting->isEmpty())
            <x-card>
                <x-empty-state icon="lucide:inbox" title="Nothing here" description="No request is waiting for a decision." />
            </x-card>
        @else
            <p class="mb-3 max-w-2xl text-sm text-fg-muted">Issues are public. Leave out names, sites and security details, then enter the issue's number here.
                The
                member's vote is added for them, and they see your reply on their page.</p>
            <ul class="space-y-4" data-waiting-requests>
                @foreach ($waiting as $item)
                    @php($failed = (int) old('request') === $item->id)
                    <li class="rounded-card border border-line bg-surface p-4">
                        <h3 class="font-medium text-fg">{{ $item->title }}</h3>
                        <p class="mt-0.5 text-xs text-fg-muted">{{ $item->user->email ?? 'Deleted account' }} · {{ $item->created_at->diffForHumans() }}</p>
                        <p class="mt-3 whitespace-pre-line text-sm text-fg">{{ $item->details }}</p>
                        <form method="POST" action="{{ route('admin.feature-requests.review', $item) }}" class="mt-4 space-y-3 border-t border-line pt-4">
                            <input type="hidden" name="request" value="{{ $item->id }}">
                            <div class="grid gap-3 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                <div>
                                    <x-lifna::label for="issue-{{ $item->id }}">Issue number</x-lifna::label>
                                    <x-lifna::input id="issue-{{ $item->id }}" name="issue_number" inputmode="numeric" :value="$failed ? old('issue_number') : null"
                                        :error="$failed ? $errors->get('issue_number') : []" />
                                </div>
                                <div>
                                    <x-lifna::label for="reply-{{ $item->id }}" :optional="true">Reply to the member</x-lifna::label>
                                    <x-lifna::input id="reply-{{ $item->id }}" name="reply" maxlength="1000" :value="$failed ? old('reply') : null" :error="$failed ? $errors->get('reply') : []" />
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <x-button type="submit" name="decision" value="list" icon="lucide:link">Link to issue</x-button>
                                <x-button type="submit" name="decision" value="decline" variant="secondary">Not planned</x-button>
                            </div>
                            @csrf
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($reviewed->isNotEmpty())
        <section aria-labelledby="reviewed-heading" class="mt-8">
            <h2 id="reviewed-heading" class="mb-3 text-sm font-semibold text-fg">Reviewed</h2>
            <x-lifna::table caption="Reviewed feature requests">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Request</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">From</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Decision</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Reviewed</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($reviewed as $item)
                        @php([$label, $tone] = $item->statusBadge())
                        <tr>
                            <td data-primary class="px-4 py-3 font-medium text-fg">{{ $item->title }}</td>
                            <td data-label="From" class="px-4 py-3 text-fg-muted">{{ $item->user->email ?? 'Deleted account' }}</td>
                            <td data-label="Decision" class="px-4 py-3">
                                <x-badge :tone="$tone">{{ $label }}</x-badge>
                                @if ($item->issue_number)
                                    <x-lifna::link :href="$backlog->issueUrl($item->issue_number)" target="_blank" rel="noopener">#{{ $item->issue_number }}</x-lifna::link>
                                @endif
                            </td>
                            <td data-label="Reviewed" class="px-4 py-3 text-fg-muted">{{ $item->reviewed_at?->diffForHumans() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
            <div class="mt-4">{{ $reviewed->links() }}</div>
        </section>
    @endif
</x-app-layout>
