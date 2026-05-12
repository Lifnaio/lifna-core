<x-app-layout :title="$site->name . ' — Email settings'">
    <div class="max-w-2xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <span>Email settings</span>
        </div>

        <div>
            <h1 class="text-2xl font-bold text-gray-900">Email settings</h1>
            <p class="text-sm text-gray-500 mt-1">Drupal needs SMTP to send password resets, webform notifications, etc. Pick platform relay (recommended) or
                your own SMTP.</p>
        </div>

        @if (session('success'))
            <div class="p-4 bg-green-50 border border-green-200 rounded-lg text-sm text-green-800">{{ session('success') }}</div>
        @endif

        <form method="POST" action="{{ route('sites.email.save', $site->slug) }}" class="space-y-6">
            @csrf
            <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-4">
                <label class="flex items-start gap-3">
                    <input type="radio" name="mode" value="platform" {{ $site->email_use_platform_relay ? 'checked' : '' }}
                        class="mt-1 text-purple-600 focus:ring-purple-500">
                    <div>
                        <div class="font-medium text-gray-900">Platform relay <span class="text-xs text-green-700">included</span></div>
                        <div class="text-sm text-gray-500">Up to {{ number_format(config('lifna.platform_smtp.monthly_quota')) }} emails/month sent through
                            Lifna's relay. Zero config — works on day one.</div>
                    </div>
                </label>
                <label class="flex items-start gap-3">
                    <input type="radio" name="mode" value="custom" {{ $site->email_use_platform_relay ? '' : 'checked' }}
                        class="mt-1 text-purple-600 focus:ring-purple-500" id="mode-custom">
                    <div>
                        <div class="font-medium text-gray-900">Custom SMTP</div>
                        <div class="text-sm text-gray-500">Use your own provider (Postmark, Mailgun, SES, Office 365, etc.).</div>
                    </div>
                </label>
            </div>

            <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-4" id="custom-smtp-fields">
                <h2 class="text-base font-semibold text-gray-900">Custom SMTP details</h2>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">Host</label>
                        <input type="text" name="smtp_host" value="{{ old('smtp_host', $site->smtp_host) }}" placeholder="smtp.example.com"
                            class="w-full rounded-lg border-gray-300 shadow-sm text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">Port</label>
                        <input type="number" name="smtp_port" value="{{ old('smtp_port', $site->smtp_port ?: 587) }}"
                            class="w-full rounded-lg border-gray-300 shadow-sm text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">Username</label>
                        <input type="text" name="smtp_username" value="{{ old('smtp_username', $site->smtp_username) }}" autocomplete="off"
                            class="w-full rounded-lg border-gray-300 shadow-sm text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">Password</label>
                        <input type="password" name="smtp_password" placeholder="{{ $site->smtp_password ? '•••••• (leave blank to keep)' : '' }}"
                            autocomplete="new-password" class="w-full rounded-lg border-gray-300 shadow-sm text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">Encryption</label>
                        <select name="smtp_encryption" class="w-full rounded-lg border-gray-300 shadow-sm text-sm">
                            @foreach (['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $val => $label)
                                <option value="{{ $val }}" {{ ($site->smtp_encryption ?: 'tls') === $val ? 'selected' : '' }}>{{ $label }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">From address</label>
                        <input type="email" name="smtp_from_address" value="{{ old('smtp_from_address', $site->smtp_from_address) }}"
                            placeholder="noreply@example.com" class="w-full rounded-lg border-gray-300 shadow-sm text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 mb-1">From name</label>
                        <input type="text" name="smtp_from_name" value="{{ old('smtp_from_name', $site->smtp_from_name) }}"
                            placeholder="{{ $site->name }}" class="w-full rounded-lg border-gray-300 shadow-sm text-sm">
                    </div>
                </div>
            </div>

            <div class="flex justify-end">
                <button type="submit" class="px-5 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">Save email
                    settings</button>
            </div>
        </form>
    </div>
</x-app-layout>
