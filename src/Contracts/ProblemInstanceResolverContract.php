<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

use Illuminate\Http\Request;

/**
 * @api Optional URI reference for the RFC 9457 `instance` member.
 */
interface ProblemInstanceResolverContract
{
    public function instance(Request $request, string $errorCode): ?string;
}
