<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional idempotency table for DatabaseIdempotencyStore.
 *
 * Loaded by default so `php artisan migrate` creates it; a product that publishes
 * it with `php artisan vendor:publish --tag=http-basics-migrations` sets
 * `HTTP_BASICS_MIGRATIONS_LOAD=false` so Laravel does not run it twice.
 * Edited in place until the first release candidate or stable tag.
 */
return new class extends Migration
{
    private const string V2_KEY_HASH_PREFIX = 'v2:sha256:';

    private const int V2_DIGEST_HEX_LENGTH = 64;

    public function up(): void
    {
        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->id();
            // UUIDv7 written by the store and cleared when the row is anonymised.
            $table->uuid('public_id')->nullable()->unique();
            // 255 although the middleware hashes buckets over 128 characters: a longer
            // tagged digest (`sha512:<hex>`) fits without a migration.
            $bucket = $table->string('bucket', 255)->nullable();
            $userId = $table->string('user_id')->nullable()->index();
            $keyHash = $table->string('key_hash', 255);
            // The eraser filters by organisation; index it before 1.0 freezes the table.
            $table->uuid('organisation_id')->nullable()->index();

            // Buckets are opaque identifiers: on PostgreSQL and SQLite they compare byte for
            // byte. MySQL and MariaDB default to a case- and accent-insensitive collation,
            // and even utf8mb4_bin pads trailing spaces, so they need a binary NO PAD one.
            $connection = Schema::getConnection();

            if ($connection instanceof MySqlConnection) {
                $binaryCollation = $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
                $bucket->collation($binaryCollation);
                $userId->collation($binaryCollation);
                $keyHash->collation($binaryCollation);
            }

            $table->uuid('credential_public_id')->nullable()->index();
            // The frozen v2 reader can find unreadable live rows without scanning
            // a bucket. Compute from the hash on every write, including future writers
            // and tombstones. REPLACE is case-sensitive on all supported engines.
            $prefix = self::V2_KEY_HASH_PREFIX;
            $prefixLength = strlen($prefix);
            $hashLength = $prefixLength + self::V2_DIGEST_HEX_LENGTH;
            $digestStart = $prefixLength + 1;
            $digestRemainder = "substr(key_hash, {$digestStart})";

            foreach (str_split('0123456789abcdef') as $hexDigit) {
                $digestRemainder = "replace({$digestRemainder}, '{$hexDigit}', '')";
            }

            $table->boolean('is_v2_key_hash')->storedAs(
                "length(key_hash) = {$hashLength} and substr(key_hash, 1, {$prefixLength}) = '{$prefix}' and {$digestRemainder} = ''"
            );
            // uuid or sf-string, written by the store from the claim context.
            $table->string('key_format', 16);
            $table->string('method', 16);
            $table->string('path', 2048);
            $table->string('fingerprint', 255);
            $table->unsignedSmallInteger('fingerprint_version')->default(2);
            $table->string('lease', 255);
            $table->string('status', 32)->default('in_progress');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->text('headers_json')->nullable();
            // longText: MySQL/MariaDB `text` is only 64 KiB; responses are capped by max_response_bytes.
            $table->longText('body')->nullable();
            // Leaves room for base64 bodies.
            $table->string('body_encoding', 16)->default('utf-8');
            $table->string('request_id', 128)->nullable();
            // W3C trace-id, lowercase hex.
            // Indexed now, empty until the trace-context module fills it: adding an index
            // to a hot table after 1.0 would cost more than carrying it.
            $table->char('trace_id', 32)->nullable()->index();
            // Namespaced keys; never secrets, never tracestate.
            $table->json('metadata')->nullable();
            // Row format, including how headers_json is serialised.
            $table->unsignedSmallInteger('schema_version')->default(1);
            // Every date column is dateTime: MySQL TIMESTAMP stops working in 2038.
            // Stamps are written in UTC by PHP; no column carries a database default.
            $table->dateTime('completed_at')->nullable();
            // A claim always has both stamps: NOT NULL keeps stale detection and
            // retention from silently skipping a row written without one.
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('expires_at');

            $table->unique(['bucket', 'key_hash']);
            $table->index('expires_at');
            $table->index(['bucket', 'is_v2_key_hash', 'expires_at'], 'idempotency_records_bucket_format_expiry_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
    }
};
