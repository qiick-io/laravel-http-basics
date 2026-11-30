<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Locale;

use Illuminate\Http\Request;

/** @api */
final readonly class ApiRouteClassifier
{
    /**
     * @param  list<string>  $patterns
     */
    public function __construct(
        private array $patterns,
    ) {}

    public function isApiRoute(Request $request): bool
    {
        return $request->is(...$this->patterns);
    }
}
