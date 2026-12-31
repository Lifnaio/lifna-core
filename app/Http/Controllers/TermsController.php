<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Legal\ServiceCommitments;
use App\Services\Legal\TermsAcceptance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TermsController extends Controller
{
    public function __construct(private readonly TermsAcceptance $terms) {}

    public function show(Request $request, ServiceCommitments $commitments): View|RedirectResponse
    {
        $user = $this->signedInUser($request);
        if (! $this->terms->isOutstanding($user)) {
            return to_route('account.show');
        }

        return view('account.terms', [
            'version' => $this->terms->version(),
            'deadline' => $this->terms->deadline($user),
            'returning' => $user->hasAcceptedTerms(),
            'levels' => $commitments->serviceLevels(),
        ]);
    }

    public function accept(Request $request): RedirectResponse
    {
        // The version comes from the page they read, so terms published in the meantime are never accepted unseen.
        $request->validate([
            'terms_accepted' => ['accepted'],
            'version' => ['required', Rule::in([$this->terms->version()])],
        ], [
            'terms_accepted.accepted' => 'Tick the box to agree to the terms.',
            'version.in' => 'The terms have changed since you opened this page. Read the new version, then agree.',
        ]);
        $this->terms->record($this->signedInUser($request));

        return redirect()->intended(route('sites.index'))->with('success', 'Thanks. Your agreement to the terms is recorded.');
    }
}
