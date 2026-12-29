<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\FeatureRequest;
use App\Models\User;
use App\Services\Feedback\CurrentRelease;
use App\Services\Feedback\FeatureRequestService;
use App\Services\Feedback\FeedbackRepository;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The release Lifna runs, the features people can vote on, and asking for a new one. For everyone signed in. */
class WhatsNewController extends Controller
{
    public function __construct(
        private readonly FeedbackRepository $repository,
        private readonly FeatureRequestService $requests,
    ) {}

    public function index(CurrentRelease $release, #[CurrentUser] User $user): View
    {
        $feedback = $this->repository->enabled();

        return view('whats-new.index', [
            'tag' => $release->tag(),
            'commit' => $release->shortCommit(),
            'checked' => $release->checked(),
            'releases' => $release->history(),
            'feedback' => $feedback,
            'features' => $feedback ? $this->requests->ranked($user) : [],
            'requests' => $feedback ? FeatureRequest::where('user_id', $user->id)->latest('id')->limit(5)->get() : collect(),
            'repository' => $this->repository,
        ]);
    }

    public function vote(int $issue, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->repository->enabled(), 404);
        if (! $this->repository->hasFeature($issue)) {
            return redirect()->route('whats-new')->with('error', 'That feature is no longer open for votes.');
        }
        $this->requests->vote($user, $issue);

        return redirect()->to(route('whats-new') . '#feature-' . $issue);
    }

    public function withdrawVote(int $issue, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->repository->enabled(), 404);
        $this->requests->withdrawVote($user, $issue);

        return redirect()->to(route('whats-new') . '#feature-' . $issue);
    }

    public function create(): View
    {
        abort_unless($this->repository->enabled(), 404);

        return view('whats-new.request');
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($this->repository->enabled(), 404);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'details' => ['required', 'string', 'max:5000'],
        ]);
        $this->requests->submit($user, $validated['title'], $validated['details']);

        return redirect()->route('whats-new')->with('success', 'Thanks, your request has been sent. You can follow it here.');
    }
}
