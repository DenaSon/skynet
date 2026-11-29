<?php

declare(strict_types=1);

namespace App\Interfaces\Web\CRM;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\RecordIdentityAudit;
use App\Modules\Identity\Application\TelegramOidcAuthentication;
use App\Modules\Identity\Application\TelegramSecondFactor;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Telegram\TelegramOidcClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

final readonly class TelegramAuthenticationController
{
    public function __construct(
        private AssertCatalogManagementAccess $assertCatalogManagementAccess,
        private TelegramOidcAuthentication $telegramOidcAuthentication,
        private TelegramOidcClient $telegramOidcClient,
        private TelegramSecondFactor $telegramSecondFactor,
        private RecordIdentityAudit $recordIdentityAudit,
    ) {}

    public function challenge(Request $request): View|RedirectResponse
    {
        $actor = $this->trustedActor();

        if ($this->alreadyVerified($request, $actor)) {
            return redirect()->route('crm.dashboard');
        }

        abort_unless($this->telegramOidcClient->isConfigured(), 503);

        return view('crm.telegram-challenge');
    }

    public function status(Request $request): JsonResponse
    {
        $actor = $this->trustedActor();
        $verified = $this->alreadyVerified($request, $actor);

        return response()->json([
            'verified' => $verified,
            'redirect' => $verified ? route('crm.dashboard') : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request): RedirectResponse
    {
        $actor = $this->trustedActor();

        if ($this->alreadyVerified($request, $actor)) {
            return redirect()->route('crm.dashboard');
        }

        abort_unless($this->telegramOidcClient->isConfigured(), 503);

        $redirectUri = route('crm.telegram.callback');
        $authorization = $this->telegramOidcAuthentication->begin(
            $request->session(),
            $redirectUri,
            (int) $actor->getKey(),
        );

        Log::info('crm.telegram_oidc.started');

        return redirect()->away($authorization->authorizationUrl);
    }

    public function callback(Request $request): RedirectResponse
    {
        $actor = $this->trustedActor();
        $redirectUri = route('crm.telegram.callback');
        $state = $request->query('state');
        $code = $request->query('code');

        Log::info('crm.telegram_oidc.callback_received', [
            'has_state' => is_string($state) && $state !== '',
            'has_code' => is_string($code) && $code !== '',
            'provider_error' => $request->query('error') !== null,
        ]);

        try {
            $identity = $this->telegramOidcAuthentication->complete(
                $request->session(),
                (int) $actor->getKey(),
                is_string($state) ? $state : null,
                $request->query('error') === null && is_string($code) ? $code : null,
                $redirectUri,
            );
        } catch (\Throwable $exception) {
            Log::warning('crm.telegram_oidc.failed', [
                'reason' => 'exchange_or_verification_failed',
                'exception_type' => $exception::class,
            ]);

            return $this->retry();
        }

        if ($identity === null) {
            Log::warning('crm.telegram_oidc.failed', ['reason' => 'invalid_or_consumed_transaction']);

            return $this->retry();
        }

        // Re-check the current account and its Telegram link after the external redirect.
        $this->assertCatalogManagementAccess->handle((int) $actor->getKey());
        $freshActor = User::query()->with('telegramAccount')->find((int) $actor->getKey());

        if ($freshActor === null
            || $freshActor->telegramAccount === null
            || ! hash_equals((string) $freshActor->telegramAccount->telegram_user_id, $identity->telegramUserId)) {
            Log::warning('crm.telegram_oidc.failed', ['reason' => 'linked_account_mismatch']);

            return $this->retry();
        }

        $this->recordIdentityAudit->handle(
            $freshActor,
            'telegram_oidc.verified',
            'user',
            (int) $freshActor->getKey(),
            ['client' => 'crm', 'factor' => 'telegram'],
        );

        $request->session()->regenerate();
        $this->telegramSecondFactor->markVerifiedFor($request->session(), (int) $freshActor->getKey(), $identity->telegramUserId);

        Log::info('crm.telegram_oidc.verified');

        return redirect()->intended(route('crm.dashboard'));
    }

    private function alreadyVerified(Request $request, User $actor): bool
    {
        $telegramUserId = $actor->telegramAccount?->telegram_user_id;

        return is_numeric($telegramUserId)
            && $this->telegramSecondFactor->isVerifiedFor(
                $request->session(),
                (int) $actor->getKey(),
                (string) $telegramUserId,
            );
    }

    private function trustedActor(): User
    {
        $actorUserId = Auth::guard('web')->id();

        abort_unless(is_numeric($actorUserId) && (int) $actorUserId > 0, 403);

        $this->assertCatalogManagementAccess->handle((int) $actorUserId);

        return User::query()->with('telegramAccount')->findOrFail((int) $actorUserId);
    }

    private function retry(): RedirectResponse
    {
        return redirect()->route('crm.telegram.challenge')->with(
            'telegram_auth_error',
            'تأیید تلگرام انجام نشد. دوباره تلاش کنید.',
        );
    }
}
