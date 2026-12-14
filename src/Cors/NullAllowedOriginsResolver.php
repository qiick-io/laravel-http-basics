<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Cors;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\AllowedOriginsResolverContract;

/**
 * @api Default resolver that leaves `cors.allowed_origins` unchanged.
 */
final class NullAllowedOriginsResolver implements AllowedOriginsResolverContract
{
    public function origins(Request $request): ?array
    {
        return null;
    }
}
