<?php

namespace App\Http\Controllers;

use App\Services\PasswordPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CompromisedPasswordController extends Controller
{
    public function edit(Request $request)
    {
        if ($request->session()->get('password_change_required') !== true) {
            return redirect()->route('account.show');
        }

        return view('account.password-required');
    }

    public function update(Request $request, PasswordPolicy $passwordPolicy)
    {
        if ($request->session()->get('password_change_required') !== true) {
            return redirect()->route('account.show');
        }

        $validated = $request->validate([
            'password' => $passwordPolicy->rules(extra: ['confirmed']),
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        $request->session()->forget([
            'password_change_required',
            'password_change_required_at',
            'password_change_required_reason',
        ]);
        $request->session()->regenerate();

        $fallback = $request->user()->isAdmin()
            ? route('admin.dashboard')
            : route('sites.index');

        return redirect()->intended($fallback)->with('success', 'Password updated.');
    }
}
