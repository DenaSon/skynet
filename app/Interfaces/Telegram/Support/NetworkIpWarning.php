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
            return self::format(app(NetworkIpRegistry::class)->nodeHistory($address));
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.lookup_failed', ['exception_type' => $exception::class]);

            return '⚠️ بررسی سابقه آی‌پی فعلاً ممکن نیست.';
        }
    }

    /** @param array{count:int,resource:string,assignedAt:string,releasedAt:?string,health:int,checkedAt:?string}|null $history */
    public static function format(?array $history): string
    {
        if ($history === null) {
            return '';
        }

        $health = match ($history['health']) {
            NetworkIpRegistry::HEALTH_CLEAR => 'بدون اختلال محسوس',
            NetworkIpRegistry::HEALTH_POSSIBLE => 'اختلال محتمل',
            NetworkIpRegistry::HEALTH_LIKELY => 'اختلال گسترده در آزمون',
            default => 'نامشخص',
        };

        // This is plain text suitable for both existing HTML and Rich screens.
        // Do not interpolate a resource name or other untrusted provider text.
        return '⚠️ این آی‌پی قبلاً در بانک آی‌پی ثبت شده است. '
            .'دفعات تخصیص: '.$history['count'].' | آخرین تخصیص: '.$history['assignedAt'].' UTC'
            .' | آزادسازی آخرین تخصیص: '.($history['releasedAt'] === null ? 'ثبت نشده' : $history['releasedAt'].' UTC')
            .' | آخرین آزمون: '.$health
            .($history['checkedAt'] === null ? '' : ' ('.$history['checkedAt'].' UTC)')
            .' | ادامه مجاز است.';
    }

    public static function suffix(string $address): string
    {
        $warning = self::forAddress($address);

        return $warning === '' ? '' : "\n\n".$warning;
    }
}
