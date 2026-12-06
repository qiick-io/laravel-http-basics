<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Uploads;

use Qiick\HttpBasics\Contracts\UploadPolicyContract;

/**
 * @api Array-backed UploadPolicyContract for tests and simple product bindings.
 */
final class ArrayUploadPolicy implements UploadPolicyContract
{
    /**
     * @param  list<string>|null  $allowedExtensions
     * @param  list<string>|null  $allowedMimeTypes
     * @param  array<string, list<string>>  $magicSignatures
     */
    public function __construct(
        private ?array $allowedExtensions = null,
        private ?array $allowedMimeTypes = null,
        private ?int $maxBytes = null,
        private bool $allowsSvg = false,
        private MismatchModeEnum $contentTypeMismatch = MismatchModeEnum::Reject,
        private ?int $maxUncompressedRatio = null,
        private array $magicSignatures = [],
        private ?int $maxUncompressedBytes = null,
        private bool $allowsArchives = false,
    ) {}

    public function allowedExtensions(): ?array
    {
        return $this->allowedExtensions;
    }

    public function allowedMimeTypes(): ?array
    {
        return $this->allowedMimeTypes;
    }

    public function maxBytes(): ?int
    {
        return $this->maxBytes;
    }

    public function allowsSvg(): bool
    {
        return $this->allowsSvg;
    }

    public function allowsArchives(): bool
    {
        return $this->allowsArchives;
    }

    public function contentTypeMismatch(): MismatchModeEnum
    {
        return $this->contentTypeMismatch;
    }

    public function maxUncompressedRatio(): ?int
    {
        return $this->maxUncompressedRatio;
    }

    public function maxUncompressedBytes(): ?int
    {
        return $this->maxUncompressedBytes;
    }

    public function magicSignatures(): array
    {
        return $this->magicSignatures;
    }
}
