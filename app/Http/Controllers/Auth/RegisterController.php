<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class RegisterController extends Controller
{
    public function showForm()
    {
        return redirect()->route('interest.create');
    }

    public function register(Request $request)
    {
        return redirect()->route('interest.create');
    }
}
