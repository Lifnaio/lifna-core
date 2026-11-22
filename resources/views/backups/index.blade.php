@if (request()->boolean('modal'))
    @include('backups._content', compact('site', 'env', 'backups'))
@else
    <x-app-layout :title="$env->name . ' — Backups'" :currentSite="$site">
        <div class="max-w-4xl mx-auto space-y-6">
            <div class="flex items-center gap-3 text-sm text-gray-500">
                <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-gray-900">{{ $env->name }}</a>
                <span>›</span>
                <span>Backups</span>
            </div>

            <h1 class="text-2xl font-bold text-gray-900">Backups — {{ $env->name }}</h1>

            @include('backups._content', compact('site', 'env', 'backups'))
        </div>
    </x-app-layout>
@endif
