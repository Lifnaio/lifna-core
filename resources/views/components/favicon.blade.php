<link rel="icon" href="{{ asset('images/lifna-icon-512.png') }}" type="image/png">
<link rel="shortcut icon" href="{{ asset('images/lifna-icon-512.png') }}" type="image/png">
<link rel="apple-touch-icon" href="{{ asset('images/app/cloud-180.png') }}">
{{-- With credentials, so it also loads on an install behind a password prompt, such as a preview. --}}
<link rel="manifest" href="{{ route('app.manifest', absolute: false) }}" crossorigin="use-credentials">
<meta name="apple-mobile-web-app-title" content="Lifna Cloud">
<meta name="theme-color" content="#f6f6f7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0c0c0e" media="(prefers-color-scheme: dark)">
