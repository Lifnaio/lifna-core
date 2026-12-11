<x-app-layout title="New Support Ticket">
    <x-page-header title="New support ticket" icon="lucide:life-buoy" :breadcrumbs="[['label' => 'Support', 'url' => route('support.index')], ['label' => 'New ticket']]" />

    <div class="max-w-2xl">
        <form method="POST" action="{{ route('support.store') }}" class="space-y-5">
            @csrf
            <x-card>
                <div class="space-y-5">
                    <div>
                        <label for="type" class="block text-sm font-medium text-slate-700 mb-1">Type</label>
                        <select id="type" name="type"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            @foreach ([
        'general' => 'General support',
        'extend_free_period' => 'Request free period extension',
        'agency_discount' => 'Agency discount enquiry',
        'billing_issue' => 'Billing issue',
        'deploy_issue' => 'Deployment issue',
        'domain_issue' => 'Domain / DNS issue',
    ] as $value => $label)
                                <option value="{{ $value }}" {{ old('type', $type) === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="site_id" class="block text-sm font-medium text-slate-700 mb-1">Related site <span
                                class="text-slate-400 font-normal">(optional)</span></label>
                        <select id="site_id" name="site_id"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <option value="">— Not site-specific —</option>
                            @foreach ($sites as $site)
                                <option value="{{ $site->id }}" {{ old('site_id', $siteId) == $site->id ? 'selected' : '' }}>{{ $site->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div id="env-block" {!! old('site_id', $siteId) ? '' : 'style="display:none"' !!}>
                        <label for="environment_id" class="block text-sm font-medium text-slate-700 mb-1">Environment / branch <span
                                class="text-slate-400 font-normal">(optional)</span></label>
                        <select id="environment_id" name="environment_id"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <option value="">— Whole site —</option>
                            @foreach ($sites as $site)
                                @foreach ($site->environments as $env)
                                    <option value="{{ $env->id }}" data-site-id="{{ $site->id }}" data-url="{{ $env->url }}"
                                        data-branch="{{ $env->branch }}" {{ old('environment_id', $envId) == $env->id ? 'selected' : '' }}>
                                        {{ $env->name }} ({{ $env->branch }})
                                    </option>
                                @endforeach
                            @endforeach
                        </select>
                        <p id="env-info" class="mt-1.5 text-xs text-slate-500"></p>
                    </div>

                    <div>
                        <label for="subject" class="block text-sm font-medium text-slate-700 mb-1">Subject</label>
                        <input id="subject" name="subject" type="text" required value="{{ old('subject', $subject ?? '') }}"
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    </div>

                    <div>
                        <label for="message" class="block text-sm font-medium text-slate-700 mb-1">Message</label>
                        <textarea id="message" name="message" rows="6" required
                            class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">{{ old('message') }}</textarea>
                    </div>
                </div>
            </x-card>

            <div class="flex gap-3">
                <x-button :href="route('support.index')" variant="secondary" class="flex-1 justify-center">Cancel</x-button>
                <x-button variant="primary" iconRight="lucide:send" class="flex-1 justify-center">Submit ticket</x-button>
            </div>
        </form>
    </div>

    <script>
        (function() {
            const siteSelect = document.getElementById('site_id');
            const envSelect = document.getElementById('environment_id');
            const envBlock = document.getElementById('env-block');
            const envInfo = document.getElementById('env-info');

            function refresh() {
                const siteId = siteSelect.value;
                envBlock.style.display = siteId ? '' : 'none';
                Array.from(envSelect.options).forEach(opt => {
                    if (!opt.value) {
                        opt.hidden = false;
                        return;
                    }
                    opt.hidden = opt.dataset.siteId !== siteId;
                });
                if (envSelect.selectedOptions[0]?.hidden) envSelect.value = '';
                showInfo();
            }

            function showInfo() {
                const opt = envSelect.selectedOptions[0];
                if (!opt || !opt.value) {
                    envInfo.textContent = '';
                    return;
                }
                envInfo.innerHTML = 'URL: <code class="bg-slate-100 px-1 rounded">' + opt.dataset.url +
                    '</code> · branch: <code class="bg-slate-100 px-1 rounded">' + opt.dataset.branch + '</code>';
            }
            siteSelect.addEventListener('change', refresh);
            envSelect.addEventListener('change', showInfo);
            refresh();
        })();
    </script>
</x-app-layout>
