<?php

/*
 * Maintenance mode (php artisan down; the guided upgrade's quiet step, install.sh upgrade) says that
 * an upgrade is in progress, in the visitor's language; any other 503 stays neutral. /up stays
 * green meanwhile, so a load balancer keeps the host.
 */

it('says an upgrade is in progress while the site is in maintenance mode, and keeps /up green', function (): void {
    app()->maintenanceMode()->activate(['retry' => 60]);

    try {
        $this->get('/')->assertStatus(503)->assertSee('Upgrade in progress')->assertSee('will be back in a few minutes');
        $this->get('/up')->assertOk();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps any other 503 neutral', function (): void {
    $page = view('errors.503')->render();

    expect($page)->toContain('Service unavailable', 'not available for a moment')
        ->and($page)->not->toContain('Upgrade in progress');
});
