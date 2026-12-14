<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Testing;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\TrustedProxyDetectorContract;

/** @api Test double: every connection is a trusted proxy hop. */
final class AlwaysTrustedProxyDetector implements TrustedProxyDetectorContract
{
    public function isTrusted(Request $request): bool
    {
        return true;
    }
}
