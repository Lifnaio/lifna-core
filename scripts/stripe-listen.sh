#!/usr/bin/env bash
# Run on the host (Mac). Forwards Stripe webhook events to the Lifna app inside DDEV.
# Copy the printed `whsec_...` into .env as STRIPE_WEBHOOK_SECRET, then `ddev restart`.
set -e

if ! command -v stripe >/dev/null 2>&1; then
    echo "Stripe CLI not found. Install with: brew install stripe/stripe-cli/stripe" >&2
    exit 1
fi

exec stripe listen --forward-to https://lifna.ddev.site/stripe/webhook --skip-verify
