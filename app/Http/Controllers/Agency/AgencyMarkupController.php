<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Models\AgencyDiscountApplication;
use App\Models\Site;
use Illuminate\Http\Request;

class AgencyMarkupController extends Controller
{
    public function setMarkup(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();

        $agency = $request->user()->ownedAgency;
        if (! $agency || $site->agency_id !== $agency->id) {
            abort(403);
        }

        $basePricePence = config()->integer('lifna.base_price_pence');
        $validated = $request->validate([
            'client_price_pence' => ['required', 'integer', "min:{$basePricePence}"],
        ]);

        $clientPricePence = (int) $validated['client_price_pence'];
        $markupPence = $clientPricePence - $basePricePence;

        $site->update([
            'agency_markup' => [
                'price_pence' => $clientPricePence,
                'markup_pence' => $markupPence,
                'base_pence' => $basePricePence,
            ],
        ]);

        return back()->with('success', sprintf(
            'Client price set to £%.2f/month (markup: £%.2f/month).',
            $clientPricePence / 100,
            $markupPence / 100,
        ));
    }

    public function applyForDiscount(Request $request)
    {
        $agency = $request->user()->ownedAgency;
        if (! $agency) {
            abort(403);
        }

        if (! $agency->isEligibleForDiscount()) {
            return back()->withErrors(['error' => 'You need 10+ active paying sites to apply for a discount.']);
        }

        if ($agency->discountApplications()->where('status', 'pending')->exists()) {
            return back()->withErrors(['error' => 'You already have a pending discount application.']);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        AgencyDiscountApplication::create([
            'agency_id' => $agency->id,
            'submitted_by' => $request->user()->id,
            'notes' => $validated['notes'] ?? null,
            'active_site_count' => $agency->activePayingSites()->count(),
            'status' => 'pending',
        ]);

        $agency->update(['discount_status' => 'applied']);

        return back()->with('success', 'Discount application submitted. We will review it shortly.');
    }
}
