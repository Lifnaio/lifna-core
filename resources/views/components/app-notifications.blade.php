{{-- Keeps the installed app's icon count in step while signed in, and clears it once signed out. --}}
@auth
    <x-lifna::notification-sync :state="route('notifications.state', absolute: false)" :devices="route('notifications.device.store', absolute: false)" :test="route('notifications.test', absolute: false)" :worker="route('app.service-worker', absolute: false)" :public-key="config('lifna.push.public_key')" :registered="app(\App\Services\Notifications\PushDeviceService::class)->current(request(), auth()->user()) !== null" :every="\App\Services\Demo\DemoMode::enabled() ? null : 60" />
@else
    <x-lifna::notification-sync />
@endauth
@vite('resources/js/notifications.js')
