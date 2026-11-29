<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();

    config()->set('denagate_crm.host', 'crm.denagate.ir');
    config()->set('services.telegram_oidc.client_id', 'telegram-client-id');
    config()->set('services.telegram_oidc.client_secret', 'telegram-client-secret');
    config()->set('services.turnstile.site_key', '0x4AAAAAAGX9Hu4h6F-CWmMU');
    config()->set('services.turnstile.secret', 'turnstile-secret');
    config()->set('services.turnstile.hostnames', ['crm.denagate.ir']);
    config()->set('super_admin.telegram_ids', ['997001', '997002']);

    Role::findOrCreate('super-admin', 'web');
});

function crmTurnstileRoot(string $email = 'turnstile-root@example.test'): User
{
    $user = User::factory()->create([
        'email' => $email,
        'password' => 'correct-password',
    ]);
    $user->syncRoles(['super-admin']);

    TelegramAccount::query()->create([
        'user_id' => $user->id,
        'telegram_user_id' => 997001,
    ]);

    return $user;
}

function crmTurnstileFailedLogins(TestCase $test, string $email, int $count = 3): void
{
    for ($attempt = 0; $attempt < $count; $attempt++) {
        $test->post('https://crm.denagate.ir/login', [
            'email' => $email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');
    }
}

it('shows Turnstile only after three failed CRM password attempts', function (): void {
    $email = 'turnstile-threshold@example.test';

    $this->get('https://crm.denagate.ir/login')
        ->assertOk()
        ->assertDontSee('cf-turnstile');

    crmTurnstileFailedLogins($this, $email);

    $this->get('https://crm.denagate.ir/login')
        ->assertOk()
        ->assertSee('cf-turnstile')
        ->assertSee('data-action="crm_login"', false)
        ->assertSee('data-sitekey="0x4AAAAAAGX9Hu4h6F-CWmMU"', false);
});

it('requires a server-verified Turnstile token after the CRM failure threshold', function (): void {
    $email = 'turnstile-required@example.test';

    crmTurnstileFailedLogins($this, $email);

    $this->post('https://crm.denagate.ir/login', [
        'email' => $email,
        'password' => 'wrong-password',
    ])->assertSessionHasErrors('cf-turnstile-response');

    $this->assertGuest('web');
    Http::assertNothingSent();
});

it('accepts a verified CRM login token only for the expected action and hostname', function (): void {
    $user = crmTurnstileRoot();
    crmTurnstileFailedLogins($this, $user->email);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
            'success' => true,
            'action' => 'crm_login',
            'hostname' => 'crm.denagate.ir',
        ]),
    ]);

    $this->post('https://crm.denagate.ir/login', [
        'email' => $user->email,
        'password' => 'correct-password',
        'cf-turnstile-response' => 'fresh-single-use-token',
    ])->assertRedirect('https://crm.denagate.ir/auth/telegram');

    $this->assertAuthenticatedAs($user, 'web');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request['secret'] === 'turnstile-secret'
        && $request['response'] === 'fresh-single-use-token');
});

it('rejects a successful Turnstile response for a different action or hostname', function (): void {
    $email = 'turnstile-mismatch@example.test';
    crmTurnstileFailedLogins($this, $email);

    Http::sequence()
        ->push(['success' => true, 'action' => 'other_action', 'hostname' => 'crm.denagate.ir'])
        ->push(['success' => true, 'action' => 'crm_login', 'hostname' => 'other.example.test']);

    foreach (['wrong-action-token', 'wrong-host-token'] as $token) {
        $this->post('https://crm.denagate.ir/login', [
            'email' => $email,
            'password' => 'wrong-password',
            'cf-turnstile-response' => $token,
        ])->assertSessionHasErrors('cf-turnstile-response');
    }

    $this->assertGuest('web');
});

it('fails closed when Cloudflare Siteverify is unavailable', function (): void {
    $email = 'turnstile-upstream-error@example.test';
    crmTurnstileFailedLogins($this, $email);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([], 503),
    ]);

    $this->post('https://crm.denagate.ir/login', [
        'email' => $email,
        'password' => 'wrong-password',
        'cf-turnstile-response' => 'fresh-single-use-token',
    ])->assertSessionHasErrors('cf-turnstile-response');

    $this->assertGuest('web');
});

it('fails closed when Turnstile is not configured after the CRM failure threshold', function (): void {
    crmTurnstileFailedLogins($this, 'turnstile-unconfigured@example.test');
    config()->set('services.turnstile.secret', null);

    $this->get('https://crm.denagate.ir/login')->assertStatus(503);
});

it('never flashes the Turnstile response into old input', function (): void {
    $this->post('https://crm.denagate.ir/login', [
        'email' => 'invalid-email',
        'password' => 'wrong-password',
        'cf-turnstile-response' => 'unvalidated-token',
    ])->assertSessionHasErrors('email')
        ->assertSessionMissing('_old_input.cf-turnstile-response');

    $email = 'turnstile-no-flash@example.test';
    crmTurnstileFailedLogins($this, $email);

    Http::fake([
        'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
            ->push(['success' => true, 'action' => 'crm_login', 'hostname' => 'crm.denagate.ir'])
            ->push(['success' => false]),
    ]);

    $this->post('https://crm.denagate.ir/login', [
        'email' => $email,
        'password' => 'wrong-password',
        'cf-turnstile-response' => 'verified-but-password-wrong',
    ])->assertSessionHasErrors('email')
        ->assertSessionMissing('_old_input.cf-turnstile-response');

    $this->post('https://crm.denagate.ir/login', [
        'email' => $email,
        'password' => 'wrong-password',
        'cf-turnstile-response' => 'invalid-turnstile-token',
    ])->assertSessionHasErrors('cf-turnstile-response')
        ->assertSessionMissing('_old_input.cf-turnstile-response');
});

it('keeps the shared non-CRM password login independent from Turnstile', function (): void {
    $user = User::factory()->create([
        'email' => 'ordinary-login@example.test',
        'password' => 'correct-password',
    ]);

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'correct-password',
    ])->assertRedirect('/account');

    $this->assertAuthenticatedAs($user, 'web');
    Http::assertNothingSent();
});
