<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use RuntimeException;

final class ArianetIpv4ReviewRequired extends RuntimeException
{
    public function __construct(public readonly int $serverId)
    {
        parent::__construct('A Cloud IPv4 change is awaiting review.');
    }
}
