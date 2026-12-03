<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Provisioning\Application\NetworkIpRegistry;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Advisory only; never authorizes or prevents an existing operation. */
final class NetworkIpWarning
{
    public static function forAddress(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        try {
            return app(NetworkIpRegistry::class)->findId($address) === null
                ? ''
                : '⚠️ این آی‌پی قبلاً در بانک آی‌پی ثبت شده است.';
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.lookup_failed', ['exception_type' => $exception::class]);

            return '⚠️ بررسی سابقه آی‌پی فعلاً ممکن نیست.';
        }
    }

    public static function suffix(string $address): string
    {
        $warning = self::forAddress($address);

        return $warning === '' ? '' : "\n\n".$warning;
    }
}
