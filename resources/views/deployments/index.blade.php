<x-app-layout title="Deployments">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500 mb-2">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <span>Deployments</span>
        </div>
        <h1 class="text-2xl font-bold text-gray-900">Deployments</h1>

        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">#</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Environment</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Branch</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Duration</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">When</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($deployments as $d)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 text-sm text-gray-500">#{{ $d->id }}</td>
                        <td class="px-6 py-3 text-sm text-gray-900">{{ $d->environment->name ?? '—' }}</td>
                        <td class="px-6 py-3"><code class="text-xs bg-gray-100 px-1.5 py-0.5 rounded">{{ $d->branch }}</code></td>
                        <td class="px-6 py-3">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                {{ $d->status === 'success' ? 'bg-green-100 text-green-800' : '' }}
                                {{ $d->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                                {{ $d->status === 'running' ? 'bg-blue-100 text-blue-800' : '' }}
                                {{ !in_array($d->status, ['success','failed','running']) ? 'bg-gray-100 text-gray-800' : '' }}
                            ">{{ ucfirst($d->status) }}</span>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $d->duration_formatted ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $d->created_at->diffForHumans() }}</td>
                        <td class="px-6 py-3 text-right">
                            <a href="{{ route('deployments.show', [$site->slug, $d->id]) }}" class="text-sm text-purple-600 hover:underline">View logs</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $deployments->links() }}
    </div>
</x-app-layout>
