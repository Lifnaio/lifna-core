@if (request()->boolean('modal'))
    @include('environments.partials.env-vars-content', compact('site', 'env', 'envVars', 'resolvedVars', 'editKey'))
@else
    <x-app-layout :title="$env->name . ' — Environment variables'" :currentSite="$site">
        <div class="max-w-3xl mx-auto space-y-6">
            <div class="flex items-center gap-3 text-sm text-gray-500">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-gray-900">{{ $env->name }}</a>
                <span>›</span>
                <span>Environment variables</span>
            </div>

            <h1 class="text-2xl font-bold text-gray-900">Environment variables</h1>

            @include('environments.partials.env-vars-content', compact('site', 'env', 'envVars', 'resolvedVars', 'editKey'))
        </div>
    </x-app-layout>
@endif
