{{-- When the session times out, background fetches (polls, modals) would otherwise
     follow the auth redirect and paste the login form into the page. Reload instead
     so the auth middleware sends the browser to the full login screen and remembers
     the page to return to after signing in. --}}
@auth
    <script data-session-guard>
        if (!window.__lifnaSessionGuard) {
            window.__lifnaSessionGuard = true;

            const loginPath = new URL(@json(route('login')), window.location.href).pathname;
            const nativeFetch = window.fetch.bind(window);
            let leaving = false;

            const isSessionLost = (response) => {
                const url = new URL(response.url || window.location.href, window.location.href);
                if (url.origin !== window.location.origin) return false;
                if (response.status === 401 || response.status === 419) return true;
                return response.redirected && url.pathname === loginPath;
            };

            window.fetch = async (...args) => {
                const response = await nativeFetch(...args);
                if (!isSessionLost(response)) return response;

                if (!leaving) {
                    leaving = true;
                    window.location.reload();
                }
                // Hold the caller so it never renders the login HTML or an error toast.
                return new Promise(() => {});
            };
        }
    </script>
@endauth
