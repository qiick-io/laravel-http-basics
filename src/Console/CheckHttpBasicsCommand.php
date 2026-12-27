<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Console;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\HttpBasics\Config\PackageConfig;
use Qiick\HttpBasics\Config\PackageConfigValidator;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;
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
    public function handle(PackageConfigValidator $validator, PackageConfig $settings, CacheFactory $cacheFactory, IdempotencySchemaService $schema, Router $router): int
    {
        $problems = [];

        if (! extension_loaded('zip')) {
            $this->warn('PHP ext-zip is unavailable. Upload contexts with an archive expansion limit require it.');
        }

        $this->warnIfBucketUnavailable($settings);
        $this->warnAboutIgnoredMethods($settings, $router);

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

    /** The middleware lets every method outside `idempotency.methods` through, even when the route requires a key. */
    private function warnAboutIgnoredMethods(PackageConfig $settings, Router $router): void
    {
        try {
            $handledMethods = $settings->idempotencyMethods();
        } catch (\InvalidArgumentException) {
            // The validator already reported the list.
            return;
        }

        // The HTTP kernel gives the router its middleware groups and aliases.
        $this->getLaravel()->make(HttpKernel::class);

        $ignoredRoutes = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            // Safe methods never need a key, so a route group may cover them on purpose.
            $ignoredMethods = array_diff($route->methods(), $handledMethods, ['GET', 'HEAD', 'OPTIONS']);

            if ($ignoredMethods !== [] && $this->hasIdempotencyMiddleware($router, $route)) {
                $ignoredRoutes[] = implode('|', $ignoredMethods).' '.$route->uri();
            }
        }

        if ($ignoredRoutes !== []) {
            $this->warn(OutputFormatter::escape('The idempotency middleware does nothing on these routes, because http-basics.idempotency.methods does not list their method: '.implode(', ', $ignoredRoutes).'.'));
        }
    }

    private function hasIdempotencyMiddleware(Router $router, Route $route): bool
    {
        try {
            $middlewareNames = $router->gatherRouteMiddleware($route);
        } catch (Throwable) {
            // A route whose controller cannot be loaded is not this command's to report.
            return false;
        }

        foreach ($middlewareNames as $middlewareName) {
            if (is_string($middlewareName) && explode(':', $middlewareName, 2)[0] === HandleIdempotencyMiddleware::class) {
                return true;
            }
        }

        return false;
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

            $this->warnIfCacheNotShared($cache->getStore(), $resource);

            // Both adapters use cache for locks and seals, even when records are in the database.
            if ($storeName === null || $storeName === $this->getLaravel()->make(ConfigRepository::class)->get('cache.default')) {
                $this->warn(OutputFormatter::escape("{$resource} uses the application default cache. cache:clear and optimize:clear can remove idempotency state. Set HTTP_BASICS_IDEMPOTENCY_CACHE_STORE to a dedicated store with separate backing storage."));
            }

            // Both idempotency adapters use cache, including for locks and seals.
            $cache->get('http-basics:check:'.Str::uuid());
        } catch (Throwable) {
            return "{$resource} is unreachable.";
        }

        return null;
    }

    /** Both stores accept reads and locks, so only their class shows that nothing outlives the process. */
    private function warnIfCacheNotShared(Store $store, string $resource): void
    {
        $isUnshared = $store instanceof NullStore
            // Tests run in one process, where the array store works.
            || ($store instanceof ArrayStore && ! $this->getLaravel()->environment('testing'));

        if ($isUnshared) {
            $driver = $store instanceof NullStore ? 'null' : 'array';

            $this->warn(OutputFormatter::escape("{$resource} uses the {$driver} driver, which shares no locks or records between requests. Keyed requests can run twice or answer 503. Use a shared store such as redis or database."));
        }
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
