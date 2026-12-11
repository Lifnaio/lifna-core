<?php

namespace App\Services\Mcp;

use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\McpToolCall;
use App\Models\Site;
use Illuminate\Support\Str;

class McpCallLog
{
    public ?Site $site = null;

    public ?Environment $environment = null;

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        private readonly McpGrant $grant,
        private readonly string $tool,
        private readonly array $arguments,
    ) {}

    public function finish(string $outcome, ?string $message = null): void
    {
        $arguments = $this->arguments;
        // The token itself is a bearer credential for one action; record only that one was sent.
        if (array_key_exists('confirm_token', $arguments)) {
            $arguments['confirm_token'] = '[supplied]';
        }

        McpToolCall::create([
            'mcp_grant_id' => $this->grant->id,
            'user_id' => $this->grant->user_id,
            'site_id' => $this->site?->id,
            'environment_id' => $this->environment?->id,
            'tool' => Str::limit($this->tool, 60, ''),
            'arguments' => Str::limit((string) json_encode($arguments), 2000) === json_encode($arguments) ? $arguments : ['truncated' => true],
            'outcome' => $outcome,
            'message' => $message === null ? null : Str::limit($message, 490),
        ]);
    }
}
