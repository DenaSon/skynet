<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use RuntimeException;
use Throwable;

/** The current transfer attempt was stopped before a replacement checkpoint or provider write. */
final class NodeReplacementPreflightFailed extends RuntimeException
{
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        public readonly ?string $hostname = null,
        public readonly ?string $targetId = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
