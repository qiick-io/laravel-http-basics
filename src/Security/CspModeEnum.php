<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Security;

/**
 * @api How Content-Security-Policy is emitted. `both` is an explicit opt-in. There is no
 * `off`: a product that cannot enforce yet rolls out with `report-only`, set in its
 * published config, never from env.
 */
enum CspModeEnum: string
{
    case Enforce = 'enforce';
    case ReportOnly = 'report-only';
    case Both = 'both';
}
