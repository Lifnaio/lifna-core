<?php

use Illuminate\Support\Facades\Artisan;

test('maintenance mode renders the branded updating page', function (): void {
    Artisan::call('down', ['--render' => 'errors::503', '--retry' => 15, '--refresh' => 15]);

    try {
        $this->get('/login')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '15')
            ->assertHeader('Refresh', '15')
            ->assertSee("We're shipping an update", false)
            ->assertSee('src="data:image/png;base64,' . base64_encode((string) file_get_contents(public_path('images/lifna-icon-512.png'))), false)
            ->assertDontSee('cdn.tailwindcss.com', false);
    } finally {
        Artisan::call('up');
    }
});
