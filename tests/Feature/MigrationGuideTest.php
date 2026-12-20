<?php

use App\Models\User;

test('the migration guide lists only steps that work today', function (): void {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('sites.migrate'))
        ->assertOk()
        ->assertSee('Move a site to Lifna')
        ->assertSee('ddev push lifna')
        ->assertDontSee('Coming later')
        ->assertDontSee('planned')
        ->assertSee(e(route('sites.create', ['starter' => 'github'])), false);

    expect(preg_match_all('/<li[^>]*data-migration-step(?!s)/', (string) $response->getContent()))->toBe(5);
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
