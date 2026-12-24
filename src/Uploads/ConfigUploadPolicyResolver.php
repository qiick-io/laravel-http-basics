<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Uploads;

use InvalidArgumentException;
use Qiick\HttpBasics\Contracts\UploadPolicyContract;
use Qiick\HttpBasics\Contracts\UploadPolicyResolverContract;

/**
 * @api Resolves UploadPolicyContract entries from `http-basics.uploads.contexts`.
 */
final class ConfigUploadPolicyResolver implements UploadPolicyResolverContract
{
    /** @var array<string, UploadPolicyContract> */
    private array $policies = [];

    /**
     * @param  array<mixed, mixed>  $contexts
     * @param  array<mixed, mixed>  $defaultMagic
     *
     * @throws InvalidArgumentException for malformed policies, including limits that would otherwise be lifted.
     */
    public function __construct(array $contexts, array $defaultMagic = [])
    {
        $magic = $this->magicSignatures($defaultMagic, 'http-basics.uploads.magic_signatures');

        foreach ($contexts as $context => $config) {
            if (! is_string($context) || $context === '') {
                throw new InvalidArgumentException('http-basics.uploads.contexts must map context names to policy arrays.');
            }

            $key = "http-basics.uploads.contexts.{$context}";

            if (! is_array($config)) {
                throw new InvalidArgumentException("{$key} must be a policy array.");
            }

            $this->policies[$context] = $this->policy($config, $key, $magic);
        }
    }

    public function forContext(string $context): UploadPolicyContract
    {
        return $this->policies[$context] ?? throw new InvalidArgumentException("Unknown upload context [{$context}].");
    }

    /**
     * @param  array<mixed, mixed>  $config
     * @param  array<string, list<string>>  $defaultMagic
     */
    private function policy(array $config, string $key, array $defaultMagic): UploadPolicyContract
    {
        $mode = array_key_exists('content_type_mismatch', $config) ? $config['content_type_mismatch'] : MismatchModeEnum::Reject->value;
        $mode = is_string($mode) ? MismatchModeEnum::tryFrom($mode) : null;

        if ($mode === null) {
            throw new InvalidArgumentException("{$key}.content_type_mismatch must be reject or trust_sniffed.");
        }

        return new ArrayUploadPolicy(
            $this->stringList($config['allowed_extensions'] ?? null, "{$key}.allowed_extensions"),
            $this->stringList($config['allowed_mime_types'] ?? null, "{$key}.allowed_mime_types"),
            $this->limit($config['max_bytes'] ?? null, "{$key}.max_bytes"),
            $this->flag($config, 'allows_svg', $key),
            $mode,
            $this->limit($config['max_uncompressed_ratio'] ?? null, "{$key}.max_uncompressed_ratio"),
            array_key_exists('magic_signatures', $config)
                ? $this->magicSignatures($config['magic_signatures'], "{$key}.magic_signatures")
                : $defaultMagic,
            $this->limit($config['max_uncompressed_bytes'] ?? null, "{$key}.max_uncompressed_bytes"),
            $this->flag($config, 'allows_archives', $key),
        );
    }

    /** @return ($value is null ? null : list<string>) */
    private function stringList(mixed $value, string $key): ?array
    {
        if ($value === null) {
            return null;
        }

        $message = "{$key} must be a list of strings.";

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException($message);
        }

        $strings = [];

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new InvalidArgumentException($message);
            }

            $strings[] = $item;
        }

        return $strings;
    }

    /** Integer strings are useful for application config backed by infrastructure limits. */
    private function limit(mixed $value, string $key): ?int
    {
        if ($value === null) {
            return null;
        }

        $integer = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : $value;

        // A negative limit would refuse every file.
        if (! is_int($integer) || $integer < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer, an integer string, or null.");
        }

        return $integer;
    }

    /** @param  array<mixed, mixed>  $config */
    private function flag(array $config, string $name, string $key): bool
    {
        $value = array_key_exists($name, $config) ? $config[$name] : false;

        if (! is_bool($value)) {
            throw new InvalidArgumentException("{$key}.{$name} must be a boolean.");
        }

        return $value;
    }

    /** @return array<string, list<string>> */
    private function magicSignatures(mixed $magic, string $key): array
    {
        if (! is_array($magic)) {
            throw new InvalidArgumentException("{$key} must map extensions to lists of signatures.");
        }

        $normalized = [];

        foreach ($magic as $extension => $signatures) {
            if (! is_string($extension) || $extension === '' || $signatures === null) {
                throw new InvalidArgumentException("{$key} must map extensions to lists of signatures.");
            }

            $normalized[$extension] = $this->stringList($signatures, "{$key}.{$extension}");
        }

        return $normalized;
    }
}
