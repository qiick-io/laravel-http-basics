<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Contracts;

/** @api */
interface IdGeneratorContract
{
    public function generate(): string;
}
