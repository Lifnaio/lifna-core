<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InterestRegistration;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AdminInterestRegistrationController extends Controller
{
    public function index(Request $request): View
    {
        $showSpam = $request->boolean('spam');

        $registrations = InterestRegistration::query()
            ->when($showSpam, fn ($query) => $query->spam(), fn ($query) => $query->notSpam())
            ->latest()
            ->paginate(50)
            ->withQueryString();
        $existingUserEmails = User::whereIn('email', $registrations->pluck('email'))
            ->pluck('email')
            ->all();

        return view('admin.interest.index', [
            'registrations' => $registrations,
            'existingUserEmails' => $existingUserEmails,
            'showSpam' => $showSpam,
            'spamCount' => InterestRegistration::spam()->count(),
        ]);
    }

    public function markSpam(InterestRegistration $registration): RedirectResponse
    {
        $registration->forceFill(['spam_at' => now()])->save();

        return redirect()
            ->route('admin.interest')
            ->with('success', "Marked {$registration->email} as spam.");
    }

    public function unmarkSpam(InterestRegistration $registration): RedirectResponse
    {
        $registration->forceFill(['spam_at' => null])->save();

        return redirect()
            ->route('admin.interest', ['spam' => 1])
            ->with('success', "Moved {$registration->email} back to the inbox.");
    }

    public function destroy(InterestRegistration $registration): RedirectResponse
    {
        $wasSpam = $registration->isSpam();
        $registration->delete();

        return redirect()
            ->route('admin.interest', $wasSpam ? ['spam' => 1] : [])
            ->with('success', "Deleted the request from {$registration->email}.");
    }
}
