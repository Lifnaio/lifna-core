<?php

namespace App\Http\Controllers;

use App\Services\DeletionService;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $exports = $user->dataExportRequests ?? collect();

        return view('account.index', compact('user'));
    }

    public function requestDeletion(Request $request, DeletionService $deletionService)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'in:DELETE MY ACCOUNT'],
        ]);

        $deletionRequest = $deletionService->requestAccountDeletion($request->user(), $validated['reason'] ?? null);

        return redirect()->route('welcome')
            ->with('success', "Account deletion scheduled. Your data will be removed on {$deletionRequest->scheduled_for->format('d M Y')}. You have been logged out.");
    }
}
