<?php declare(strict_types=1);

namespace Bref\Event\S3;

/**
 * Describes the S3 object (or file) that triggered the Lambda event.
 */
final class BucketObject
{
    public function __construct(
        private readonly string $key,
        private readonly int $size,
        private readonly ?string $versionId = null,
    ) {
    }

    /**
     * @return string A S3 key is similar to a file path.
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * @return int Object/file size.
     */
    public function getSize(): int
    {
        return $this->size;
    }

    public function getVersionId(): ?string
    {
        return $this->versionId;
    }
}
