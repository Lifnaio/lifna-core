@props(['title' => '', 'subtitle' => null])
<!DOCTYPE html>
<html data-theme="light" lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-subtle">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F8FAFC;
        }
    </style>
</head>

<body class="h-full">
    <div class="min-h-full flex flex-col justify-center py-12 sm:px-6 lg:px-8">
        <div class="sm:mx-auto sm:w-full sm:max-w-md">
            <a href="{{ route('welcome') }}" class="flex justify-center items-center gap-2 mb-6">
                <x-application-logo markClass="w-11 h-11 rounded-lg" textClass="text-2xl font-semibold text-fg" />
            </a>
            <h2 class="text-center text-2xl font-bold tracking-tight text-fg">{{ $title }}</h2>
            @if ($subtitle)
                <p class="mt-2 text-center text-sm text-fg-muted">{{ $subtitle }}</p>
            @endif
        </div>

        <div class="mt-8 sm:mx-auto sm:w-full sm:max-w-md">
            <div class="bg-surface py-8 px-6 shadow-sm shadow-slate-200/70 rounded-2xl border border-line">
                @if ($errors->any())
                    <div class="mb-6 p-4 bg-danger-soft border border-danger-line rounded-xl text-danger-fg text-sm">
                        <ul class="list-disc list-inside space-y-1">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (session('success'))
                    <div class="mb-6 p-4 bg-success-soft border border-success-line rounded-xl text-success-fg text-sm">
                        {{ session('success') }}
                    </div>
                @endif

                @if (session('error'))
                    <div class="mb-6 p-4 bg-danger-soft border border-danger-line rounded-xl text-danger-fg text-sm">
                        {{ session('error') }}
                    </div>
                @endif

                {{ $slot }}
            </div>
        </div>
    </div>
</body>

</html>
