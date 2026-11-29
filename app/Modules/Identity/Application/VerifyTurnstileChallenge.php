<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Cloudflare\TurnstileClient;

final class VerifyTurnstileChallenge
{
    public function __construct(
        private readonly TurnstileClient $client,
    ) {}

    public function handle(mixed $token, string $expectedAction, string $hostname): bool
    {
        if (! is_string($token) || $token === '' || strlen($token) > 2048 || ! $this->client->isConfiguredFor($hostname)) {
            return false;
        }

        $result = $this->client->siteverify($token);

        return is_array($result)
            && ($result['success'] ?? false) === true
            && ($result['action'] ?? null) === $expectedAction
            && is_string($result['hostname'] ?? null)
            && hash_equals(strtolower($hostname), strtolower($result['hostname']));
    }

    public function isConfiguredFor(string $hostname): bool
    {
        return $this->client->isConfiguredFor($hostname);
    }
}
