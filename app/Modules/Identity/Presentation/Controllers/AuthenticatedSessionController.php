<?php

declare(strict_types=1);

namespace App\Modules\Identity\Presentation\Controllers;

use App\Modules\Identity\Application\SuperAdminTrust;
use App\Modules\Identity\Application\TelegramSecondFactor;
use App\Modules\Identity\Application\VerifyTurnstileChallenge;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Telegram\TelegramOidcClient;
use App\Modules\Identity\Presentation\Requests\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class AuthenticatedSessionController
{
    private const CRM_LOGIN_FAILURE_SESSION_KEY = 'identity.crm_login_failure_key';

    private const CRM_LOGIN_FAILURE_THRESHOLD = 3;

    private const CRM_LOGIN_FAILURE_DECAY_SECONDS = 600;

    private const TURNSTILE_ACTION = 'crm_login';

    public function __construct(
        private readonly SuperAdminTrust $superAdminTrust,
        private readonly TelegramOidcClient $telegramOidcClient,
        private readonly TelegramSecondFactor $telegramSecondFactor,
        private readonly VerifyTurnstileChallenge $verifyTurnstileChallenge,
    ) {}

    public function create(Request $request): View
    {
        $showTurnstile = $this->isCrmHost($request) && $this->hasReachedTurnstileThreshold($request);

        if ($showTurnstile && ! $this->verifyTurnstileChallenge->isConfiguredFor($request->getHost())) {
            abort(503);
        }

        return view('identity::login', [
            'showTurnstile' => $showTurnstile,
            'turnstileSiteKey' => $showTurnstile ? config('services.turnstile.site_key') : null,
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $isCrmHost = $this->isCrmHost($request);

        if ($isCrmHost && ! $this->telegramOidcClient->isConfigured()) {
            abort(503);
        }

        $failureKey = $isCrmHost
            ? $this->crmLoginFailureKey($request, (string) $request->validated('email'))
            : null;

        $requiresTurnstile = $failureKey !== null
            && RateLimiter::attempts($failureKey) >= self::CRM_LOGIN_FAILURE_THRESHOLD;

        if ($requiresTurnstile) {
            $request->session()->put(self::CRM_LOGIN_FAILURE_SESSION_KEY, $failureKey);

            if (! $this->verifyTurnstileChallenge->isConfiguredFor($request->getHost())) {
                abort(503);
            }

            if (! $this->verifyTurnstileChallenge->handle(
                $request->validated('cf-turnstile-response'),
                self::TURNSTILE_ACTION,
                $request->getHost(),
            )) {
                throw ValidationException::withMessages([
                    'cf-turnstile-response' => 'تأیید امنیتی ناموفق بود. دوباره تلاش کنید.',
                ]);
            }
        }

        if (Auth::guard('web')->attempt([
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'is_active' => true,
        ]) === false) {
            if ($failureKey !== null) {
                RateLimiter::hit($failureKey, self::CRM_LOGIN_FAILURE_DECAY_SECONDS);
                $request->session()->put(self::CRM_LOGIN_FAILURE_SESSION_KEY, $failureKey);
            }

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match an active account.',
            ]);
        }

        if ($failureKey !== null) {
            RateLimiter::clear($failureKey);
            $request->session()->forget(self::CRM_LOGIN_FAILURE_SESSION_KEY);
        }

        if ($isCrmHost) {
            $user = Auth::guard('web')->user();

            if (! $user instanceof User) {
                $this->invalidateLogin($request);
                abort(403);
            }

            $user->loadMissing('telegramAccount');

            if (! $this->superAdminTrust->eligible($user)) {
                $this->invalidateLogin($request);

                throw ValidationException::withMessages([
                    'email' => 'These credentials do not match an active account.',
                ]);
            }

            $request->session()->regenerate();
            $this->telegramSecondFactor->clear($request->session());
            $request->session()->forget('identity.telegram_oidc_transaction');

            return redirect()->route('crm.telegram.challenge');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('identity.account', absolute: false));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function isCrmHost(Request $request): bool
    {
        return strcasecmp($request->getHost(), (string) config('denagate_crm.host')) === 0;
    }

    private function hasReachedTurnstileThreshold(Request $request): bool
    {
        $failureKey = $request->session()->get(self::CRM_LOGIN_FAILURE_SESSION_KEY);

        return is_string($failureKey)
            && RateLimiter::attempts($failureKey) >= self::CRM_LOGIN_FAILURE_THRESHOLD;
    }

    private function crmLoginFailureKey(Request $request, string $email): string
    {
        return 'identity:crm-login-failed:'.hash(
            'sha256',
            mb_strtolower(trim($email)).'|'.(string) $request->ip(),
        );
    }

    private function invalidateLogin(Request $request): void
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
