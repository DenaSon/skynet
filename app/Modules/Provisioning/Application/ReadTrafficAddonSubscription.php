<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Infrastructure\Remnawave\CreateRemnawaveUser;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveUserSnapshot;
use DateTimeImmutable;
use InvalidArgumentException;

/** Credential-free GET for a bounded, unexpired, owner-verified service. */
final readonly class ReadTrafficAddonSubscription
{
    public function __construct(private ActiveSubscriptionAccess $access) {}

    public function handle(SubscriptionViewer $viewer, int $orderId, string $expectedSquadUuid, int $extraBytes): ?SubscriptionUsage
    {
        return $this->access->read(
            $viewer, $orderId,
            static function (RemnawaveUserSnapshot $remote) use ($expectedSquadUuid, $extraBytes): ?SubscriptionUsage {
                if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D', $remote->expireAt) !== 1) {
                    return null;
                }
                $expiry = new DateTimeImmutable($remote->expireAt);
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors !== false || $extraBytes <= 0 || $remote->trafficLimitBytes <= 0
                    || $remote->trafficLimitStrategy !== 'NO_RESET'
                    || $remote->activeInternalSquadUuids !== [strtolower($expectedSquadUuid)]
                    || $expiry <= now()
                    || ($remote->status !== 'ACTIVE' && ($remote->status !== 'LIMITED'
                        || $remote->usedTrafficBytes < $remote->trafficLimitBytes))
                    || $extraBytes > PHP_INT_MAX - $remote->trafficLimitBytes) {
                    return null;
                }

                $target = $remote->trafficLimitBytes + $extraBytes;
                if ($target <= $remote->usedTrafficBytes) {
                    return null;
                }

                try {
                    CreateRemnawaveUser::validateLimit($target);
                } catch (InvalidArgumentException) {
                    return null;
                }

                return new SubscriptionUsage(
                    expireAt: $remote->expireAt,
                    usedBytes: $remote->usedTrafficBytes,
                    limitBytes: $remote->trafficLimitBytes,
                    status: $remote->status,
                );
            },
            requireUsable: false,
        );
    }
}
