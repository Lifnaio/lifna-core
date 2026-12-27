<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
    @foreach ($categories as $key => $category)
        <x-lifna::card :id="$key" class="scroll-mt-24" data-help-category="{{ $key }}">
            <h3 class="flex items-center gap-2 font-semibold text-fg">
                <iconify-icon icon="{{ $category['icon'] }}" class="text-fg-muted" aria-hidden="true"></iconify-icon>
                {{ $category['title'] }}
            </h3>
            <ul class="mt-3 space-y-1.5 text-sm">
                @foreach ($category['articles'] as $slug => $article)
                    <li><x-lifna::link :href="route('docs.guides.show', $slug)">{{ $article['title'] }}</x-lifna::link></li>
                @endforeach
            </ul>
        </x-lifna::card>
    @endforeach
</div>
