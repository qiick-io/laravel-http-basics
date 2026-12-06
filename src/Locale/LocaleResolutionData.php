<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Locale;

/**
 * @api Outcome of locale negotiation for one request.
 *
 * `$didReadAcceptLanguage` is true when an API route saw a string
 * Accept-Language header (even if it did not win). Middleware uses it for Vary.
 */
final readonly class LocaleResolutionData
{
    public function __construct(
        public string $locale,
        public LocaleSourceEnum $source,
        public bool $didReadAcceptLanguage = false,
    ) {}
}
