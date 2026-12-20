<?php

use App\Models\User;

test('the migration guide separates what works today from what is planned', function (): void {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('sites.migrate'))
        ->assertOk()
        ->assertSee('Move a site to Lifna')
        ->assertSee('Available now')
        ->assertSee('Coming later')
        ->assertSee('ddev push lifna')
        ->assertSee(e(route('sites.create', ['starter' => 'github'])), false);

    $html = (string) $response->getContent();

    // A planned step never offers an action.
    expect(substr_count($html, 'data-migration-step="now"'))->toBe(5)
        ->and(substr_count($html, 'data-migration-step="later"'))->toBe(4);
});

test('the migration guide needs a signed-in person', function (): void {
    $this->get(route('sites.migrate'))->assertRedirect(route('login'));
});

test('the new site form opens on the repository option when asked', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('sites.create', ['starter' => 'github']))
        ->assertOk()
        ->assertSee(route('sites.migrate'), false)
        ->assertSee('name="starter" value="github" class="peer sr-only" checked', false);
});
