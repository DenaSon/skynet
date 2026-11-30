<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use RuntimeException;

/** The current transfer attempt was stopped before a replacement checkpoint or provider write. */
final class NodeReplacementPreflightFailed extends RuntimeException {}
