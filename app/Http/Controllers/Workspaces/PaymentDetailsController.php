<?php

declare(strict_types=1);

namespace App\Http\Controllers\Workspaces;

use App\Exceptions\WorkspaceBillingException;
use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Services\Billing\StripeFailure;
use App\Services\Billing\Workspaces\BillingCountries;
use App\Services\Billing\Workspaces\BillingDetails;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\CurrentTeam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Stripe\Exception\ApiErrorException;

/** The card a workspace pays with, and who its invoices are made out to. For its owners and admins. */
class PaymentDetailsController extends Controller
{
    public function __construct(
        private readonly CurrentTeam $currentTeam,
        private readonly SubscriptionGateway $gateway,
        private readonly WorkspaceSubscriptions $subscriptions,
        private readonly StripeFailure $failure,
    ) {}

    public function update(Request $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'billing_name' => ['required', 'string', 'max:150'],
            'billing_email' => ['required', 'string', 'email', 'max:255'],
            'line1' => ['required', 'string', 'max:200'],
            'line2' => ['nullable', 'string', 'max:200'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'required_if:country,GB,US', 'string', 'max:20'],
            'country' => ['required', 'string', Rule::in(array_keys(BillingCountries::NAMES))],
            'tax_number' => ['nullable', 'string', 'max:40'],
        ], ['postal_code.required_if' => 'Enter a postcode.'], [
            'billing_name' => 'company or name', 'billing_email' => 'invoice email', 'line1' => 'address', 'line2' => 'second address line',
            'city' => 'town or city', 'state' => 'county or state', 'postal_code' => 'postcode', 'tax_number' => 'tax number',
        ]);
        $text = fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

        try {
            $this->gateway->updateBillingDetails($workspace, new BillingDetails(
                name: $text('billing_name'),
                email: $text('billing_email'),
                line1: $text('line1'),
                line2: $text('line2'),
                city: $text('city'),
                state: $text('state'),
                postalCode: $text('postal_code'),
                country: $text('country'),
                taxNumber: BillingCountries::taxNumber($text('country'), $text('tax_number')),
            ));
        } catch (WorkspaceBillingException $e) {
            if ($e->reason !== 'tax_number') {
                throw $e;
            }

            return to_route('workspace.billing')->withInput()->withErrors(['tax_number' => $e->getMessage()]);
        } catch (ApiErrorException $e) {
            return to_route('workspace.billing')->withInput()->with('error', $this->failed($request, $workspace, $e));
        }
        $this->subscriptions->record($workspace, 'billing_details_changed', 'Changed the billing details', $this->signedInUser($request));

        return to_route('workspace.billing')->with('success', 'Billing details saved. Your next invoice uses them.');
    }

    public function startCard(Request $request): JsonResponse
    {
        $workspace = $this->workspace($request);
        try {
            return new JsonResponse(['secret' => $this->gateway->startCardChange($workspace)]);
        } catch (ApiErrorException $e) {
            return new JsonResponse(['message' => $this->failed($request, $workspace, $e)], 502);
        }
    }

    /** Where the browser goes once Stripe has saved the card, straight away or after the bank's own check. */
    public function cardSaved(Request $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $setupId = $request->string('setup_intent')->toString();
        abort_unless(preg_match('/^seti_\w+$/', $setupId) === 1, 404);
        try {
            $saved = $this->gateway->finishCardChange($workspace, $setupId);
        } catch (ApiErrorException $e) {
            return to_route('workspace.billing')->with('error', $this->failed($request, $workspace, $e));
        }
        if (! $saved) {
            return to_route('workspace.billing')->with('error', 'Your card was not saved, so nothing has changed. Please try again.');
        }
        $this->subscriptions->record($workspace, 'card_changed', 'Changed the card', $this->signedInUser($request), "card:{$setupId}");

        return to_route('workspace.billing')->with('success', $workspace->subscription()?->past_due_since === null
            ? 'Card saved. Your plan and servers are charged to it from now on.'
            : 'Card saved. Pay the unpaid invoice below to settle it now.');
    }

    private function workspace(Request $request): Workspace
    {
        $user = $this->signedInUser($request);
        $workspace = $this->currentTeam->workspace($user);
        abort_unless($workspace->roleOf($user)?->canManageMembers() === true, 403);

        return $workspace;
    }

    private function failed(Request $request, Workspace $workspace, ApiErrorException $e): string
    {
        $this->failure->log($e, ['doing' => $request->route()?->getName(), 'workspace' => $workspace->id]);

        return $this->failure->message($e, $this->signedInUser($request));
    }
}
