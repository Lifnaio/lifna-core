<?php

namespace App\Services;

use App\Models\Site;
use App\Models\SiteSendingDomain;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

class SiteEmailService
{
    public function __construct(
        private readonly ResendDomainService $resend,
        private readonly EnvironmentService $environments,
    ) {}

    public function addSendingDomain(Site $site, string $domain, string $region, ?User $user): SiteSendingDomain
    {
        $sendingDomain = $site->sendingDomains()->create([
            'domain' => strtolower(trim($domain)),
            'region' => $region,
            'status' => 'not_started',
        ]);

        $sendingDomain = $this->resend->register($sendingDomain);

        if ($site->sending_domain_id === null) {
            $site->update(['sending_domain_id' => $sendingDomain->id]);
        }

        app(ActionRecorder::class)
            ->start('audit', $site, null, $user, "Sending domain added {$sendingDomain->domain}")
            ->succeed('Done.');

        return $sendingDomain;
    }

    public function verifySendingDomain(SiteSendingDomain $domain, ?User $user): SiteSendingDomain
    {
        $wasVerified = $domain->isVerified();
        $domain = $this->resend->verify($domain);

        if (! $wasVerified && $domain->isVerified()) {
            $this->domainBecameVerified($domain, $user);
        }

        return $domain;
    }

    public function refreshSendingDomain(SiteSendingDomain $domain): SiteSendingDomain
    {
        $wasVerified = $domain->isVerified();
        $domain = $this->resend->refresh($domain);

        if (! $wasVerified && $domain->isVerified()) {
            $this->domainBecameVerified($domain, null);
        }

        return $domain;
    }

    public function removeSendingDomain(SiteSendingDomain $domain, ?User $user): void
    {
        $site = $domain->site()->firstOrFail();
        $wasSending = $site->sending_domain_id === $domain->id;

        $this->resend->delete($domain);
        $domain->delete();

        if ($wasSending) {
            $site->update([
                'sending_domain_id' => $site->sendingDomains()->value('id'),
                'relay_from_address' => null,
            ]);
            $this->syncSendingKey($site->refresh());
            $this->environments->restartAll($site, 'sending domain removed', $user);
        }

        app(ActionRecorder::class)
            ->start('audit', $site, null, $user, "Sending domain removed {$domain->domain}")
            ->succeed('Done.');
    }

    public function replaceSendingDomain(SiteSendingDomain $old, SiteSendingDomain $new, ?User $user): void
    {
        $site = $old->site()->firstOrFail();
        $local = filled($site->relay_from_address) ? strstr((string) $site->relay_from_address, '@', true) : null;

        $this->resend->delete($old);
        $old->delete();
        $site->update([
            'sending_domain_id' => $new->id,
            'relay_from_address' => $local ? "{$local}@{$new->domain}" : null,
        ]);

        app(ActionRecorder::class)
            ->start('audit', $site, null, $user, "Sending domain {$old->domain} replaced by {$new->domain}")
            ->succeed('Done.');
    }

    /** @param  array<string, mixed>  $settings */
    public function saveSettings(Site $site, array $settings, ?User $user): void
    {
        $site->update($settings);
        $this->syncSendingKey($site->refresh());
        $this->environments->restartAll($site, 'email config change', $user);
    }

    // Each site gets its own Resend key that can only send, and only as its own domain
    // (or Lifna's default sender until it has one), so lifna.settings.php never holds a
    // key that could send as another customer. Returns true when the key changed.
    public function syncSendingKey(Site $site): bool
    {
        if (! $this->resend->configured()) {
            return false;
        }

        if (! $site->sendsThroughRelay()) {
            return $this->revokeSendingKey($site);
        }

        try {
            $targetDomainId = $site->relaySenderReady()
                ? $site->sendingDomain?->resend_domain_id
                : $this->resend->platformDomainId($site->relayFromAddress());

            if (! filled($targetDomainId)) {
                return false;
            }
            if ($site->resend_api_key_id && $site->resend_api_key_domain_id === $targetDomainId) {
                return false;
            }

            $key = $this->resend->createSendingKey(mb_substr("lifna-{$site->slug}", 0, 50), (string) $targetDomainId);
            $previousKeyId = $site->resend_api_key_id;

            $site->update([
                'resend_api_key_id' => $key['id'],
                'resend_api_key' => $key['token'],
                'resend_api_key_domain_id' => $targetDomainId,
            ]);

            if ($previousKeyId) {
                $this->resend->deleteKey($previousKeyId);
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Could not sync the site sending key', ['site' => $site->slug, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function revokeSendingKey(Site $site): bool
    {
        if (! $site->resend_api_key_id) {
            return false;
        }

        try {
            $this->resend->deleteKey((string) $site->resend_api_key_id);
        } catch (Throwable $e) {
            Log::warning('Could not revoke the site sending key', ['site' => $site->slug, 'error' => $e->getMessage()]);

            return false;
        }

        $site->update([
            'resend_api_key_id' => null,
            'resend_api_key' => null,
            'resend_api_key_domain_id' => null,
        ]);

        return true;
    }

    private function domainBecameVerified(SiteSendingDomain $domain, ?User $user): void
    {
        $site = $domain->site()->firstOrFail();
        if ($site->sending_domain_id !== $domain->id || ! $site->relaySenderReady()) {
            return;
        }

        $this->syncSendingKey($site);
        $this->environments->restartAll($site, 'sending domain verified', $user);
    }
}
