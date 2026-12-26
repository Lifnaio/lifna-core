<?php

declare(strict_types=1);

namespace App\Services\Uptime;

use Closure;

/**
 * Decides whether Lifna may request a customer-controlled URL. Uptime checks follow whatever a
 * site's domain resolves to, so without this a customer could point a domain at Lifna's own
 * network, a cloud metadata endpoint or another tenant's container.
 */
class OutboundUrlGuard
{
    private const array BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const array BLOCKED_V6 = [
        '::/128', '::1/128', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * @param  (Closure(string): list<string>)|null  $resolver
     * @param  list<int>  $ports
     */
    public function __construct(
        private readonly ?Closure $resolver = null,
        private readonly ?bool $allowPrivate = null,
        private readonly array $ports = [80, 443],
    ) {}

    /** @throws UnsafeTargetException */
    public function check(string $url): PublicTarget
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new UnsafeTargetException('Only http and https addresses can be checked.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeTargetException('Addresses with a user name or password are not checked.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! in_array($port, $this->ports, true) && ! $this->allowsPrivate()) {
            throw new UnsafeTargetException("Port {$port} is not checked; only " . implode(' and ', $this->ports) . ' are.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        if ($addresses === []) {
            throw new UnsafeTargetException("{$host} does not resolve.");
        }
        if (! $this->allowsPrivate()) {
            foreach ($addresses as $ip) {
                if (! $this->isPublic($ip)) {
                    throw new UnsafeTargetException("{$host} resolves to a private or reserved address.");
                }
            }
        }

        return new PublicTarget($url, $host, $port, $addresses[0]);
    }

    public function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! $this->inAny($ip, self::BLOCKED_V4);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $bin = (string) inet_pton($ip);
        // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d) addresses reach the embedded IPv4 one.
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
            return $this->isPublic((string) inet_ntop(substr($bin, 12)));
        }

        return ! $this->inAny($ip, self::BLOCKED_V6);
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver instanceof Closure) {
            return ($this->resolver)($host);
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }

    private function allowsPrivate(): bool
    {
        return $this->allowPrivate ?? config()->boolean('lifna.uptime.allow_private_targets');
    }

    /** @param list<string> $cidrs */
    private function inAny(string $ip, array $cidrs): bool
    {
        $bin = (string) inet_pton($ip);
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = (string) inet_pton($net);
            if (strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
