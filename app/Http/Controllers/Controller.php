<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    use AuthorizesRequests, ValidatesRequests;

    protected function signedInUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * Real secret values, sent only after an authorised reveal; never kept by the browser or a proxy.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function secretResponse(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
