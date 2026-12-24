<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Tests\Support;

use Illuminate\Routing\Controller;

/** Gathering its middleware throws, because the container cannot build it. */
final class UnresolvableController extends Controller
{
    public function __construct(public readonly string $value) {}
}
