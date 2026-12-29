<x-lifna::dialog id="database-dialog" :title="'Database console: ' . $env->label()" class="h-[min(48rem,calc(100dvh-2rem))] !max-w-5xl">
    @include('environments.partials.db-console-content', compact('site', 'env'))
</x-lifna::dialog>
