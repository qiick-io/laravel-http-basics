<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

use Illuminate\Http\Request;

/**
 * @api Resolves the idempotency bucket from authenticated server state only.
 *
 * Products bind this to map principals, organisations, or API keys to a stable
 * bucket string. Request input (query `bucket=`, `X-Bucket`, etc.) must never be used.
 */
interface CredentialBucketResolverContract
{
    /**
     * Prefer shapes such as `organisation:<uuid>:key:<uuid>` for a multi-organisation product.
     *
     * Return an identifier of the credential, never the credential itself: the bucket is
     * stored in clear in the record and in cache keys, and the data export returns it.
     */
    public function bucket(Request $request): ?string;
}
