<?php

use App\Models\User;

test('the migration guide lists only steps that work today', function (): void {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('sites.migrate'))
        ->assertOk()
        ->assertSee('Migrate a site')
        ->assertSee('Data and local development')
        ->assertDontSee('data-sites-moving', false)
        ->assertDontSee('Coming later')
        ->assertDontSee('planned')
        ->assertDontSee('shared hosting')
        ->assertSee(e(route('sites.create', ['starter' => 'github'])), false);

    expect(preg_match_all('/<li[^>]*data-migration-step(?!s)/', (string) $response->getContent()))->toBe(4);
});

test('the migration guide needs a signed-in person', function (): void {
    $this->get(route('sites.migrate'))->assertRedirect(route('login'));
});

test('the new site form opens on the repository option when asked', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('sites.create', ['starter' => 'github']))
        ->assertOk()
        ->assertSee(route('sites.migrate'), false)
        ->assertSee('data-starter-option="github"', false)
        ->assertSee('name="starter" value="github"', false);

    $html = (string) $this->actingAs(User::factory()->create())->get(route('sites.create', ['starter' => 'github']))->getContent();
    expect(preg_match('/<input type="radio"[^>]*name="starter" value="github"[^>]*checked/s', $html))->toBe(1);
});
