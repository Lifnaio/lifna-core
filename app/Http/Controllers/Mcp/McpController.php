<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpGrant;
use App\Services\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class McpController extends Controller
{
    public function __construct(private readonly McpServer $server) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $grant = $request->attributes->get('mcp_grant');
        abort_unless($grant instanceof McpGrant, 401);

        $message = json_decode($request->getContent(), true);
        if (! is_array($message) || array_is_list($message)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Send one JSON-RPC message per request.']], 400);
        }

        $response = $this->server->handle($grant, $message);

        return $response === null ? response('', 202) : response()->json($response);
    }

    public function stream(): Response
    {
        // We never push server-initiated messages, so there is no SSE stream to open.
        return response('', 405, ['Allow' => 'POST']);
    }
}
