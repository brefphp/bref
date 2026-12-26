<?php declare(strict_types=1);

namespace Bref\Event\S3;

/**
 * Describes the bucket that triggered the Lambda event.
 */
final class Bucket
{
    public function __construct(
        private readonly string $name,
        private readonly string $arn,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getArn(): string
    {
        return $this->arn;
    }
}
