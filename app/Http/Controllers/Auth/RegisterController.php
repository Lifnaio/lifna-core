<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class RegisterController extends Controller
{
    public function showForm()
    {
        return view('auth.register');
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'account_type' => ['required', 'in:customer,agency'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'terms_accepted' => ['accepted'],
            'privacy_accepted' => ['accepted'],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'account_type' => $validated['account_type'],
            'company_name' => $validated['company_name'] ?? null,
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
        ]);

        $user->assignRole($validated['account_type'] === 'agency' ? 'agency' : 'customer');

        // Record consent timestamps for GDPR audit trail
        $user->recordConsent('terms', '1.0');
        $user->recordConsent('privacy', '1.0');

        if ($request->boolean('marketing_consent')) {
            $user->update(['marketing_consent' => true, 'marketing_consent_at' => now()]);
            $user->recordConsent('marketing', '1.0');
        }

        // Create agency if account type is agency
        if ($validated['account_type'] === 'agency') {
            $agencyName = $validated['company_name'] ?? $validated['name'] . "'s Agency";
            $agency = Agency::create([
                'owner_id' => $user->id,
                'name' => $agencyName,
                'slug' => $this->generateAgencySlug($agencyName),
                'email' => $validated['email'],
            ]);

            $agency->memberships()->create([
                'user_id' => $user->id,
                'role' => 'owner',
                'joined_at' => now(),
            ]);
        }

        Auth::login($user);

        return redirect()->route('dashboard')->with('success', 'Welcome to Lifna! Create your first site to get started.');
    }

    private function generateAgencySlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $i = 1;
        while (Agency::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
}
