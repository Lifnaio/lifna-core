@props(['title' => 'Dashboard'])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-gray-50">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=forms,typography"></script>
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'sans-serif'] },
                    colors: {
                        purple: { 50:'#faf5ff',100:'#f3e8ff',200:'#e9d5ff',300:'#d8b4fe',400:'#c084fc',500:'#a855f7',600:'#9333ea',700:'#7c3aed',800:'#6d28d9',900:'#5b21b6' }
                    }
                }
            }
        }
    </script>
    <style>
        .badge { display: inline-flex; align-items: center; padding: 0.125rem 0.625rem; border-radius: 9999px; font-size: 0.75rem; font-weight: 500; }
        body { font-family: 'Inter', sans-serif; }
    </style>
</head>
<body class="h-full">
<div class="min-h-full flex">
    {{-- Sidebar --}}
    <div class="hidden lg:flex lg:flex-shrink-0">
        <div class="flex flex-col w-64 bg-white border-r border-gray-200">
            <div class="flex h-16 items-center px-6 border-b border-gray-200">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2">
                    <div class="w-8 h-8 bg-purple-600 rounded-lg flex items-center justify-center">
                        <span class="text-white font-bold text-sm">L</span>
                    </div>
                    <span class="text-xl font-bold text-gray-900">Lifna</span>
                </a>
            </div>

            <nav class="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
                <a href="{{ route('dashboard') }}"
                   class="{{ request()->routeIs('dashboard') ? 'bg-purple-50 text-purple-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-lg transition-colors">
                    <iconify-icon icon="lucide:layout-dashboard" class="text-lg"></iconify-icon>
                    Dashboard
                </a>

                <a href="{{ route('sites.index') }}"
                   class="{{ request()->routeIs('sites.*') ? 'bg-purple-50 text-purple-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-lg transition-colors">
                    <iconify-icon icon="lucide:globe" class="text-lg"></iconify-icon>
                    Sites
                </a>

                @if(auth()->user()->isAgency())
                <a href="{{ route('agency.dashboard') }}"
                   class="{{ request()->routeIs('agency.*') ? 'bg-purple-50 text-purple-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-lg transition-colors">
                    <iconify-icon icon="lucide:users" class="text-lg"></iconify-icon>
                    Agency
                </a>
                @endif

                <a href="{{ route('support.index') }}"
                   class="{{ request()->routeIs('support.*') ? 'bg-purple-50 text-purple-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-lg transition-colors">
                    <iconify-icon icon="lucide:life-buoy" class="text-lg"></iconify-icon>
                    Support
                </a>

                @if(auth()->user()->isAdmin())
                <div class="pt-4 pb-1">
                    <p class="px-3 text-xs font-semibold text-gray-400 uppercase tracking-wider">Admin</p>
                </div>
                <a href="{{ route('admin.dashboard') }}"
                   class="{{ request()->routeIs('admin.*') ? 'bg-purple-50 text-purple-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-lg transition-colors">
                    <iconify-icon icon="lucide:shield" class="text-lg"></iconify-icon>
                    Admin Panel
                </a>
                @endif
            </nav>

            <div class="border-t border-gray-200 p-4">
                <div class="flex items-center gap-3">
                    <div class="w-8 h-8 bg-purple-100 rounded-full flex items-center justify-center">
                        <span class="text-purple-700 font-semibold text-sm">{{ substr(auth()->user()->name, 0, 1) }}</span>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-medium text-gray-900 truncate">{{ auth()->user()->name }}</p>
                        <p class="text-xs text-gray-500 truncate">{{ auth()->user()->email }}</p>
                    </div>
                </div>
                <div class="mt-3 flex gap-2">
                    <a href="{{ route('account.show') }}" class="flex-1 text-center text-xs text-gray-600 hover:text-gray-900 py-1">Account</a>
                    <form method="POST" action="{{ route('logout') }}" class="flex-1">
                        @csrf
                        <button type="submit" class="w-full text-xs text-gray-600 hover:text-gray-900 py-1">Sign out</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    {{-- Main content --}}
    <div class="flex-1 flex flex-col min-w-0">
        <div class="lg:hidden bg-white border-b border-gray-200 px-4 py-3 flex items-center justify-between">
            <a href="{{ route('dashboard') }}" class="flex items-center gap-2">
                <div class="w-7 h-7 bg-purple-600 rounded-lg flex items-center justify-center">
                    <span class="text-white font-bold text-xs">L</span>
                </div>
                <span class="text-lg font-bold text-gray-900">Lifna</span>
            </a>
            <button id="mobile-menu-toggle" class="p-2 text-gray-400 hover:text-gray-600">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
        </div>

        <main class="flex-1 overflow-y-auto p-6">
            @if(session('success'))
            <div role="alert" class="mb-6 flex items-center gap-3 p-4 bg-green-50 border border-green-200 rounded-lg text-green-800 text-sm">
                <svg class="w-5 h-5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                {{ session('success') }}
            </div>
            @endif

            @if($errors->any())
            <div role="alert" class="mb-6 p-4 bg-red-50 border border-red-200 rounded-lg text-red-800 text-sm">
                <ul class="list-disc list-inside space-y-1">
                    @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
            @endif

            {{ $slot }}
        </main>
    </div>
</div>
</body>
</html>
