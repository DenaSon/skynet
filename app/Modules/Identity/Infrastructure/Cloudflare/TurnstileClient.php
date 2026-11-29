<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Cloudflare;

use Illuminate\Support\Facades\Http;
use Throwable;

final class TurnstileClient
{
    private const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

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

    /**
     * @return array<string, mixed>|null
     */
    public function siteverify(string $token): ?array
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->post(self::SITEVERIFY_URL, [
                    'secret' => config('services.turnstile.secret'),
                    'response' => $token,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $result = $response->json();

            return is_array($result) ? $result : null;
        } catch (Throwable) {
            return null;
        }
    }
}
