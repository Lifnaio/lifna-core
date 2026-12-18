@if (request()->boolean('modal'))
    @include('environments.partials.db-console-content', compact('site', 'env'))
@else
    <x-app-layout :title="$env->name . ' — Database console'" :currentSite="$site">
        <div class="max-w-5xl mx-auto space-y-4">
            <div class="flex items-center gap-3 text-sm text-slate-500">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-slate-900">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-slate-900">{{ $env->name }}</a>
                <span>›</span>
                <span>Database console</span>
            </div>

            <div class="flex items-start justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900">Database console</h1>
                    <p class="text-sm text-slate-500 mt-1">
                        Runs SQL against this environment's Drupal database via <code class="bg-slate-100 px-1 rounded">drush sql:cli</code>.
                        Every query is logged in the activity feed.
                    </p>
                </div>
                @if ($env->isProduction())
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-red-100 text-red-800 whitespace-nowrap">
                        <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
                        PRODUCTION
                    </span>
                @endif
            </div>

            @include('environments.partials.tabs', ['current' => 'database'])

            @include('environments.partials.db-console-content', compact('site', 'env'))
        </div>
    </x-app-layout>
@endif
