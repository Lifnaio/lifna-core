<?php

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\HelpArticles;

test('anyone can read and search the guides without signing in', function (): void {
    $this->get(route('docs.guides.index'))->assertOk()->assertSee('Upgrade PHP');
    $this->get(route('docs.guides.index', ['q' => 'cname']))->assertOk()->assertSee('for “cname”', false);
    $this->get(route('docs.guides.show', 'deployments'))->assertOk()
        ->assertSee('Sign in and the Lifna team can help')
        ->assertDontSee('Your sites');
    $this->get(route('support.index'))->assertRedirect('/login');
});

test('the old addresses inside the app lead to the public guides', function (): void {
    $this->get('/support/help')->assertStatus(301)->assertRedirect('/docs/guides');
    $this->get('/support/help/upgrade-php')->assertStatus(301)->assertRedirect('/docs/guides/upgrade-php');
});

test('every guide reads the same for a visitor and keeps to its public address', function (string $slug): void {
    config()->set('lifna.canonical_url', 'https://cloud.lifna.io');

    $this->get(route('docs.guides.show', $slug))->assertOk()
        ->assertSee('data-help-article="' . $slug . '"', false)
        ->assertSee('<link rel="canonical" href="https://cloud.lifna.io/docs/guides/' . $slug . '">', false);
    $this->get('/sitemap.xml')->assertSee('https://cloud.lifna.io/docs/guides/' . $slug . '</loc>', false);
})->with(fn (): array => array_keys(app(HelpArticles::class)->all()));

test('the support page lists the conversations and every guide', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('support.index'))
        ->assertOk()
        ->assertSee('Guides')
        ->assertSee('Your conversations')
        ->assertSee('No conversations yet');

    foreach (app(HelpArticles::class)->all() as $slug => $article) {
        $response->assertSee($article['title'])->assertSee(route('docs.guides.show', $slug), false);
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

    $this->actingAs($user)->get(route('docs.guides.show', $slug))
        ->assertOk()
        ->assertSee('Your sites')
        ->assertSee('data-help-article="' . $slug . '"', false)
        ->assertSee(app(HelpArticles::class)->find($slug)['title'])
        ->assertSee(route('support.create'), false);
})->with(fn (): array => array_keys(app(HelpArticles::class)->all()));

test('an unknown article is not found', function (): void {
    $this->actingAs(User::factory()->create())->get('/docs/guides/not-an-article')->assertNotFound();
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

test('searching for a common job finds its guide first', function (string $query, string $slug): void {
    expect(array_key_first(app(HelpArticles::class)->search($query)))->toBe($slug);
})->with([
    ['upgrade php', 'upgrade-php'],
    ['services', 'site-services'],
    ['meilisearch', 'site-services'],
    ['create a site', 'create-a-site'],
    ['gitlab', 'connect-a-repository'],
    ['create repository', 'connect-a-repository'],
    ['migrate', 'migrate-a-site'],
    ['resize', 'resize-a-server'],
    ['uptime', 'monitoring'],
    ['2fa', 'account-and-sign-in'],
]);

test('every guide sits in a category, so none is left off the support page', function (): void {
    $articles = app(HelpArticles::class);
    $listed = array_merge(...array_map(fn (array $category): array => array_keys($category['articles']), array_values($articles->byCategory())));

    expect($listed)->toEqualCanonicalizing(array_keys($articles->all()));
    foreach ($articles->byCategory() as $category) {
        expect($category['articles'])->not->toBeEmpty();
    }
});

test('links from one guide to another lead somewhere', function (): void {
    $articles = app(HelpArticles::class);
    $slugs = array_keys($articles->all());
    $html = array_combine($slugs, array_map(fn (string $slug): string => view('support.help.articles.' . $slug)->render(), $slugs));

    foreach ($html as $slug => $body) {
        preg_match_all('~/docs/guides/([a-z-]+)(?:#([a-z-]+))?"~', $body, $links, PREG_SET_ORDER);
        foreach ($links as $link) {
            expect($articles->find($link[1]))->not->toBeNull("{$slug} links to {$link[1]}");
            if (isset($link[2])) {
                expect($html[$link[1]])->toContain('id="' . $link[2] . '"');
            }
        }
    }
});

test('guides never suggest Lifna manages a customer\'s server or offer other providers', function (string $slug): void {
    $body = strip_tags(view('support.help.articles.' . $slug)->render());

    expect($body)->not->toMatch('/managed servers?|servers? Lifna manages|DigitalOcean|\bAWS\b|Google Cloud/i');
})->with(fn (): array => array_keys(app(HelpArticles::class)->all()));

test('the help search page shows matching articles', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('docs.guides.index', ['q' => 'cname']))
        ->assertOk()
        ->assertSee('for “cname”', false)
        ->assertSee(route('docs.guides.show', 'domains-and-ssl'), false);
});

test('a search with no matches offers a ticket with the query as the subject', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('docs.guides.index', ['q' => 'xyzzy']))
        ->assertOk()
        ->assertSee('No guides match')
        ->assertSee(route('support.create', ['subject' => 'xyzzy']), false);
});

test('the new ticket form suggests articles for the chosen ticket type', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('support.create', ['type' => 'domain_issue']))
        ->assertOk()
        ->assertSee('These guides might help')
        ->assertSee('data-suggested-for="domain_issue"', false)
        ->assertSee(route('docs.guides.show', 'domains-and-ssl'), false);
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

test('a guide lists its sections and links to each one', function (string $slug): void {
    $body = app(HelpArticles::class)->body($slug);

    expect($body['headings'])->toHaveCount(substr_count($body['html'], '<h2'));
    $response = $this->actingAs(User::factory()->create())->get(route('docs.guides.show', $slug))->assertOk()->assertSee('On this page');
    foreach ($body['headings'] as $id => $heading) {
        expect(substr_count((string) $response->getContent(), 'id="' . $id . '"'))->toBe(1);
        $response->assertSee('href="#' . $id . '"', false)->assertSee($heading);
    }
})->with(fn (): array => array_keys(app(HelpArticles::class)->all()));

test('a section keeps the link target its guide gives it', function (): void {
    expect(app(HelpArticles::class)->body('connect-a-repository')['headings'])->toHaveKey('gitlab', 'Use a GitLab project');
});

test('every command in a guide has its own copy button', function (): void {
    $source = view('support.help.articles.upgrade-php')->render();
    $html = app(HelpArticles::class)->body('upgrade-php')['html'];

    preg_match_all('/data-lifna-copy="([^"]+)"/', $html, $buttons);
    expect($buttons[1])->toHaveCount(substr_count($source, '<pre'))
        ->and(array_unique($buttons[1]))->toHaveCount(count($buttons[1]))
        ->and($html)->toContain('<pre id="command-1"')->toContain('composer why-not php 8.5</code>');
});

test('only the topic being read is open in the list of guides', function (): void {
    $content = $this->actingAs(User::factory()->create())->get(route('docs.guides.show', 'upgrade-php'))->assertOk()->getContent();

    preg_match('~<nav aria-label="Guides".*?</nav>~s', (string) $content, $nav);
    preg_match_all('~<details class="group/topic"\s+open\s*>.*?</details>~s', $nav[0], $open);
    expect($open[0])->toHaveCount(1)
        ->and($open[0][0])->toContain('Build and deploy')->toContain('aria-current="page"');
});

test('the services guide leaves the old per-site prices out', function (): void {
    $this->get(route('docs.guides.show', 'site-services'))->assertOk()
        ->assertDontSee('£')
        ->assertSee('href="' . route('pricing') . '"', false);
});
