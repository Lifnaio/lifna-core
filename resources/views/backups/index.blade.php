<x-app-layout :title="$env->name . ' — Backups'">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-gray-900">{{ $env->name }}</a>
            <span>›</span>
            <span>Backups</span>
        </div>

        <div class="flex items-start justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Backups — {{ $env->name }}</h1>
                <p class="text-sm text-gray-500 mt-1">
                    @if($env->isProduction())
                    Automatically backed up daily at 02:00 UTC, plus manual on demand.
                    @else
                    Manual only. Production gets daily auto-backups.
                    @endif
                </p>
            </div>
            <form method="POST" action="{{ route('backups.store', [$site->slug, $env->slug]) }}">
                @csrf
                <button type="submit" class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors whitespace-nowrap">
                    Back up now
                </button>
            </form>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">ID</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Type</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Size</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Expires</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($backups as $backup)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 text-sm text-gray-500">#{{ $backup->id }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ ucfirst(str_replace('_', ' ', $backup->type)) }}</td>
                        <td class="px-6 py-3">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                {{ $backup->status === 'complete' ? 'bg-green-100 text-green-800' : '' }}
                                {{ $backup->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                                {{ $backup->status === 'running' ? 'bg-blue-100 text-blue-800' : '' }}
                                {{ !in_array($backup->status, ['complete','failed','running']) ? 'bg-gray-100 text-gray-800' : '' }}
                            ">{{ ucfirst($backup->status) }}</span>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $backup->size_formatted }}</td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $backup->expires_at?->format('d M Y') ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $backup->created_at->diffForHumans() }}</td>
                        <td class="px-6 py-3">
                            @if($backup->status === 'complete')
                            <div class="flex items-center gap-3">
                                <a href="{{ route('backups.download', [$site->slug, $backup->id, 'db']) }}" class="text-xs text-purple-600 hover:text-purple-800 font-medium">DB</a>
                                <a href="{{ route('backups.download', [$site->slug, $backup->id, 'files']) }}" class="text-xs text-purple-600 hover:text-purple-800 font-medium">Files</a>
                                <form method="POST" action="{{ route('backups.restore', [$site->slug, $backup->id]) }}"
                                      onsubmit="return confirm('Restore this backup? This will overwrite the target environment.')">
                                    @csrf
                                    <input type="hidden" name="target_environment_id" value="{{ $backup->environment_id }}">
                                    <input type="hidden" name="confirmed" value="1">
                                    <button type="submit" class="text-xs text-purple-600 hover:text-purple-800 font-medium">Restore</button>
                                </form>
                            </div>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="px-6 py-8 text-center text-sm text-gray-500">No backups yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $backups->links() }}
    </div>
</x-app-layout>
