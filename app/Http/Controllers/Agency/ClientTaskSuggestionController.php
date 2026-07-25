<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Services\ClientTaskAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ClientTaskSuggestionController extends Controller
{
    public function __invoke(Request $request, ClientTaskAiService $clientTaskAi): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 403);

        $agency = $user->ownedAgency()->first() ?? $user->agencies()->firstOrFail();
        $agency->load('sites.environments:id,site_id,name,slug,type,branch,url,status');

        try {
            return response()->json([
                'tasks' => $clientTaskAi->generateTasks($agency),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], $clientTaskAi->configured() ? 502 : 503);
        }
    }
}
