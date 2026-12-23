<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Billing\Workspaces\OlderPlanMove;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Customers still paying per site, and what moving each would mean. */
class AdminOlderPlanController extends Controller
{
    public function __construct(private readonly OlderPlanMove $moves) {}

    public function index(): View
    {
        return view('admin.older-plans.index', [
            'customers' => $this->moves->customers()->load(['sites' => fn ($sites) => $sites->whereNotIn('billing_status', ['server', 'cancelled'])->orderBy('name')]),
        ]);
    }

    public function show(User $user): View
    {
        return view('admin.older-plans.show', [...$this->moves->preview($user), 'switchedOn' => OlderPlanMove::switchedOn()]);
    }

    public function agree(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['how' => ['required', 'string', 'max:160']], [], ['how' => 'how they agreed']);
        $this->moves->recordAgreement($user, $this->signedInUser($request), $data['how']);

        return to_route('admin.older-plans.show', $user)->with('success', 'Recorded.');
    }

    public function open(Request $request, User $user): RedirectResponse
    {
        $workspace = $this->moves->open($user, $this->signedInUser($request));

        return to_route('admin.older-plans.show', $user)->with('success', "{$workspace->name()} can now start a workspace plan.");
    }
}
