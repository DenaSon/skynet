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

    /** @param array{count:int,resource:?string,assignedAt:?string,releasedAt:?string,health:int,checkedAt:?string,manualAddedAt?:string,manualHealth?:int}|null $history */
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
        // Only display a bounded safe resource identifier, not provider text.
        $resource = is_string($history['resource']) && preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $history['resource']) === 1
            ? $history['resource'] : 'نامشخص';

        $notice = '⚠️ این آی‌پی قبلاً در بانک آی‌پی ثبت شده است. دفعات تخصیص: '.$history['count'];
        if ($history['count'] > 0) {
            $notice .= ' | آخرین نود: '.$resource
                .' | آخرین تخصیص: '.$history['assignedAt'].' UTC'
                .' | آزادسازی آخرین تخصیص: '.($history['releasedAt'] === null ? 'ثبت نشده' : $history['releasedAt'].' UTC');
        }
        if (isset($history['manualAddedAt'])) {
            $notice .= ' | ثبت دستی: '.$history['manualAddedAt'].' UTC'
                .' | وضعیت اعلامی مدیر: '.self::manualHealth($history['manualHealth'] ?? null);
        }

        return $notice.' | آخرین آزمون: '.$health
            .($history['checkedAt'] === null ? '' : ' ('.$history['checkedAt'].' UTC)')
            .' | ادامه مجاز است.';
    }

    public static function manualHealth(?int $status): string
    {
        return match ($status) {
            NetworkIpRegistry::HEALTH_CLEAR => 'سالم',
            NetworkIpRegistry::HEALTH_LIKELY => 'دارای اختلال',
            default => 'نامشخص',
        };
    }

    public static function suffix(string $address): string
    {
        $warning = self::forAddress($address);

        return $warning === '' ? '' : "\n\n".$warning;
    }
}
