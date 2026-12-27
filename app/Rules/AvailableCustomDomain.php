<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;

/** A domain that is neither one of Lifna's own names nor in use anywhere else on Lifna. */
class AvailableCustomDomain implements ValidationRule
{
    public function __construct(private readonly ?Site $site = null, private readonly ?Environment $environment = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $domain = is_string($value) ? strtolower($value) : '';
        foreach (self::platformDomains() as $platform) {
            if ($domain === $platform || str_ends_with($domain, ".{$platform}")) {
                $fail("{$platform} and its subdomains belong to Lifna. Enter a domain you own.");

                return;
            }
        }

        $inUse = SiteDomain::query()->where('domain', $domain)->exists()
            || Site::query()->where('custom_domain', $domain)
                ->when($this->site instanceof Site, fn (Builder $query) => $query->whereKeyNot($this->site?->id))->exists()
            || Environment::query()->where('custom_domain', $domain)
                ->when($this->environment instanceof Environment, fn (Builder $query) => $query->whereKeyNot($this->environment?->id))->exists();
        if ($inUse) {
            $fail('That domain is already in use on Lifna.');
        }
    }

    /** @return list<string> */
    public static function platformDomains(): array
    {
        $domains = ['lifna.io'];
        foreach ([config('lifna.domain'), config('lifna.pod.domain')] as $domain) {
            $domains[] = is_string($domain) ? strtolower($domain) : '';
        }
        foreach ([config('app.url'), config('lifna.canonical_url')] as $url) {
            $domains[] = is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        }

        return array_values(array_unique(array_filter($domains)));
    }
}
