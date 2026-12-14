<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Testing;

use Qiick\HttpBasics\Contracts\SupportedLocalesContract;

/** @api */
final class ArraySupportedLocales implements SupportedLocalesContract
{
    /**
     * @param  list<string>  $locales
     */
    public function __construct(
        private array $locales,
    ) {}

    public function all(): array
    {
        return $this->locales;
    }
}
