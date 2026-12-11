<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class AgencyTeamService
{
    public function addSiteManager(Agency $agency, array $attributes): array
    {
        $user = User::where('email', $attributes['email'])->first();
        $temporaryPassword = null;

        if (! $user) {
            $temporaryPassword = $this->temporaryPassword();
            $user = User::create([
                'name' => $attributes['name'],
                'email' => $attributes['email'],
                'password' => Hash::make($temporaryPassword),
                'account_type' => 'customer',
                'company_name' => $agency->name,
                'email_verified_at' => now(),
                'terms_accepted_at' => now(),
                'privacy_accepted_at' => now(),
            ]);

            Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
            $user->assignRole('customer');
        }

        AgencyMembership::updateOrCreate(
            ['agency_id' => $agency->id, 'user_id' => $user->id],
            ['role' => 'admin', 'joined_at' => now()],
        );

        $stripeSynced = $this->syncSeatBilling($agency->fresh(['owner', 'memberships']));

        return [
            'user' => $user,
            'temporary_password' => $temporaryPassword,
            'stripe_synced' => $stripeSynced,
        ];
    }

    public function removeMember(Agency $agency, AgencyMembership $membership): bool
    {
        if ($membership->agency_id !== $agency->id || $membership->user_id === $agency->owner_id) {
            return false;
        }

        $membership->delete();

        return $this->syncSeatBilling($agency->fresh(['owner', 'memberships']));
    }

    public function syncSeatBilling(Agency $agency): bool
    {
        $priceId = config('lifna.agency_seat_stripe_price_id');
        if ($agency->owner?->isBillingExempt() || ! is_string($priceId) || $priceId === '' || ! $agency->owner?->subscribed('default')) {
            return true;
        }

        $seats = $agency->billableTeamSeatCount();

        try {
            $subscription = $agency->owner->subscription('default');
            if (! $subscription) {
                return true;
            }

            if ($seats === 0) {
                if ($subscription->hasPrice($priceId)) {
                    $subscription->removePrice($priceId);
                }

                return true;
            }

            if ($subscription->hasPrice($priceId)) {
                $subscription->updateQuantity($seats, $priceId);
            } else {
                $subscription->addPrice($priceId, $seats);
            }

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function temporaryPassword(): string
    {
        return 'Lifna-' . Str::random(18) . '7!';
    }
}
