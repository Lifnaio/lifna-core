@once
    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        // With scripts on, choosing an environment applies at once and the Show button is not needed.
        const hideAutoSubmitFallbacks = () => document.querySelectorAll('[data-auto-submit-fallback]').forEach(button => button.classList.add('hidden'));
        hideAutoSubmitFallbacks();
        document.addEventListener('DOMContentLoaded', hideAutoSubmitFallbacks);
        document.addEventListener('change', event => {
            if (event.target.matches('[data-auto-submit]')) event.target.form.submit();
        });
    </script>
@endonce
