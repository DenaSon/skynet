<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\Http;
use Throwable;

final class VerifyTurnstileChallenge
{
    private const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * @param  mixed  $token
     */
    public function handle(mixed $token, string $expectedAction, string $hostname): bool
    {
        if (! is_string($token) || $token === '' || strlen($token) > 2048 || ! $this->isConfiguredFor($hostname)) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(10)
                ->post(self::SITEVERIFY_URL, [
                    'secret' => config('services.turnstile.secret'),
                    'response' => $token,
                ]);

            if (! $response->successful()) {
                return false;
            }

            $result = $response->json();

            return is_array($result)
                && ($result['success'] ?? false) === true
                && ($result['action'] ?? null) === $expectedAction
                && is_string($result['hostname'] ?? null)
                && hash_equals(strtolower($hostname), strtolower($result['hostname']));
        } catch (Throwable) {
            return false;
        }
    }

    public function isConfiguredFor(string $hostname): bool
    {
        $siteKey = config('services.turnstile.site_key');
        $secret = config('services.turnstile.secret');
        $hostnames = config('services.turnstile.hostnames', []);

        return is_string($siteKey)
            && trim($siteKey) !== ''
            && is_string($secret)
            && trim($secret) !== ''
            && is_array($hostnames)
            && in_array(strtolower($hostname), $hostnames, true);
    }
}
