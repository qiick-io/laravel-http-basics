<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Idempotency\IdempotencyRejectionException;

/**
 * @api Renders fleet-shaped JSON for idempotency refusals.
 *
 * Receives the Request so renderers can translate `message` for the active
 * locale. The stable `error` code is never translated.
 */
interface IdempotencyErrorRendererContract
{
    public function render(IdempotencyRejectionException $rejection, Request $request): JsonResponse;
}
