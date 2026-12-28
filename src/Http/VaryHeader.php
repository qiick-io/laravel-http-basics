<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Http;

use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * @api Lets response middleware add a cache variation while preserving existing variants.
 */
final class VaryHeader
{
    /**
     * Adds one header field name to `Vary` in place. Combines all existing lines
     * into one and deduplicates tokens case-insensitively.
     */
    public static function add(ResponseHeaderBag $headers, string $token): void
    {
        VaryHeaderMerger::add($headers, $token);
    }
}
