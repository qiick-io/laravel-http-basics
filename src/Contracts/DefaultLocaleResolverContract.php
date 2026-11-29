<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

/** @api */
interface DefaultLocaleResolverContract
{
    public function resolve(): string;
}
