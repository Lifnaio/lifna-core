<x-app-layout title="Terms">
    <x-page-header :title="$returning ? 'Our terms have changed' : 'Agree to the terms'" :subtitle="$returning
        ? ($deadline === null || $deadline->isFuture()
            ? ($deadline === null ? 'Please read and agree to them.' : 'Please agree by ' . $deadline->format('j M Y') . '.') .
                ' Your sites keep running either way.'
            : 'Agree to make changes in Lifna again. Your sites are still running.')
        : 'This is the last step before you can use Lifna.'" />

    <div class="max-w-2xl space-y-4">
        <x-card title="Who does what">
            <div class="grid gap-6 text-sm sm:grid-cols-2">
                @foreach (['Lifna' => ['Sets up your servers', 'Deploys your code', 'Backs up live sites every night', 'Checks for security updates'], 'You' => ['Your code and content', 'What goes live, and when', 'Who has access', 'Your domain, and a copy of anything you can’t lose']] as $who => $items)
                    <div>
                        <h3 class="font-medium text-fg">{{ $who }}</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-4 text-fg-muted">
                            @foreach ($items as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
            <p class="mt-4 text-sm"><x-lifna::link :href="route('marketing.responsibilities')" :external="true">See the full list</x-lifna::link></p>
        </x-card>

        <x-card title="Service levels">
            <dl class="divide-y divide-line text-sm">
                @foreach ($levels as $level)
                    <div class="grid gap-1 py-2 sm:grid-cols-[11rem_1fr] sm:gap-4">
                        <dt class="font-medium text-fg">{{ $level['title'] }}</dt>
                        <dd class="text-fg-muted">{{ $level['promise'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-card>

        <form method="POST" action="{{ route('terms.accept') }}" class="space-y-4">
            @csrf
            <input type="hidden" name="version" value="{{ $version }}">
            <label class="flex items-start gap-2.5 text-sm text-fg">
                <input type="checkbox" name="terms_accepted" value="1" required
                    class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                <span>I agree to the <x-lifna::link :href="route('terms')" :external="true">terms</x-lifna::link> and the <x-lifna::link :href="route('dpa')"
                        :external="true">data processing agreement</x-lifna::link>, and have read the <x-lifna::link :href="route('privacy')"
                        :external="true">privacy
                        policy</x-lifna::link>.</span>
            </label>
            <x-button>Agree and continue</x-button>
        </form>

        @if ($returning)
            <div class="text-sm text-fg-muted">
                <p>If you don’t want to agree, you can still:</p>
                <ul class="mt-1 list-disc space-y-1 pl-4">
                    <li><x-lifna::link :href="route('sites.index')">Export your sites</x-lifna::link></li>
                    <li><x-lifna::link :href="route('workspace.billing')">Cancel what you pay for</x-lifna::link></li>
                    <li><x-lifna::link :href="route('account.show')">Close your account</x-lifna::link></li>
                    <li><x-lifna::link :href="route('support.create')">Ask us a question</x-lifna::link></li>
                </ul>
            </div>
        @else
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <x-button variant="secondary">Sign out</x-button>
            </form>
        @endif
    </div>
</x-app-layout>
