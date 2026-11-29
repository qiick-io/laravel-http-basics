<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;

/**
 * @api Default credential bucket resolver until the product binds a real implementation.
 */
final class NullCredentialBucketResolver implements CredentialBucketResolverContract
{
    public function bucket(Request $request): ?string
    {
        return null;
    }
}
