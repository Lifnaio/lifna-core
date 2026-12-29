@props(['action', 'label', 'live' => null, 'keep' => []])
{{-- One row of search and filters. Each choice applies at once. With live (a selector) only that part of the page is replaced, so typing
     keeps its place; without scripts the form still works, with Enter or the Show button. --}}
<form method="GET" action="{{ $action }}" role="search" aria-label="{{ $label }}" data-filter-bar
    @if ($live) data-live="{{ $live }}" @endif {{ $attributes->merge(['class' => 'mb-4 flex flex-wrap items-center gap-2']) }}>
    @foreach (array_filter($keep, 'filled') as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    {{ $slot }}
    <x-lifna::button variant="secondary" size="sm" type="submit" data-filter-fallback>Show</x-lifna::button>
    @isset($end)
        <div class="ml-auto flex items-center gap-2 max-sm:-order-1">{{ $end }}</div>
    @endisset
</form>
@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-filter-bar]').forEach(form => {
            form.querySelectorAll('[data-filter-fallback]').forEach(button => button.hidden = true);
            let timer, request;

            const address = () => {
                const url = new URL(form.action);
                new FormData(form).forEach((value, name) => {
                    const field = form.elements[name];
                    if (value !== '' && value !== field?.dataset?.default) url.searchParams.set(name, value);
                });
                return url;
            };
            const apply = async () => {
                clearTimeout(timer);
                const url = address();
                const region = form.dataset.live && document.querySelector(form.dataset.live);
                if (!region) return window.location.assign(url);
                request?.abort();
                request = new AbortController();
                region.setAttribute('aria-busy', 'true');
                try {
                    const response = await fetch(url, {
                        signal: request.signal,
                        headers: {
                            Accept: 'text/html'
                        }
                    });
                    // A redirect means the session ended, and a failure has its own page to show.
                    if (!response.ok || response.redirected) return window.location.assign(url);
                    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                    region.replaceChildren(...page.querySelector(form.dataset.live).childNodes);
                    history.replaceState(null, '', url);
                    // The layout links carry the search too.
                    const links = form.querySelectorAll('[data-segmented] a');
                    page.querySelectorAll('[data-filter-bar] [data-segmented] a').forEach((link, index) => links[index]?.setAttribute('href',
                        link.getAttribute('href')));
                    region.removeAttribute('aria-busy');
                } catch (error) {
                    if (error.name !== 'AbortError') window.location.assign(url);
                }
            };

            form.addEventListener('submit', event => {
                event.preventDefault();
                apply();
            });
            form.addEventListener('input', event => {
                if (event.target.type !== 'search') return;
                clearTimeout(timer);
                if (form.dataset.live) timer = setTimeout(apply, 250);
            });
            form.addEventListener('change', event => {
                if (event.target.matches('select')) apply();
            });
        }));
    </script>
@endonce
