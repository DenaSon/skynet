<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use InvalidArgumentException;

final readonly class RegisterManualNetworkIps
{
    public function __construct(
        private AssertCatalogManagementAccess $access,
        private NetworkIpRegistry $registry,
    ) {}

    /** @return array{new:int,duplicates:int} */
    public function preview(int $actorId, string $addresses): array
    {
        $this->access->handle($actorId);

        return $this->registry->previewManual($this->addresses($addresses));
    }

    /** @return array{added:int,duplicates:int} */
    public function handle(int $actorId, string $status, string $addresses): array
    {
        $this->access->handle($actorId);
        $health = match ($status) {
            'unknown' => NetworkIpRegistry::HEALTH_UNKNOWN,
            'healthy' => NetworkIpRegistry::HEALTH_CLEAR,
            'impaired' => NetworkIpRegistry::HEALTH_LIKELY,
            default => throw new InvalidArgumentException('Invalid manual IP status.'),
        };

        return $this->registry->registerManual($this->addresses($addresses), $health);
    }

    /** @return list<string> */
    private function addresses(string $addresses): array
    {
        if (strlen($addresses) > 4000) {
            throw new InvalidArgumentException('IP input is too long.');
        }
        $items = preg_split('/[ \t\r\n]+/', trim($addresses, " \t\r\n"), -1, PREG_SPLIT_NO_EMPTY);
        if ($items === false) {
            throw new InvalidArgumentException('Invalid IP input.');
        }

        return $items;
    }
}
