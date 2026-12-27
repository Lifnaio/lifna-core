<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInterestRegistrationRequest;
use App\Models\InterestRegistration;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;

class InterestRegistrationController extends Controller
{
    public function create(): View
    {
        return view('interest.create');
    }

    public function store(StoreInterestRegistrationRequest $request)
    {
        $registration = InterestRegistration::create($request->validated());

        Log::info('Interest registration received', [
            'interest_registration_id' => $registration->id,
            'account_type' => $registration->account_type,
        ]);

        return redirect()->route('interest.thanks');
    }

    public function thanks(): View
    {
        return view('interest.thanks');
    }
}
