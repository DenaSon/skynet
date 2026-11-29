<?php

declare(strict_types=1);

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('denagate_crm.host', 'crm.denagate.ir');
});

it('hides only the shared login endpoints on the public technical host', function (): void {
    $this->get('https://xdeploy.ir/login')->assertNotFound();
    $this->post('https://xdeploy.ir/login', [])->assertNotFound();

    $this->get('https://www.xdeploy.ir/login')->assertNotFound();
    $this->post('https://www.xdeploy.ir/login', [])->assertNotFound();

    $this->get('https://xdeploy.ir/')->assertOk();
});

it('preserves CRM and other web login hosts', function (): void {
    $this->get('https://crm.denagate.ir/login')->assertOk();
    $this->get('https://portal.denagate.ir/login')->assertOk();
});
