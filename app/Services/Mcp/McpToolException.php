<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use RuntimeException;

/**
 * A tool failure the AI client should see as text: a bad argument, a denied scope,
 * or a confirmation request. Outcome is what gets written to mcp_tool_calls.
 */
class McpToolException extends RuntimeException
{
    public function __construct(string $message, public readonly string $outcome = 'error')
    {
        parent::__construct($message);
    }
}
