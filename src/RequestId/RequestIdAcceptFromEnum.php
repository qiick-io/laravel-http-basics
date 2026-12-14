<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\RequestId;

/** @api */
enum RequestIdAcceptFromEnum: string
{
    case TrustedProxy = 'trusted_proxy'; // default: keep inbound only if TrustedProxyDetectorContract says so
    case Any = 'any';                   // partner APIs; document spoof risk
    case Never = 'never';               // always generate
}
