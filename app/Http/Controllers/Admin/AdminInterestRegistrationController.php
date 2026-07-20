<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InterestRegistration;
use App\Models\User;

class AdminInterestRegistrationController extends Controller
{
    public function index()
    {
        $registrations = InterestRegistration::latest()->paginate(50);
        $existingUserEmails = User::whereIn('email', $registrations->pluck('email'))
            ->pluck('email')
            ->all();

        return view('admin.interest.index', ['registrations' => $registrations, 'existingUserEmails' => $existingUserEmails]);
    }
}
