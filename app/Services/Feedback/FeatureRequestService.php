<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\User;
use App\Notifications\FeatureRequestedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class FeatureRequestService
{
    public function __construct(private readonly FeedbackRepository $repository) {}

    /** @return list<array{number: int, title: string, summary: string, url: string, votes: int, voted: bool}>|null Most votes first. Null when the list can't be read. */
    public function ranked(User $user): ?array
    {
        $features = $this->repository->features();
        if ($features === null) {
            return null;
        }

        $votes = FeatureVote::query()->selectRaw('issue_number, count(*) as total')->groupBy('issue_number')->pluck('total', 'issue_number');
        $mine = FeatureVote::where('user_id', $user->id)->pluck('issue_number')->flip();

        return array_values(collect($features)
            ->map(fn (array $feature): array => [
                ...$feature,
                'votes' => is_numeric($total = $votes->get($feature['number'])) ? (int) $total : 0,
                'voted' => $mine->has($feature['number']),
            ])
            ->sortBy([['votes', 'desc'], ['number', 'asc']])
            ->all());
    }

    public function vote(User $user, int $issue): void
    {
        FeatureVote::createOrFirst(['user_id' => $user->id, 'issue_number' => $issue]);
    }

    public function withdrawVote(User $user, int $issue): void
    {
        FeatureVote::where('user_id', $user->id)->where('issue_number', $issue)->delete();
    }

    public function submit(User $user, string $title, string $details): FeatureRequest
    {
        $request = FeatureRequest::create(['user_id' => $user->id, 'title' => $title, 'details' => $details]);

        try {
            Notification::route('mail', config('lifna.support.notification_email'))->notify(new FeatureRequestedNotification($request));
        } catch (\Throwable $e) {
            // The request is saved and counted in the admin menu, so a mail problem must not look like a lost request.
            Log::warning('Feature request email failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }

        return $request;
    }

    /** Ties a request to a public issue, which the Lifna team writes themselves, and counts the member's vote for it. */
    public function linkToIssue(FeatureRequest $request, int $issue, ?string $reply): void
    {
        // An issue written a moment ago isn't in the cached list yet.
        if (! $this->repository->hasFeature($issue)) {
            $this->repository->forgetFeatures();
        }
        if (! $this->repository->hasFeature($issue)) {
            throw ValidationException::withMessages([
                'issue_number' => "Issue {$issue} isn't an open issue labelled \"" . config()->string('lifna.feedback.label') . '", or GitHub did not answer.',
            ]);
        }

        DB::transaction(function () use ($request, $issue, $reply): void {
            $request->update(['status' => FeatureRequest::STATUS_LISTED, 'issue_number' => $issue, 'reply' => $reply, 'reviewed_at' => now()]);
            FeatureVote::createOrFirst(['user_id' => $request->user_id, 'issue_number' => $issue]);
        });
    }

    public function decline(FeatureRequest $request, ?string $reply): void
    {
        $request->update(['status' => FeatureRequest::STATUS_DECLINED, 'issue_number' => null, 'reply' => $reply, 'reviewed_at' => now()]);
    }
}
