<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Console;

use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Config\PackageConfig;
use Qiick\HttpBasics\Config\PackageConfigValidator;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;
use Qiick\HttpBasics\Idempotency\NullCredentialBucketResolver;
use Qiick\HttpBasics\Services\IdempotencySchemaService;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * @internal Checks the configuration and the selected idempotency backends
 * during deployment, before a request needs them.
 */
final class CheckHttpBasicsCommand extends Command
{
    protected $signature = 'http-basics:check';

    protected $description = 'Check HTTP Basics configuration and idempotency stores';

    /** Reads the configured stores without creating an idempotency record. */
    public function handle(PackageConfigValidator $validator, PackageConfig $settings, CacheFactory $cacheFactory, IdempotencySchemaService $schema): int
    {
        $problems = [];

        if (! extension_loaded('zip')) {
            $this->warn('PHP ext-zip is unavailable. Upload contexts with an archive expansion limit require it.');
        }

        $this->warnIfBucketUnavailable($settings);

        foreach ($validator->problems() as $problem) {
            $problems[] = $problem->getMessage();
        }

        $problems = array_filter([
            ...$problems,
            $this->cacheProblem($settings, $cacheFactory),
            ...$this->databaseProblems($settings, $schema),
        ], static fn (?string $problem): bool => $problem !== null);

        if ($problems === []) {
            $this->info('HTTP Basics configuration and stores are ready.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error(OutputFormatter::escape(str_replace(["\r", "\n"], ' ', $problem)));
        }

        return self::FAILURE;
    }

    private function warnIfBucketUnavailable(PackageConfig $settings): void
    {
        if ($settings->value('idempotency.anonymous.enabled') === true) {
            return;
        }

        try {
            $resolver = $this->getLaravel()->make(CredentialBucketResolverContract::class);
        } catch (Throwable) {
            $this->warn('The idempotency credential bucket resolver could not be resolved by this command.');

            return;
        }

        if ($resolver instanceof NullCredentialBucketResolver) {
            $this->warn('No idempotency bucket resolver is configured and anonymous idempotency is disabled. To accept keyed requests, bind CredentialBucketResolverContract or enable anonymous idempotency for public writes.');
        }
    }

    private function cacheProblem(PackageConfig $settings, CacheFactory $cacheFactory): ?string
    {
        try {
            $storeName = $settings->optionalString('idempotency.cache_store');
        } catch (\InvalidArgumentException) {
            // The validator already reported the type error.
            return null;
        }

        $resource = 'http-basics.idempotency.cache_store ('.($storeName ?? 'default').')';

        try {
            $cache = $cacheFactory->store($storeName);

            if (! $cache instanceof CacheRepository || ! $cache->getStore() instanceof LockProvider) {
                return "{$resource} must be an Illuminate cache repository with atomic locks.";
            }

            // Both idempotency adapters use cache, including for locks and seals.
            $cache->get('http-basics:check:'.Str::uuid());
        } catch (Throwable) {
            return "{$resource} is unreachable.";
        }

        return null;
    }

    /** @return list<string> */
    private function databaseProblems(PackageConfig $settings, IdempotencySchemaService $schema): array
    {
        if ($settings->value('idempotency.store') !== 'database' && $settings->value('migrations.load') !== true) {
            return [];
        }

        try {
            $connection = $settings->optionalString('idempotency.database.connection');
        } catch (\InvalidArgumentException) {
            // The validator already reported the type error.
            return [];
        }

        $table = IdempotencyRecord::TABLE_NAME;

        try {
            $problems = $schema->problems(DB::connection($connection)->getSchemaBuilder());
        } catch (Throwable) {
            $resource = ($connection ?? 'default').'.'.$table;

            return ["idempotency table ({$resource}) is unreachable."];
        }

        if ($problems !== []) {
            $problems[] = 'Apply the current HTTP Basics migration on the idempotency connection. For a beta database, recreate the package table as described in UPGRADING.md (Upgrading from a beta).';
        }

        return $problems;
    }
}
