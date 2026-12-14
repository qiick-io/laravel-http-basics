<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

use Illuminate\Http\Request;

/**
 * @api Builds the default Content-Security-Policy when config does not override it.
 */
interface CspPolicyBuilderContract
{
    public function build(Request $request): string;
}
