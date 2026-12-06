<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

/**
 * @api Resolves the UploadPolicyContract for a named context.
 */
interface UploadPolicyResolverContract
{
    public function forContext(string $context): UploadPolicyContract;
}
