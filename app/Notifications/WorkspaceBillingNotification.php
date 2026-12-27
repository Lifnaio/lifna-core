<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\BillingInterval;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class WorkspaceBillingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $lines */
    public function __construct(public string $subject, public array $lines, public string $button) {}

    public static function paymentFailed(Workspace $workspace): self
    {
        return new self("Payment for {$workspace->name()} didn't go through", [
            "We couldn't take the payment for {$workspace->name()}'s Lifna plan. Your sites, backups and security checks carry on as normal.",
            'Update your card, or pay the invoice from the Billing page.',
        ], 'Update your card');
    }

    public static function serverPaymentFailed(Workspace $workspace): self
    {
        return new self("Payment for {$workspace->name()}'s servers didn't go through", [
            "We couldn't take the payment for the servers Lifna runs for {$workspace->name()}. Servers are charged separately from your Lifna plan, including during a trial.",
            'Update your card, or pay the invoice from the Billing page.',
        ], 'Update your card');
    }

    public static function pausing(Workspace $workspace, Carbon $on): self
    {
        return new self("{$workspace->name()}: changes pause on {$on->format('j F')}", [
            "{$workspace->name()}'s Lifna plan is unpaid or has ended.",
            "From {$on->format('j F')} you can't add servers, sites or environments, and pushes no longer deploy by themselves.",
            'Your sites, scheduled jobs, backups, security checks and certificates keep running. Lifna does not delete anything.',
        ], 'Open billing');
    }

    public static function paused(Workspace $workspace): self
    {
        return new self("{$workspace->name()}: changes are paused", [
            "You can't add servers, sites or environments in {$workspace->name()}, and pushes no longer deploy by themselves.",
            'Your sites keep running, and you can still deploy them yourself, download backups and export your data. Pay for a plan to carry on as before.',
        ], 'Open billing');
    }

    public static function trialEnding(Workspace $workspace, Carbon $on, bool $charged, ?string $price = null, BillingInterval $interval = BillingInterval::Month): self
    {
        return new self("Your Lifna trial ends on {$on->format('j F')}", [
            "The trial for {$workspace->name()} ends on {$on->format('j F Y')}.",
            $charged ? "Your card is charged for the first {$interval->value} of your plan that day" . ($price === null ? '' : ": {$price}") . '. Servers are charged separately, as they were during the trial. Cancel before then if you do not want to carry on.' : 'Nothing is charged unless you choose a plan.',
        ], $charged ? 'Review your plan' : 'Choose a plan');
    }

    public static function launchEnding(Workspace $workspace, Carbon $on, string $plan, string $launch, string $full): self
    {
        return new self("Your Lifna plan is {$full} a month from {$on->format('j F')}", [
            "The launch price for {$workspace->name()} ends soon. {$plan} costs {$launch} a month now, and {$full} a month from {$on->format('j F Y')}.",
            'Servers are charged separately, and their price is not affected.',
            'There is nothing to do if you want to carry on. To change or cancel your plan, open billing before then.',
        ], 'Review your plan');
    }

    public static function yearlyRenewal(Workspace $workspace, Carbon $on, string $plan, string $price): self
    {
        return new self("Your Lifna plan renews on {$on->format('j F')} for {$price}", [
            "{$workspace->name()} pays for {$plan} yearly. The next year starts on {$on->format('j F Y')}, and {$price} is charged to your card that day.",
            'Servers are charged separately each month, as they are now.',
            'There is nothing to do if you want to carry on. To cancel, change plan or go back to paying monthly, open billing before then.',
        ], 'Review your plan');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject)->greeting('Hi ' . ($notifiable instanceof User ? $notifiable->name : 'there') . ',');
        foreach ($this->lines as $line) {
            $message->line($line);
        }

        return $message->action($this->button, route('workspace.billing'));
    }
}
