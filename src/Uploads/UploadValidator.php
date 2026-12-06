<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Uploads;

use Illuminate\Http\UploadedFile;
use Qiick\HttpBasics\Contracts\IdGeneratorContract;
use Qiick\HttpBasics\Contracts\MalwareScannerContract;
use Qiick\HttpBasics\Contracts\UploadPolicyContract;
use Qiick\HttpBasics\Contracts\UploadPolicyResolverContract;

/**
 * @api Validates an UploadedFile or an assembled path against the upload floor.
 *
 * Enforces the hard floor (suffix + sniffed MIME), size, allowlists, magic
 * bytes, the archive inflation budget, and a package-owned storage extension
 * derived from the sniffed MIME (never the raw client suffix).
 */
final class UploadValidator
{
    private const string CONTENT_DIGEST_ALGORITHM = 'sha256';

    // A directory of empty entries could make the inflation loop itself slow.
    private const int MAX_ARCHIVE_ENTRIES = 10_000;

    public function __construct(
        private UploadPolicyResolverContract $policies,
        private FileNameSanitizer $names,
        private HardFloor $hardFloor,
        private MalwareScannerContract $scanner,
        private IdGeneratorContract $ids,
        private DetectedMimeExtension $mimeExtensions = new DetectedMimeExtension,
        private ZipLayoutVerifier $zipLayouts = new ZipLayoutVerifier,
    ) {}

    /**
     * @throws UploadRejectedException when the file breaks the floor or the context policy
     */
    public function validate(UploadedFile $file, string $context, string $field = 'file'): ValidatedUploadData
    {
        // A missing temporary file has no real path; `''` then fails the is_file guard.
        return $this->validatePath((string) $file->getRealPath(), $file->getClientOriginalName(), $context, $field, $file->getClientMimeType());
    }

    /**
     * Side effect: runs the bound MalwareScannerContract on the file and, for ZIP archives,
     * inflates every entry in streaming (nothing is written to disk).
     *
     * @throws UploadRejectedException when the file breaks the floor or the context policy
     */
    public function validatePath(
        string $absolutePath,
        string $clientName,
        string $context,
        string $field = 'file',
        ?string $declaredMime = null,
    ): ValidatedUploadData {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw UploadRejectedException::nameInvalid();
        }

        $safeName = $this->names->sanitize($clientName);
        $policy = $this->policies->forContext($context);
        $allowedExtensions = $this->lowercased($policy->allowedExtensions());
        $clientExtension = $this->assertNameAllowed($safeName, $policy, $allowedExtensions);
        $sizeBytes = $this->assertSizeAllowed($absolutePath, $policy);
        $detectedMime = $this->assertContentAllowed($absolutePath, $clientExtension, $policy);

        $storageExtension = $this->mimeExtensions->extensionFor($detectedMime);

        if ($allowedExtensions !== null && ! in_array($storageExtension, $allowedExtensions, true)) {
            throw UploadRejectedException::typeNotAllowed();
        }

        $this->assertDeclaredMimeMatches($detectedMime, $declaredMime, $policy);

        $this->assertArchiveWithinBudget($absolutePath, $sizeBytes, $policy);

        $scan = $this->scanner->scanPath($absolutePath);

        if ($scan === ScanResultEnum::Infected) {
            throw UploadRejectedException::infected();
        }

        if ($scan === ScanResultEnum::Failed) {
            throw UploadRejectedException::scanFailed();
        }

        $contentDigest = hash_file(self::CONTENT_DIGEST_ALGORITHM, $absolutePath);

        if (! is_string($contentDigest)) {
            throw UploadRejectedException::nameInvalid();
        }

        $publicId = $this->ids->generate();

        return new ValidatedUploadData(
            $publicId,
            $clientName,
            $safeName,
            $storageExtension === null ? $publicId : $publicId.'.'.$storageExtension,
            $storageExtension ?? '',
            $declaredMime,
            $detectedMime,
            'finfo',
            // ext-fileinfo is bundled with PHP, so its version is the PHP version.
            PHP_VERSION,
            $sizeBytes,
            $contentDigest,
            self::CONTENT_DIGEST_ALGORITHM,
            $scan,
        );
    }

    /**
     * The client's last suffix, or null when the name has none: no allowlist
     * accepts it and no magic signature applies.
     *
     * @param  list<string>|null  $allowedExtensions
     */
    private function assertNameAllowed(string $safeName, UploadPolicyContract $policy, ?array $allowedExtensions): ?string
    {
        if ($this->hardFloor->isBlocked($safeName)) {
            throw UploadRejectedException::forbiddenType();
        }

        if ($this->hardFloor->isSvg($safeName) && ! $policy->allowsSvg()) {
            throw UploadRejectedException::forbiddenType();
        }

        if ($this->hardFloor->isArchive($safeName) && ! $policy->allowsArchives()) {
            throw UploadRejectedException::forbiddenType();
        }

        $suffixes = $this->hardFloor->suffixes($safeName);
        $clientExtension = array_pop($suffixes);

        if ($allowedExtensions !== null && ! in_array($clientExtension, $allowedExtensions, true)) {
            throw UploadRejectedException::typeNotAllowed();
        }

        return $clientExtension;
    }

    private function assertSizeAllowed(string $absolutePath, UploadPolicyContract $policy): int
    {
        $sizeBytes = filesize($absolutePath);
        $maxBytes = $policy->maxBytes();

        if (! is_int($sizeBytes)) {
            throw UploadRejectedException::nameInvalid();
        }

        if ($maxBytes !== null && $sizeBytes > $maxBytes) {
            throw UploadRejectedException::tooLarge();
        }

        return $sizeBytes;
    }

    private function assertContentAllowed(
        string $absolutePath,
        ?string $clientExtension,
        UploadPolicyContract $policy,
    ): string {
        $signatures = $clientExtension === null ? [] : $policy->magicSignatures()[$clientExtension] ?? [];
        $this->assertMagic($absolutePath, $signatures);

        $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);

        if (! is_string($detectedMime)) {
            throw UploadRejectedException::contentMismatch();
        }

        if ($this->hardFloor->isBlockedMime($detectedMime, $policy->allowsSvg())) {
            throw UploadRejectedException::forbiddenType();
        }

        if ($this->hardFloor->isArchiveMime($detectedMime) && ! $policy->allowsArchives()) {
            throw UploadRejectedException::forbiddenType();
        }

        $allowedMimes = $this->lowercased($policy->allowedMimeTypes());

        if ($allowedMimes !== null && ! in_array($detectedMime, $allowedMimes, true)) {
            throw UploadRejectedException::typeNotAllowed();
        }

        return $detectedMime;
    }

    /**
     * Compares the client-declared MIME only after every sniffed-type refusal, so a
     * file that breaks both the storage-extension allowlist and the declared type
     * keeps the older `upload_type_not_allowed` wire code.
     */
    private function assertDeclaredMimeMatches(string $detectedMime, ?string $declaredMime, UploadPolicyContract $policy): void
    {
        if ($declaredMime === null || $declaredMime === '' || $policy->contentTypeMismatch() !== MismatchModeEnum::Reject) {
            return;
        }

        if (strtolower(trim(explode(';', $declaredMime)[0])) !== $detectedMime) {
            throw UploadRejectedException::contentMismatch();
        }
    }

    /**
     * @param  list<string>|null  $values
     * @return list<string>|null
     */
    private function lowercased(?array $values): ?array
    {
        return $values === null ? null : array_map(strtolower(...), $values);
    }

    /**
     * Each signature is a hex prefix; spaces and letter case are ignored. An empty
     * signature is skipped, because the empty prefix would match every file.
     *
     * @param  list<string>  $signatures
     */
    private function assertMagic(string $absolutePath, array $signatures): void
    {
        if ($signatures === []) {
            return;
        }

        foreach ($signatures as $signature) {
            $expectedHex = strtoupper(str_replace(' ', '', $signature));
            $prefix = file_get_contents($absolutePath, length: intdiv(strlen($expectedHex), 2));

            if ($expectedHex !== '' && is_string($prefix) && strtoupper(bin2hex($prefix)) === $expectedHex) {
                return;
            }
        }

        throw UploadRejectedException::contentMismatch();
    }

    /**
     * Inflates every ZIP entry in streaming and counts the real bytes, because the
     * sizes in the local and central headers are attacker-controlled. Reading stops
     * at the budget (`size × max_uncompressed_ratio`, capped by
     * `max_uncompressed_bytes`; either limit alone applies, and a zero or negative
     * limit allows nothing), so a bomb is refused after at most budget + 1 inflated
     * bytes. Any file libzip opens as an archive is measured, whatever its sniffed
     * MIME (docx, jar and PDF/ZIP polyglots included); a file libzip cannot open but
     * that still ends in a ZIP directory is refused. Entry names that climb out of
     * the extraction directory are refused. Nested archives count by their
     * compressed bytes only; they are not opened.
     *
     * @throws UploadRejectedException `upload_too_large` over budget, `upload_content_mismatch`
     *                                 for an archive that cannot be read (corrupt, bad CRC,
     *                                 encrypted, hidden behind leading data), `upload_forbidden_type`
     *                                 for an unsafe entry name
     */
    private function assertArchiveWithinBudget(string $absolutePath, int $sizeBytes, UploadPolicyContract $policy): void
    {
        $ratio = $policy->maxUncompressedRatio();
        $ceiling = $policy->maxUncompressedBytes();

        // Both limits null turns inspection off only where archives are allowed: a
        // context that refuses them must still catch a ZIP behind another format.
        if ($ratio === null && $ceiling === null && $policy->allowsArchives()) {
            return;
        }

        if (! class_exists(\ZipArchive::class)) {
            throw UploadRejectedException::forbiddenType();
        }

        $archive = new \ZipArchive;
        // CHECKCONS refuses a local header that contradicts the central directory.
        $openResult = $archive->open($absolutePath, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS);

        if ($openResult === \ZipArchive::ER_NOZIP) {
            $this->assertNoHiddenArchive($absolutePath, $sizeBytes);

            return;
        }

        if ($openResult !== true) {
            throw UploadRejectedException::contentMismatch();
        }

        // Catches what the name and the sniffed MIME missed, a PDF+ZIP polyglot included.
        if (! $policy->allowsArchives()) {
            throw UploadRejectedException::forbiddenType();
        }

        // Refused before any entry is inflated, so a central directory of empty
        // entries cannot make the check itself slow.
        if ($archive->count() > self::MAX_ARCHIVE_ENTRIES) {
            throw UploadRejectedException::tooLarge();
        }

        $budget = max(0, min($ratio === null ? PHP_INT_MAX : $sizeBytes * $ratio, $ceiling ?? PHP_INT_MAX));
        $this->assertEntriesWithinBudget($archive, $budget);

        if (! $this->zipLayouts->coversWholeFile($absolutePath, $sizeBytes, $archive)) {
            throw UploadRejectedException::contentMismatch();
        }
    }

    /**
     * Counts real inflated bytes through a checksum stream: the maximum length
     * passed to hash_update_stream() keeps a bomb from being fully decompressed.
     */
    private function assertEntriesWithinBudget(\ZipArchive $archive, int $budget): void
    {
        $inflatedBytes = 0;
        $byteCounter = hash_init('crc32b');

        // libzip reports a broken deflate stream or a CRC mismatch as a warning while
        // reading; it is a refusal, not a server error.
        set_error_handler(static function (): never {
            throw UploadRejectedException::contentMismatch();
        });

        try {
            // Each entry stream, and the read-only archive, is released as soon as it goes out of scope.
            for ($entryIndex = 0; $entryIndex < $archive->count(); $entryIndex++) {
                // Raw bytes: libzip would otherwise decode a non-UTF-8 name from CP437 and hide its controls.
                $entryName = $archive->getNameIndex($entryIndex, \ZipArchive::FL_ENC_RAW);

                if (! is_string($entryName) || ! $this->isSafeEntryName($entryName) || $this->isSymbolicLink($archive, $entryIndex)) {
                    throw UploadRejectedException::forbiddenType();
                }

                $entryStream = $archive->getStreamIndex($entryIndex);

                if (! is_resource($entryStream)) {
                    throw UploadRejectedException::contentMismatch();
                }

                $inflatedBytes += hash_update_stream($byteCounter, $entryStream, $budget - $inflatedBytes);

                if (is_string(fgetc($entryStream))) {
                    throw UploadRejectedException::tooLarge();
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A link entry lets a later entry write through it, outside the extraction directory.
     */
    private function isSymbolicLink(\ZipArchive $archive, int $entryIndex): bool
    {
        $archive->getExternalAttributesIndex($entryIndex, $operatingSystem, $attributes);

        return $operatingSystem === \ZipArchive::OPSYS_UNIX && is_int($attributes) && (($attributes >> 16) & 0o170000) === 0o120000;
    }

    /**
     * Zip slip: a `..` segment, an absolute or drive path, or a control character.
     * Backslashes count as separators, as Windows extractors treat them.
     */
    private function isSafeEntryName(string $entryName): bool
    {
        return preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)|^[/\\\\]|^[a-z]:|[\x00-\x1F\x7F]#i', $entryName) !== 1;
    }

    /**
     * Other ZIP readers (unzip, Python's zipfile) accept data in front of an archive
     * that libzip refuses, so a file whose tail holds a readable end-of-central-directory
     * record is refused rather than passed as "not an archive".
     */
    private function assertNoHiddenArchive(string $absolutePath, int $sizeBytes): void
    {
        if ($this->zipLayouts->hasReadableEndRecord($absolutePath, $sizeBytes)) {
            throw UploadRejectedException::contentMismatch();
        }
    }
}
