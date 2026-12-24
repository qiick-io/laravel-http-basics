<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The table of Laravel's own cache migration. */
function createCacheTable(): void
{
    Schema::create('cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->bigInteger('expiration')->index();
    });
}
