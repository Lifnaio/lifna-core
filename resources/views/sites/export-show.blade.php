<x-app-layout title="Export ready">
    <div class="max-w-2xl mx-auto space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Data export</h1>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-center gap-3 mb-4">
                @if($export->status === 'ready')
                <div class="w-10 h-10 bg-green-100 rounded-full flex items-center justify-center">
                    <span class="text-green-600 text-lg">✓</span>
                </div>
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Export ready</h2>
                    <p class="text-sm text-gray-500">Expires: {{ $export->expires_at?->format('d M Y H:i') }}</p>
                </div>
                @elseif($export->status === 'processing')
                <div class="w-10 h-10 bg-blue-100 rounded-full flex items-center justify-center">
                    <span class="text-blue-600 text-lg">⏳</span>
                </div>
                <div>
                    <h2 class="text-base font-semibold text-gray-900">Preparing export...</h2>
                    <p class="text-sm text-gray-500">Refresh this page in a moment</p>
                </div>
                @else
                <h2 class="text-base font-semibold text-gray-900">Export {{ $export->status }}</h2>
                @endif
            </div>

            <dl class="space-y-2 text-sm mb-6">
                <div class="flex justify-between"><dt class="text-gray-500">Type</dt><dd class="font-medium">{{ ucfirst(str_replace('_', ' ', $export->type)) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500">Status</dt><dd class="font-medium">{{ ucfirst($export->status) }}</dd></div>
                @if($export->file_size)
                <div class="flex justify-between"><dt class="text-gray-500">Size</dt><dd class="font-medium">{{ number_format($export->file_size / 1024, 1) }} KB</dd></div>
                @endif
            </dl>

            @if($export->isReady())
            <a href="{{ route('exports.download', $export->download_token) }}"
               class="inline-block w-full text-center py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                ⬇ Download export
            </a>
            <p class="text-xs text-gray-400 text-center mt-2">Download will expire {{ $export->expires_at?->diffForHumans() }}</p>
            @endif
        </div>
    </div>
</x-app-layout>
