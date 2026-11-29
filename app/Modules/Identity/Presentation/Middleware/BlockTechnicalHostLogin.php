<?php

declare(strict_types=1);

namespace App\Modules\Identity\Presentation\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BlockTechnicalHostLogin
{
    private const BLOCKED_HOSTS = [
        'xdeploy.ir',
        'www.xdeploy.ir',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array(strtolower($request->getHost()), self::BLOCKED_HOSTS, true)) {
            abort(404);
        }

        return $next($request);
    }
}
