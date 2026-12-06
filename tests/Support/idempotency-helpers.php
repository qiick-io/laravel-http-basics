<?php

declare(strict_types=1);

use Qiick\HttpBasics\Idempotency\IdempotencyContextData;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;

/**
 * The plainest claim context, for tests that only care about the key and fingerprint.
 */
function idempotencyContext(): IdempotencyContextData
{
    return new IdempotencyContextData(IdempotencyKeyFormatEnum::Uuid);
}
