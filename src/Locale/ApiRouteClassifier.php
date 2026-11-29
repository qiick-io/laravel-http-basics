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

    /**
     * @deprecated Use {@see isApiRoute()}; the previous name, kept for beta products until 2.0.
     */
    public function isMachineDoor(Request $request): bool
    {
        return $this->isApiRoute($request);
    }
}
