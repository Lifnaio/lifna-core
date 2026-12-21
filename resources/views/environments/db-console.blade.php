{{-- Only the bare console is served here (?modal=1); the page itself is a section of the environment page. --}}
@include('environments.partials.db-console-content', compact('site', 'env'))
