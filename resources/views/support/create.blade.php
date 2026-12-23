<x-app-layout title="Contact support">
    <x-page-header title="Contact support" subtitle="Tell us what is happening. A person on the Lifna team reads every message and replies here and by email."
        :breadcrumbs="[['label' => 'Help and support', 'url' => route('support.index')], ['label' => 'Contact support']]" />

    @php
        $selectedType = array_key_exists(old('type', $type), $suggestions) ? old('type', $type) : 'general';
        $suggestedSlugs = collect($suggestions)->flatten()->unique();
    @endphp
    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <form method="POST" action="{{ route('support.store') }}" class="space-y-5 rounded-card border border-line bg-surface p-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-lifna::label for="site_id">Site</x-lifna::label>
                    <x-lifna::select id="site_id" name="site_id" :error="$errors->get('site_id')">
                        <option value="">Not about one site</option>
                        @foreach ($sites as $site)
                            <option value="{{ $site->id }}" @selected(old('site_id', $siteId) == $site->id)>{{ $site->name }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                <div>
                    <x-lifna::label for="type">What is it about?</x-lifna::label>
                    <x-lifna::select id="type" name="type" :error="$errors->get('type')">
                        @foreach (\App\Models\SupportTicket::TYPES as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', $type) === $value)>{{ $label }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
            </div>

            <div id="env-block" @unless (old('site_id', $siteId)) hidden @endunless>
                <x-lifna::label for="environment_id" :optional="true">Environment</x-lifna::label>
                <x-lifna::select id="environment_id" name="environment_id" aria-describedby="env-info" :error="$errors->get('environment_id')">
                    <option value="">The whole site</option>
                    @foreach ($sites as $site)
                        @foreach ($site->environments as $env)
                            <option value="{{ $env->id }}" data-site-id="{{ $site->id }}" data-url="{{ $env->url }}"
                                data-branch="{{ $env->branch }}" @selected(old('environment_id', $envId) == $env->id)>{{ $env->name }} ({{ $env->branch }})</option>
                        @endforeach
                    @endforeach
                </x-lifna::select>
                <p id="env-info" class="mt-1.5 text-xs text-fg-muted"></p>
            </div>

            <div>
                <x-lifna::label for="subject">Subject</x-lifna::label>
                <x-lifna::input id="subject" name="subject" required :value="old('subject', $subject ?? '')" :error="$errors->get('subject')" />
            </div>

            <div>
                <x-lifna::label for="message">What happened?</x-lifna::label>
                <x-lifna::textarea id="message" name="message" rows="6" required :error="$errors->get('message')"
                    hint="Include what you expected and any error you saw. The Lifna team can already see the site's deploys and logs.">{{ old('message') }}</x-lifna::textarea>
            </div>

            <div class="flex justify-end gap-2">
                <x-button :href="route('support.index')" variant="secondary">Cancel</x-button>
                <x-button type="submit" icon="lucide:send">Send to Lifna</x-button>
            </div>
            @csrf
        </form>

        <aside aria-labelledby="suggested-heading" class="space-y-3">
            <h2 id="suggested-heading" class="text-sm font-semibold text-fg">These guides might help</h2>
            <ul class="space-y-3">
                @foreach ($suggestedSlugs as $slug)
                    @php($types = collect($suggestions)->filter(fn($slugs) => in_array($slug, $slugs, true))->keys())
                    <li data-suggested-for="{{ $types->implode(' ') }}" @unless ($types->contains($selectedType)) hidden @endunless>
                        <a href="{{ route('support.help.show', $slug) }}" target="_blank"
                            class="block rounded-card border border-line bg-surface p-3 hover:border-line-strong">
                            <span class="font-medium text-fg">{{ $articles[$slug]['title'] }}</span>
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $articles[$slug]['summary'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <x-lifna::link :href="route('support.index') . '#help'" class="text-sm">Browse all guides</x-lifna::link>
        </aside>
    </div>

    <script>
        (function() {
            const siteSelect = document.getElementById('site_id');
            const envSelect = document.getElementById('environment_id');
            const envBlock = document.getElementById('env-block');
            const envInfo = document.getElementById('env-info');

            function refresh() {
                const siteId = siteSelect.value;
                envBlock.hidden = !siteId;
                Array.from(envSelect.options).forEach(opt => {
                    if (!opt.value) {
                        opt.hidden = false;
                        return;
                    }
                    opt.hidden = opt.dataset.siteId !== siteId;
                });
                if (envSelect.selectedOptions[0]?.hidden) envSelect.value = '';
                showInfo();
            }

            function showInfo() {
                const opt = envSelect.selectedOptions[0];
                if (!opt || !opt.value) {
                    envInfo.textContent = '';
                    return;
                }
                envInfo.textContent = opt.dataset.url + ' · branch ' + opt.dataset.branch;
            }
            const typeSelect = document.getElementById('type');
            typeSelect.addEventListener('change', () => {
                document.querySelectorAll('[data-suggested-for]').forEach(item => {
                    item.hidden = !item.dataset.suggestedFor.split(' ').includes(typeSelect.value);
                });
            });
            siteSelect.addEventListener('change', refresh);
            envSelect.addEventListener('change', showInfo);
            refresh();
        })();
    </script>
</x-app-layout>
