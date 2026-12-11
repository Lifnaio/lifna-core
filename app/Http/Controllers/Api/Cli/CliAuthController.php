<?php

namespace App\Http\Controllers\Api\Cli;

use App\Http\Controllers\Controller;
use App\Models\LocalAccessToken;
use App\Models\User;
use App\Services\CliDeviceAuthService;
use App\Services\LocalAccessTokenService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CliAuthController extends Controller
{
    public function __construct(
        private readonly CliDeviceAuthService $devices,
        private readonly LocalAccessTokenService $tokens,
    ) {}

    public function version(): JsonResponse
    {
        return response()->json([
            'api' => 'v1',
            'min_version' => config('lifna.cli.min_version'),
        ]);
    }

    public function device(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_name' => ['nullable', 'string', 'max:80'],
        ]);

        $begun = $this->devices->begin(trim(strip_tags($validated['client_name'] ?? '')) ?: 'unknown device');

        return response()->json($begun + [
            'verification_uri' => route('cli.authorize'),
            'verification_uri_complete' => route('cli.authorize', ['code' => $begun['user_code']]),
        ]);
    }

    public function token(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_code' => ['required', 'string', 'max:128'],
        ]);

        $result = $this->devices->collect($validated['device_code']);

        return response()->json($result, $result['status'] === 'approved' || $result['status'] === 'pending' ? 200 : 410);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->attributes->get('cli_token');
        if ($token instanceof LocalAccessToken) {
            $this->tokens->revoke($token);
        }

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        $token = $request->attributes->get('cli_token');
        $user = $request->user();
        abort_unless($user instanceof User && $token instanceof LocalAccessToken, 401);

        return response()->json([
            'user' => ['name' => $user->name, 'email' => $user->email],
            'token' => [
                'name' => $token->name,
                'expires_at' => $token->expires_at instanceof CarbonInterface ? $token->expires_at->toIso8601String() : null,
            ],
            'min_version' => config('lifna.cli.min_version'),
        ]);
    }
}
