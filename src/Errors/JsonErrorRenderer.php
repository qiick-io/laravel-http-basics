<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Errors;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\IdempotencyErrorRendererContract;
use Qiick\HttpBasics\Idempotency\IdempotencyRejectionException;
use Qiick\HttpBasics\Locale\LocaleNegotiator;
use Qiick\HttpBasics\Locale\LocaleResolutionData;

/**
 * @api Default fleet JSON shape for idempotency refusals (`message` + `error`).
 *
 * `message` is translated through the package lang files; `error` stays a
 * stable snake_case code.
 */
final class JsonErrorRenderer implements IdempotencyErrorRendererContract
{
    public function __construct(
        private ?string $documentationUrl = null,
        private ?Translator $translator = null,
    ) {}

    public function render(IdempotencyRejectionException $rejection, Request $request): JsonResponse
    {
        $payload = [
            'message' => $this->messageFor($rejection->fleetErrorCode(), $request),
            'error' => $rejection->errorCode(),
        ];

        if ($this->documentationUrl !== null && $this->documentationUrl !== '') {
            $payload['documentation_url'] = $this->documentationUrl;
        }

        return new JsonResponse(
            $payload,
            $rejection->getStatusCode(),
            $rejection->getHeaders(),
        );
    }

    private function messageFor(ErrorCodeEnum $code, Request $request): string
    {
        $key = 'http-basics::idempotency.'.$code->value;
        $resolution = $request->attributes->get(LocaleNegotiator::ATTRIBUTE);
        $locale = $resolution instanceof LocaleResolutionData ? $resolution->locale : $request->getLocale();

        if ($this->translator !== null) {
            $translated = $this->translator->get($key, [], $locale);

            if (is_string($translated) && $translated !== $key) {
                return $translated;
            }
        }

        return $this->fallbackMessage($code);
    }

    private function fallbackMessage(ErrorCodeEnum $code): string
    {
        return match ($code) {
            ErrorCodeEnum::IdempotencyKeyRequired => 'Idempotency-Key header is required.',
            ErrorCodeEnum::IdempotencyKeyInvalid => 'Idempotency-Key header is invalid.',
            ErrorCodeEnum::IdempotencyPayloadMismatch => 'Request payload does not match the original idempotent request.',
            ErrorCodeEnum::IdempotencyInProgress => 'An idempotent request with this key is already in progress.',
            ErrorCodeEnum::IdempotencyNotReplayable => 'The idempotent request completed but cannot be replayed.',
            ErrorCodeEnum::IdempotencyUnavailable => 'Idempotency store is temporarily unavailable.',
            ErrorCodeEnum::IdempotencyUnsupportedMedia => 'Idempotent routes require Content-Type: application/json or application/*+json.',
            ErrorCodeEnum::ValidationFailed => 'The given data was invalid.',
            default => $code->documentation(),
        };
    }
}
