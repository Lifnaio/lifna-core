<x-app-layout title="New Support Ticket">
    <div class="max-w-2xl mx-auto">
        <div class="mb-6">
            <a href="{{ route('support.index') }}" class="text-sm text-gray-500 hover:text-gray-700">← Support</a>
            <h1 class="text-2xl font-bold text-gray-900 mt-2">New support ticket</h1>
        </div>

        <form method="POST" action="{{ route('support.store') }}" class="space-y-6">
            @csrf

            <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-5">
                <div>
                    <label for="type" class="block text-sm font-medium text-gray-700 mb-1">Type</label>
                    <select id="type" name="type" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        <option value="general" {{ (old('type', $type) === 'general') ? 'selected' : '' }}>General support</option>
                        <option value="extend_free_period" {{ (old('type', $type) === 'extend_free_period') ? 'selected' : '' }}>Request free period extension</option>
                        <option value="agency_discount" {{ (old('type', $type) === 'agency_discount') ? 'selected' : '' }}>Agency discount enquiry</option>
                        <option value="billing_issue" {{ (old('type', $type) === 'billing_issue') ? 'selected' : '' }}>Billing issue</option>
                        <option value="deploy_issue" {{ (old('type', $type) === 'deploy_issue') ? 'selected' : '' }}>Deployment issue</option>
                        <option value="domain_issue" {{ (old('type', $type) === 'domain_issue') ? 'selected' : '' }}>Domain / DNS issue</option>
                    </select>
                </div>

                <div>
                    <label for="site_id" class="block text-sm font-medium text-gray-700 mb-1">Related site <span class="text-gray-400 font-normal">(optional)</span></label>
                    <select id="site_id" name="site_id" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        <option value="">— Not site-specific —</option>
                        @foreach($sites as $site)
                        <option value="{{ $site->id }}" {{ (old('site_id', $siteId) == $site->id) ? 'selected' : '' }}>
                            {{ $site->name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                <div id="env-block" {!! old('site_id', $siteId) ? '' : 'style="display:none"' !!}>
                    <label for="environment_id" class="block text-sm font-medium text-gray-700 mb-1">Environment / branch <span class="text-gray-400 font-normal">(optional)</span></label>
                    <select id="environment_id" name="environment_id" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        <option value="">— Whole site —</option>
                        @foreach($sites as $site)
                            @foreach($site->environments as $env)
                            <option value="{{ $env->id }}"
                                    data-site-id="{{ $site->id }}"
                                    data-url="{{ $env->url }}"
                                    data-branch="{{ $env->branch }}"
                                    {{ (old('environment_id', $envId) == $env->id) ? 'selected' : '' }}>
                                {{ $env->name }} ({{ $env->branch }})
                            </option>
                            @endforeach
                        @endforeach
                    </select>
                    <p id="env-info" class="mt-1.5 text-xs text-gray-500"></p>
                </div>

                <script>
                (function () {
                    const siteSelect = document.getElementById('site_id');
                    const envSelect  = document.getElementById('environment_id');
                    const envBlock   = document.getElementById('env-block');
                    const envInfo    = document.getElementById('env-info');

                    function refresh() {
                        const siteId = siteSelect.value;
                        envBlock.style.display = siteId ? '' : 'none';
                        Array.from(envSelect.options).forEach(opt => {
                            if (!opt.value) { opt.hidden = false; return; }
                            opt.hidden = opt.dataset.siteId !== siteId;
                        });
                        if (envSelect.selectedOptions[0]?.hidden) envSelect.value = '';
                        showInfo();
                    }
                    function showInfo() {
                        const opt = envSelect.selectedOptions[0];
                        if (!opt || !opt.value) { envInfo.textContent = ''; return; }
                        envInfo.innerHTML = 'URL: <code class="bg-gray-100 px-1 rounded">' + opt.dataset.url + '</code> · branch: <code class="bg-gray-100 px-1 rounded">' + opt.dataset.branch + '</code>';
                    }
                    siteSelect.addEventListener('change', refresh);
                    envSelect.addEventListener('change', showInfo);
                    refresh();
                })();
                </script>

                <div>
                    <label for="subject" class="block text-sm font-medium text-gray-700 mb-1">Subject</label>
                    <input id="subject" name="subject" type="text" required value="{{ old('subject') }}"
                           class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                </div>

                <div>
                    <label for="message" class="block text-sm font-medium text-gray-700 mb-1">Message</label>
                    <textarea id="message" name="message" rows="6" required
                              class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">{{ old('message') }}</textarea>
                </div>
            </div>

            <div class="flex gap-3">
                <a href="{{ route('support.index') }}" class="flex-1 text-center py-2.5 px-4 border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors">
                    Cancel
                </a>
                <button type="submit" class="flex-1 py-2.5 px-4 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                    Submit ticket
                </button>
            </div>
        </form>
    </div>
</x-app-layout>
