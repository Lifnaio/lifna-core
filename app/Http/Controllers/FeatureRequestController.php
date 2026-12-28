<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\FeatureRequest;
use App\Models\User;
use App\Services\Feedback\FeatureBacklog;
use App\Services\Feedback\FeatureRequestService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FeatureRequestController extends Controller
{
    public function __construct(
        private readonly FeatureBacklog $backlog,
        private readonly FeatureRequestService $requests,
    ) {
        abort_unless($this->backlog->enabled(), 404);
    }

    public function index(#[CurrentUser] User $user): View
    {
        return view('feature-requests.index', [
            'features' => $this->requests->ranked($user),
            'mine' => FeatureRequest::where('user_id', $user->id)->latest()->latest('id')->limit(20)->get(),
            'backlog' => $this->backlog,
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'details' => ['required', 'string', 'max:5000'],
        ]);
        $this->requests->submit($user, $validated['title'], $validated['details']);

        return redirect()->route('feature-requests.index')->with('success', 'Request sent. You can follow it under Your requests.');
    }

    public function vote(int $issue, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->backlog->has($issue), 404);
        $this->requests->vote($user, $issue);

        return redirect()->to(route('feature-requests.index') . '#feature-' . $issue);
    }

    public function withdrawVote(int $issue, #[CurrentUser] User $user): RedirectResponse
    {
        $this->requests->withdrawVote($user, $issue);

        return redirect()->to(route('feature-requests.index') . '#feature-' . $issue);
    }
}
