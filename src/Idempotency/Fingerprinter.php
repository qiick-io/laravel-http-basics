<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Idempotency;

use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * @api Canonical request fingerprint for idempotency claims.
 *
 * Tagged SHA-256 (`v2:sha256:<hex>`) over method, raw path + canonical query, media type, credential/anonymous
 * bucket, body identity, and optional Accept-Language suffix when API route
 * locale negotiation applies.
 *
 * Query strings are taken from the raw QUERY_STRING when present so repeated keys
 * keep order (`a=1&a=2` ≠ `a=2`), and bracket forms stay distinct (`a[]` ≠ `a`,
 * `a[b]` ≠ `a[c]`). JSON uses `JSON_BIGINT_AS_STRING` and preserves `{}` vs `[]`.
 */
final class Fingerprinter
{
    /**
     * A change to supported material after the 1.0 freeze needs a new version.
     * 1 = method, path, query, canonical JSON body, bucket
     * and the served locale; 2 = the same, with the raw query read as a form (`+` is a
     * space, `%2B` a plus), plus the media type. Non-JSON bodies opted in before
     * 1.0 use a separate body component to keep the JSON material stable.
     */
    public const int VERSION = 2;

    /**
     * @throws JsonException When JSON is invalid or an uploaded file cannot be fingerprinted.
     * @throws PayloadTooLargeException When the body exceeds maxBytes.
     */
    public function fingerprint(
        #[\SensitiveParameter]
        Request $request,
        int $maxBytes,
        string $acceptLanguageSuffix = '',
        string $bucket = '',
        bool $shouldUseJsonBody = true,
    ): string {
        $method = strtoupper($request->getMethod());
        $path = $request->getPathInfo();
        $query = $this->canonicalQueryString($request);
        $pathLine = $path.($query !== '' ? '?'.$query : '');

        $rawBody = $request->getContent();

        if (strlen($rawBody) > $maxBytes) {
            throw new PayloadTooLargeException;
        }

        // `application/json` and `application/merge-patch+json` read the same body differently;
        // a charset parameter does not change the operation.
        $mediaType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

        $canonicalBody = $shouldUseJsonBody
            ? $this->canonicalJsonBody($rawBody)
            : $this->nonJsonBody($request, $rawBody, $mediaType, $maxBytes);

        $material = $method."\n".$pathLine."\n".$mediaType."\n".$bucket."\n".$canonicalBody."\n".$acceptLanguageSuffix;

        return self::versionPrefix().hash('sha256', $material);
    }

    /**
     * PHP parses multipart POST before Laravel sees it, leaving the raw stream
     * empty. Include the parsed fields and uploads, even for requests that also
     * expose raw bytes. The domain prefix prevents a match with old beta records.
     *
     * @throws JsonException|PayloadTooLargeException
     */
    private function nonJsonBody(
        #[\SensitiveParameter]
        Request $request,
        #[\SensitiveParameter]
        string $rawBody,
        string $mediaType,
        int $maxBytes,
    ): string {
        $fields = $request->request->all();
        $fieldBytes = $fields === [] ? 0 : strlen(serialize($fields));
        $remainingBytes = $maxBytes - $fieldBytes;
        $contentLength = filter_var($request->server->get('CONTENT_LENGTH'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if ($remainingBytes < 0 || ($contentLength !== null && $contentLength > $maxBytes)) {
            throw new PayloadTooLargeException;
        }

        $files = $this->uploadedFilesIdentity($request->files->all(), $remainingBytes);
        // A multipart boundary is a transport detail. In the parsed case the file
        // paths and body below contain client values only, never temporary paths.
        $contentType = $mediaType === 'multipart/form-data' && $rawBody === ''
            ? $mediaType
            : $request->headers->get('Content-Type');

        return 'non-json:'.hash('sha256', serialize([$contentType, $rawBody, $fields, $files]));
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<array-key, mixed>
     *
     * @throws JsonException|PayloadTooLargeException
     */
    private function uploadedFilesIdentity(array $files, int &$remainingBytes): array
    {
        $identity = [];

        foreach ($files as $field => $file) {
            // Symfony keeps null entries for unfilled fields in nested file lists.
            $identity[$field] = match (true) {
                is_array($file) => $this->uploadedFilesIdentity($file, $remainingBytes),
                $file === null => null,
                default => $this->uploadedFileIdentity($file, $remainingBytes),
            };
        }

        return $identity;
    }

    /**
     * @return array{string, string, string}
     *
     * @throws JsonException|PayloadTooLargeException
     */
    private function uploadedFileIdentity(mixed $file, int &$remainingBytes): array
    {
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw new JsonException('An uploaded file cannot be fingerprinted.');
        }

        $size = $file->getSize();

        if ($size === false) {
            throw new JsonException('An uploaded file cannot be fingerprinted.');
        }

        $remainingBytes -= $size;

        if ($remainingBytes < 0) {
            throw new PayloadTooLargeException;
        }

        $digest = @hash_file('sha256', $file->getPathname());

        if ($digest === false) {
            throw new JsonException('An uploaded file cannot be fingerprinted.');
        }

        return [$file->getClientOriginalPath(), $file->getClientMimeType(), $digest];
    }

    /**
     * Whether a stored fingerprint is this request's, or null when either value is
     * in a tagged form (`v<n>:…`) other than the current one, which this release
     * cannot compute: the store then neither replays nor re-runs the operation
     * (fail closed). An untagged value is a custom caller's opaque fingerprint and
     * compares byte for byte (docs/stored-formats.md).
     */
    public static function matchesStored(string $requestFingerprint, mixed $storedFingerprint): ?bool
    {
        if (! is_string($storedFingerprint) || ! self::isReadable($storedFingerprint) || ! self::isReadable($requestFingerprint)) {
            return null;
        }

        return hash_equals($storedFingerprint, $requestFingerprint);
    }

    /**
     * Whether this release can compare the fingerprint: the current tagged form with
     * a 64-character lowercase hex digest, or an untagged opaque value of a custom
     * caller. Any other `v<n>:` value fails closed.
     */
    public static function isReadable(string $fingerprint): bool
    {
        if (preg_match('/^v[0-9]+:/', $fingerprint) !== 1) {
            return true;
        }

        $prefix = self::versionPrefix();

        return str_starts_with($fingerprint, $prefix)
            && preg_match('/^[0-9a-f]{64}$/D', substr($fingerprint, strlen($prefix))) === 1;
    }

    /** The reader and writer derive the same digest tag from the material version. */
    private static function versionPrefix(): string
    {
        return 'v'.self::VERSION.':sha256:';
    }

    private function canonicalQueryString(#[\SensitiveParameter] Request $request): string
    {
        $raw = $request->server->get('QUERY_STRING');

        if (is_string($raw) && $raw !== '') {
            return $this->canonicalQueryFromRaw($raw);
        }

        return $this->canonicalQueryFromBag($request->query->all());
    }

    private function canonicalQueryFromRaw(string $raw): string
    {
        $pairs = [];

        foreach (explode('&', $raw) as $segment) {
            // `a=1&&b=2` and a trailing `&` fingerprint like `a=1&b=2`.
            if ($segment === '') {
                continue;
            }

            $equalsPosition = strpos($segment, '=');

            // A bare key (`?flag`) fingerprints like an empty value (`?flag=`).
            if ($equalsPosition === false) {
                $pairs[] = [urldecode($segment), ''];

                continue;
            }

            // Form semantics, as PHP and Symfony read the query: `+` is a space, `%2B` a plus.
            $pairs[] = [
                urldecode(substr($segment, 0, $equalsPosition)),
                urldecode(substr($segment, $equalsPosition + 1)),
            ];
        }

        return $this->encodeSortedPairs($pairs);
    }

    /**
     * Fallback when QUERY_STRING is absent (synthetic requests in unit tests).
     *
     * @param  array<array-key, mixed>  $parameters
     */
    private function canonicalQueryFromBag(array $parameters): string
    {
        return $this->encodeSortedPairs($this->flattenQueryPairs($parameters));
    }

    /**
     * Sort by key; keep relative order of equal keys (stable) so `a=1&a=2` ≠ `a=2&a=1`.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     */
    private function encodeSortedPairs(array $pairs): string
    {
        $indexed = [];

        foreach ($pairs as $index => $pair) {
            $indexed[] = [$pair[0], $index, $pair[1]];
        }

        usort(
            $indexed,
            static function (array $left, array $right): int {
                // `<=>` reads `10` and `1e1` as equal numbers.
                return strcmp($left[0], $right[0]) ?: $left[1] <=> $right[1];
            },
        );

        $parts = [];

        foreach ($indexed as [$name, $index, $value]) {
            unset($index);
            $parts[] = rawurlencode($name).'='.rawurlencode($value);
        }

        return implode('&', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     * @return list<array{0: string, 1: string}>
     */
    private function flattenQueryPairs(array $parameters, string $prefix = ''): array
    {
        $pairs = [];

        foreach ($parameters as $name => $value) {
            // A numeric query key (`?0=a`) arrives as an int array key.
            $key = $prefix === '' ? (string) $name : $prefix.'['.$name.']';

            if (is_array($value)) {
                if ($value === []) {
                    // Empty array still contributes a key= pair for collision resistance.
                    $pairs[] = [$key, ''];

                    continue;
                }

                if (array_is_list($value)) {
                    foreach ($value as $item) {
                        if (is_array($item)) {
                            foreach ($this->flattenQueryPairs($item, $key) as $nested) {
                                $pairs[] = $nested;
                            }

                            continue;
                        }

                        $pairs[] = [$key, is_scalar($item) ? (string) $item : ''];
                    }

                    continue;
                }

                foreach ($this->flattenQueryPairs($value, $key) as $nested) {
                    $pairs[] = $nested;
                }

                continue;
            }

            $pairs[] = [$key, is_scalar($value) ? (string) $value : ''];
        }

        return $pairs;
    }

    /**
     * @throws JsonException
     */
    private function canonicalJsonBody(#[\SensitiveParameter] string $rawBody): string
    {
        if ($rawBody === '') {
            return '';
        }

        // Objects stay stdClass, so `{}` and `[]` keep apart and every PHP array is a list.
        $decoded = json_decode($rawBody, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        $sorted = $this->canonicalJsonValue($decoded);

        return json_encode(
            $sorted,
            JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR,
        );
    }

    private function canonicalJsonValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $properties = get_object_vars($value);
            // The default flag compares `10` and `1e1` as equal numbers and keeps their input order.
            ksort($properties, SORT_STRING);
            $sorted = new \stdClass;

            foreach ($properties as $key => $item) {
                $sorted->{$key} = $this->canonicalJsonValue($item);
            }

            return $sorted;
        }

        return is_array($value) ? array_map($this->canonicalJsonValue(...), $value) : $value;
    }
}
