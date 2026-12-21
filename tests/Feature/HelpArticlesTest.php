<?php

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\HelpArticles;

test('guests are sent to sign in for help articles', function (string $url): void {
    $this->get($url)->assertRedirect('/login');
})->with(['/support/help', '/support/help/deployments']);

test('the support page lists the conversations and every guide', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('support.index'))
        ->assertOk()
        ->assertSee('Guides')
        ->assertSee('Your conversations')
        ->assertSee('No conversations yet');

    foreach (app(HelpArticles::class)->all() as $slug => $article) {
        $response->assertSee($article['title'])->assertSee(route('support.help.show', $slug), false);
    }
});

test('the support page still lists the user\'s tickets', function (): void {
    $user = User::factory()->create();
    SupportTicket::create(['user_id' => $user->id, 'type' => 'general', 'subject' => 'Cache will not clear', 'message' => 'Help']);

    $this->actingAs($user)->get(route('support.index'))
        ->assertOk()
        ->assertSee('Cache will not clear')
        ->assertDontSee('No tickets yet');
});

test('every help article opens', function (string $slug): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('support.help.show', $slug))
        ->assertOk()
        ->assertSee('data-help-article="' . $slug . '"', false)
        ->assertSee(app(HelpArticles::class)->find($slug)['title'])
        ->assertSee(route('support.create'), false);
})->with(fn (): array => array_keys(app(HelpArticles::class)->all()));

test('an unknown article is not found', function (): void {
    $this->actingAs(User::factory()->create())->get('/support/help/not-an-article')->assertNotFound();
});

test('ticket pages still resolve beside the help routes', function (): void {
    $user = User::factory()->create();
    $ticket = SupportTicket::create(['user_id' => $user->id, 'type' => 'general', 'subject' => 'Ticket subject', 'message' => 'Help']);

    $this->actingAs($user)->get(route('support.show', $ticket->id))->assertOk()->assertSee('Ticket subject');
});

test('search ranks title matches first and searches article text', function (): void {
    $articles = app(HelpArticles::class);

    expect(array_key_first($articles->search('domain')))->toBe('domains-and-ssl')
        ->and($articles->search('CNAME'))->toHaveKey('domains-and-ssl')
        ->and($articles->search('queue:run'))->toHaveKey('workers')
        ->and($articles->search('backup restore'))->toHaveKey('backups')
        ->and($articles->search('xyzzy'))->toBe([])
        ->and($articles->search('  '))->toBe([]);
});

test('the help search page shows matching articles', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('support.help.index', ['q' => 'cname']))
        ->assertOk()
        ->assertSee('for “cname”', false)
        ->assertSee(route('support.help.show', 'domains-and-ssl'), false);
});

test('a search with no matches offers a ticket with the query as the subject', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('support.help.index', ['q' => 'xyzzy']))
        ->assertOk()
        ->assertSee('No articles match')
        ->assertSee(route('support.create', ['subject' => 'xyzzy']), false);
});

test('the new ticket form suggests articles for the chosen ticket type', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('support.create', ['type' => 'domain_issue']))
        ->assertOk()
        ->assertSee('These guides might help')
        ->assertSee('data-suggested-for="domain_issue"', false)
        ->assertSee(route('support.help.show', 'domains-and-ssl'), false);
});

test('every suggested article exists', function (): void {
    $articles = app(HelpArticles::class);

    foreach ($articles->suggestionMap() as $slugs) {
        foreach ($slugs as $slug) {
            expect($articles->find($slug))->not->toBeNull();
        }
    }
});

test('articles link to their neighbours in reading order', function (): void {
    $articles = app(HelpArticles::class);
    $first = array_key_first($articles->all());

    expect($articles->neighbours($first)['previous'])->toBeNull()
        ->and($articles->neighbours($first)['next'])->not->toBeNull();
});

test('support conversations show who has the next move', function (): void {
    $user = User::factory()->create();
    $waiting = $user->supportTickets()->create(['subject' => 'Deploy stuck', 'message' => 'It hangs.', 'type' => 'deploy_issue', 'status' => 'open']);
    $replied = $user->supportTickets()->create(['subject' => 'Domain question', 'message' => 'How?', 'type' => 'domain_issue', 'status' => 'waiting_user']);
    $replied->replies()->create(['user_id' => User::factory()->create()->id, 'message' => 'Try again now.', 'is_staff' => true]);

    $this->actingAs($user)->get(route('support.index'))
        ->assertOk()
        ->assertSee('data-support-tickets', false)
        ->assertSeeInOrder(['Domain question', 'Lifna replied', 'Lifna Support'])
        ->assertSee('Waiting for Lifna');

    $this->actingAs($user)->get(route('support.show', $replied->id))
        ->assertOk()
        ->assertSee('Try again now.')
        ->assertSee('Lifna replied');

    expect($waiting->customerStatus())->toBe(['Waiting for Lifna', 'neutral'])
        ->and($waiting->queueStatus()[0])->toBe('Waiting for Lifna')
        ->and($replied->queueStatus()[0])->toBe('Waiting for customer');
});
