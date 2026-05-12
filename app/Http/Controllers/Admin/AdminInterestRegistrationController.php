<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InterestRegistration;

class AdminInterestRegistrationController extends Controller
{
    public function index()
    {
        $registrations = InterestRegistration::latest()->paginate(50);

        return view('admin.interest.index', compact('registrations'));
    }
}
