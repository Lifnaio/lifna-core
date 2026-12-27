<?php

declare(strict_types=1);

test('production upload limits allow DDEV database pushes', function (): void {
    $deployScript = file_get_contents(base_path('scripts/deploy-hetzner.sh'));
    $controller = file_get_contents(app_path('Http/Controllers/Api/DdevEnvironmentController.php'));

    expect($controller)
        ->toContain("'database' => ['required', 'file', 'max:1048576']");

    expect($deployScript)
        ->toContain('client_max_body_size 1024M;')
        ->toContain('cat >/etc/php/8.3/fpm/conf.d/99-lifna-uploads.ini')
        ->toContain('upload_max_filesize = 1024M')
        ->toContain('post_max_size = 1024M')
        ->toContain('Laravel writable directories')
        ->toContain('storage/framework"/{cache,sessions,views}')
        ->toContain('chown -R ${LIFNA_USER}:${PHP_FPM_USER} "${LIFNA_DIR}/storage" "${LIFNA_DIR}/bootstrap/cache"')
        ->toContain('chmod -R ug+rwX "${LIFNA_DIR}/storage" "${LIFNA_DIR}/bootstrap/cache"');
});
