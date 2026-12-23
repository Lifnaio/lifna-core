<?php

use App\Models\User;

function supportQueueAdmin(): User
{
    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

test('the support queue opens on conversations waiting for Lifna, oldest first', function (): void {
    $admin = supportQueueAdmin();
    $customer = User::factory()->create(['email' => 'customer@example.com']);
    $older = $customer->supportTickets()->create(['subject' => 'Older question', 'message' => 'm', 'type' => 'general', 'status' => 'open']);
    $older->forceFill(['created_at' => now()->subDay()])->save();
    $customer->supportTickets()->create(['subject' => 'Newer question', 'message' => 'm', 'type' => 'deploy_issue', 'status' => 'in_progress']);
    $customer->supportTickets()->create(['subject' => 'Answered question', 'message' => 'm', 'type' => 'general', 'status' => 'waiting_user']);
    $customer->supportTickets()->create(['subject' => 'Finished question', 'message' => 'm', 'type' => 'general', 'status' => 'closed']);

    $this->actingAs($admin)->get(route('admin.support.index'))
        ->assertOk()
        ->assertSee('data-support-queues', false)
        ->assertSeeInOrder(['Older question', 'Newer question'])
        ->assertSee('A deploy failed')
        ->assertDontSee('Answered question')
        ->assertDontSee('Finished question');

    $this->actingAs($admin)->get(route('admin.support.index', ['queue' => 'customer']))
        ->assertOk()
        ->assertSee('Answered question')
        ->assertSee('Waiting for customer')
        ->assertDontSee('Older question');

    $this->actingAs($admin)->get(route('admin.support.index', ['queue' => 'all']))
        ->assertSee('Finished question')
        ->assertSee('Older question');
});

test('replying from the queue suggests handing the next move to the customer', function (): void {
    $admin = supportQueueAdmin();
    $ticket = User::factory()->create()->supportTickets()->create(['subject' => 'Help', 'message' => 'Please help', 'type' => 'general', 'status' => 'open']);

    $this->actingAs($admin)->get(route('admin.support.show', $ticket->id))
        ->assertOk()
        ->assertSee('Please help')
        ->assertSee('<option value="waiting_user" selected', false);

    $this->actingAs($admin)->post(route('admin.support.reply', $ticket->id), ['message' => 'Done', 'status' => 'waiting_user'])
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe('waiting_user');
});

test('the admin overview lists what needs a person and the Support count', function (): void {
    $admin = supportQueueAdmin();
    User::factory()->create()->supportTickets()->create(['subject' => 'Stuck deploy', 'message' => 'm', 'type' => 'deploy_issue', 'status' => 'open']);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('data-admin-needs', false)
        ->assertSee('1 support conversation waiting for Lifna')
        ->assertSee('Oldest: Stuck deploy', false)
        ->assertSee('1 conversation waiting for Lifna');
});
