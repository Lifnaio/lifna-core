<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Models\SiteSendingDomain;
use App\Services\SiteEmailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SiteEmailController extends Controller
{
    public function __construct(private readonly SiteEmailService $email) {}

    public function update(Request $request, string $slug): RedirectResponse
    {
        $site = $this->siteFor($slug);
        $enabled = $request->boolean('email_sending_enabled');
        $relay = $request->input('mode') === 'platform';

        $validated = $request->validate([
            'mode' => ['required', 'in:platform,custom'],
            'email_sending_enabled' => ['boolean'],
            'sending_domain_id' => ['nullable', 'integer', Rule::exists('site_sending_domains', 'id')->where('site_id', $site->id)],
            'relay_from_local' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._%+-]+$/'],
            'relay_from_name' => ['nullable', 'string', 'max:120'],
            'smtp_host' => [Rule::requiredIf($enabled && ! $relay), 'nullable', 'string', 'max:253'],
            'smtp_port' => [Rule::requiredIf($enabled && ! $relay), 'nullable', 'integer', 'min:1', 'max:65535'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:1024'],
            'smtp_encryption' => ['nullable', 'in:tls,ssl,none'],
            'smtp_from_address' => ['nullable', 'email'],
            'smtp_from_name' => ['nullable', 'string', 'max:120'],
        ], [
            'relay_from_local.regex' => 'Use only letters, numbers and . _ % + - before the @.',
        ]);

        $sendingDomain = $site->sendingDomains()->whereKey($validated['sending_domain_id'] ?? $site->sending_domain_id)->first();
        $local = $validated['relay_from_local'] ?? null;

        $settings = [
            'email_sending_enabled' => $enabled,
            'email_use_platform_relay' => $relay,
            'sending_domain_id' => $sendingDomain?->id,
            'relay_from_address' => $relay && $sendingDomain && filled($local) ? strtolower("{$local}@{$sendingDomain->domain}") : null,
            'relay_from_name' => $relay ? ($validated['relay_from_name'] ?? null) : null,
            'smtp_host' => $validated['smtp_host'] ?? null,
            'smtp_port' => $validated['smtp_port'] ?? null,
            'smtp_username' => $validated['smtp_username'] ?? null,
            'smtp_encryption' => ($validated['smtp_encryption'] ?? null) === 'none' ? null : ($validated['smtp_encryption'] ?? null),
            'smtp_from_address' => $validated['smtp_from_address'] ?? null,
            'smtp_from_name' => $validated['smtp_from_name'] ?? null,
        ];
        // An empty password field keeps the stored one.
        if (filled($validated['smtp_password'] ?? null)) {
            $settings['smtp_password'] = $validated['smtp_password'];
        }

        $this->email->saveSettings($site, $settings, $request->user());

        if ($relay && $enabled && $sendingDomain && ! $sendingDomain->isVerified()) {
            return back()
                ->with('success', 'Email settings saved and environments restarted to apply.')
                ->with('warning', "Drupal sends from {$site->relayFromAddress()} until {$sendingDomain->domain} is verified.");
        }

        return back()->with('success', 'Email settings saved and environments restarted to apply.');
    }

    public function storeDomain(Request $request, string $slug): RedirectResponse
    {
        $site = $this->siteFor($slug);

        $request->merge(['domain' => $request->string('domain')->trim()->lower()->toString()]);
        $validated = $request->validateWithBag('sendingDomain', [
            'domain' => [
                'required',
                'string',
                'max:253',
                'regex:/^(?=.{1,253}$)(?!-)([a-z0-9-]{1,63}(?<!-)\.)+[a-z]{2,63}$/',
                Rule::unique('site_sending_domains', 'domain'),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $domain = is_string($value) ? $value : '';
                    foreach ($this->reservedDomains() as $reserved) {
                        if ($domain === $reserved || str_ends_with($domain, ".{$reserved}")) {
                            $fail("You can't send from {$reserved} or its subdomains.");
                        }
                    }
                },
            ],
            'region' => ['required', Rule::in(array_keys(SiteSendingDomain::REGIONS))],
            'replaces' => ['nullable', 'integer', Rule::exists('site_sending_domains', 'id')->where('site_id', $site->id)],
        ], [
            'domain.regex' => 'Enter a domain such as notifications.example.com, without http:// or an @.',
            'domain.unique' => 'That domain is already used as a sending domain on Lifna.',
        ]);

        $domain = $this->email->addSendingDomain($site, $validated['domain'], $validated['region'], $request->user());

        if (filled($domain->check_error)) {
            return back()->with('error', "Added {$domain->domain}, but Resend reported: {$domain->check_error}");
        }

        $replaced = $site->sendingDomains()->whereKey($validated['replaces'] ?? null)->first();
        if ($replaced instanceof SiteSendingDomain) {
            $this->email->replaceSendingDomain($replaced, $domain, $request->user());

            return back()->with('success', "Switched to {$domain->domain}. Copy the DNS records below into your DNS provider, then verify.");
        }

        return back()->with('success', "Added {$domain->domain}. Copy the DNS records below into your DNS provider, then verify.");
    }

    public function verifyDomain(Request $request, string $slug, SiteSendingDomain $domain): RedirectResponse
    {
        $site = $this->siteFor($slug);
        abort_unless($domain->site_id === $site->id, 404);

        $domain = $this->email->verifySendingDomain($domain, $request->user());

        if (filled($domain->check_error)) {
            return back()->with('error', "Couldn't check {$domain->domain}: {$domain->check_error}");
        }
        if ($domain->isVerified()) {
            return back()->with('success', "{$domain->domain} is verified.");
        }
        if ($domain->hasFailed()) {
            return back()->with('error', "Some DNS records for {$domain->domain} didn't pass. Check the records marked Failed, then verify again.");
        }

        return back()->with('success', "Resend is checking {$domain->domain}. DNS changes can take up to 72 hours to show up; Lifna re-checks automatically.");
    }

    public function destroyDomain(Request $request, string $slug, SiteSendingDomain $domain): RedirectResponse
    {
        $site = $this->siteFor($slug);
        abort_unless($domain->site_id === $site->id, 404);

        try {
            $this->email->removeSendingDomain($domain, $request->user());
        } catch (\Throwable $e) {
            return back()->with('error', "Couldn't remove {$domain->domain}: {$e->getMessage()}");
        }

        return back()->with('success', "Removed {$domain->domain}.");
    }

    private function siteFor(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        return $site;
    }

    /** @return array<int, string> */
    private function reservedDomains(): array
    {
        $from = config('lifna.platform_smtp.from_address');
        $fromDomain = substr(strrchr(is_scalar($from) ? (string) $from : '', '@') ?: '', 1);

        $base = config('lifna.domain');

        return array_values(array_unique(array_filter([
            'lifna.io',
            strtolower($fromDomain),
            is_scalar($base) ? strtolower((string) $base) : '',
        ])));
    }
}
