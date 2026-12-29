<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeatureRequest;
use App\Services\Feedback\FeatureRequestService;
use App\Services\Feedback\FeedbackRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminFeatureRequestController extends Controller
{
    public function index(FeedbackRepository $repository): View
    {
        return view('admin.feature-requests.index', [
            'waiting' => FeatureRequest::with('user')->where('status', FeatureRequest::STATUS_NEW)->oldest()->get(),
            'reviewed' => FeatureRequest::with('user')->where('status', '!=', FeatureRequest::STATUS_NEW)->latest('reviewed_at')->paginate(25),
            'repository' => $repository,
        ]);
    }

    public function review(Request $request, FeatureRequest $featureRequest, FeatureRequestService $requests): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:list,decline'],
            'issue_number' => ['nullable', 'required_if:decision,list', 'integer', 'min:1', 'max:4294967295'],
            'reply' => ['nullable', 'string', 'max:1000'],
        ], ['issue_number.required_if' => 'Enter the number of the GitHub issue.']);
        $reply = $validated['reply'] ?? null;

        if ($validated['decision'] === 'list') {
            $requests->linkToIssue($featureRequest, (int) $validated['issue_number'], $reply);

            return redirect()->route('admin.feature-requests.index')->with('success', 'Request linked to issue ' . $validated['issue_number'] . '.');
        }
        $requests->decline($featureRequest, $reply);

        return redirect()->route('admin.feature-requests.index')->with('success', 'Request marked as not planned.');
    }
}
