<?php

use App\Models\Site;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketCreatedNotification;
use Illuminate\Support\Facades\Notification;

test('creating a support ticket emails the configured admin inbox', function () {
    Notification::fake();
    config()->set('lifna.support.notification_email', 'admin@lifna.io');

    $user = User::factory()->create([
        'name' => 'Chris Archer',
        'email' => 'chris@example.com',
    ]);
    $site = Site::factory()->for($user)->create(['name' => 'Calm Drupal']);

    $this->actingAs($user)
        ->post(route('support.store'), [
            'type' => 'deploy_issue',
            'site_id' => $site->id,
            'subject' => 'Deployment is stuck',
            'message' => 'The production deploy has been running for twenty minutes.',
        ])
        ->assertRedirect();

    $ticket = SupportTicket::query()->latest('id')->first();

    Notification::assertSentOnDemand(
        SupportTicketCreatedNotification::class,
        function (SupportTicketCreatedNotification $notification, array $channels, $notifiable) use ($ticket) {
            return $channels === ['mail']
                && $notifiable->routeNotificationFor('mail') === 'admin@lifna.io'
                && $notification->ticket->is($ticket);
        },
    );
});
