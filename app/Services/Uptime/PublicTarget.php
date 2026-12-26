<?php

declare(strict_types=1);

namespace App\Services\Uptime;

/** A URL that resolved only to public addresses, with the address the request must be pinned to. */
final readonly class PublicTarget
{
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $ip,
    ) {}

    /**
     * Pins the connection to the address that was checked, so a second DNS answer (rebinding)
     * can't point the request somewhere private.
     *
     * @return array<int, list<string>>
     */
    public function curlOptions(): array
    {
        $ip = str_contains($this->ip, ':') ? "[{$this->ip}]" : $this->ip;

        return [CURLOPT_RESOLVE => ["{$this->host}:{$this->port}:{$ip}"]];
    }
}
