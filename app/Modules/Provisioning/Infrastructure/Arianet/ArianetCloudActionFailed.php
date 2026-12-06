<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Infrastructure\Arianet;

use RuntimeException;

/** A verified asynchronous action error. Never retain arbitrary provider text. */
final class ArianetCloudActionFailed extends RuntimeException
{
    public const DIAGNOSTICS = [
        'resource_unavailable' => 'resource_unavailable: No public address of this type is free in this datacenter right now.',
        'plan_sold_out' => 'plan_sold_out: Cloud capacity is unavailable.',
        'quota_exceeded' => 'quota_exceeded: Cloud quota is exhausted.',
        'datacenter_closed' => 'datacenter_closed: Datacenter is closed.',
        'datacenter_unavailable' => 'datacenter_unavailable: Datacenter is unavailable.',
        'identity_needed' => 'identity_needed: Account identity verification is required.',
        'insufficient_balance' => 'insufficient_balance: Account balance is insufficient.',
        'not_enough_balance' => 'not_enough_balance: Account balance is insufficient.',
        'locked' => 'locked: Cloud resource is locked.',
        'server_locked' => 'server_locked: Cloud server is locked.',
        'already_attached' => 'already_attached: Cloud resource is already attached.',
        'not_found' => 'not_found: Cloud resource was not found.',
        'forbidden' => 'forbidden: Cloud operation is forbidden.',
        'invalid_input' => 'invalid_input: Cloud input is invalid.',
    ];

    public readonly ?string $providerCode;

    public function __construct(mixed $code)
    {
        $this->providerCode = is_string($code) && isset(self::DIAGNOSTICS[$code]) ? $code : null;
        parent::__construct(self::DIAGNOSTICS[$this->providerCode ?? ''] ?? 'Cloud action reported failure.');
    }
}
