<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Errors;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;

/**
 * @api Builds a shouldRenderJsonWhen-style callback from API route path patterns.
 *
 * Illuminate-only: returns a Closure products pass to their exception JSON gate.
 */
final class ApiRouteJson
{
    /**
     * @param  list<string>  $patterns
     * @return \Closure(Request): bool
     */
    public static function whenCallback(array $patterns): \Closure
    {
        $classifier = new ApiRouteClassifier($patterns);

        return static fn (Request $request): bool => $classifier->isApiRoute($request);
    }
}
