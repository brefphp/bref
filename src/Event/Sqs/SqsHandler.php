<?php declare(strict_types=1);

namespace Bref\Event\Sqs;

use Bref\Context\Context;
use Bref\Event\Handler;

/**
 * Handles SQS events.
 */
abstract class SqsHandler implements Handler
{
    /** @var SqsRecord[] */
    private array $failedRecords = [];

    abstract public function handleSqs(SqsEvent $event, Context $context): void;

    /** {@inheritDoc} */
    public function handle($event, Context $context): array | null
    {
        try {
            $this->handleSqs(new SqsEvent($event), $context);
            $failedRecords = $this->failedRecords;
        } finally {
            // Reset the failed records to clear the internal state when using BREF_LOOP_MAX
            $this->failedRecords = [];
        }

        if (count($failedRecords) === 0) {
            return null;
        }

        $failures = array_map(
            function (SqsRecord $record) {
                return ['itemIdentifier' => $record->getMessageId()];
            },
            $failedRecords
        );

        return [
            'batchItemFailures' => $failures,
        ];
    }

    final protected function markAsFailed(SqsRecord $record): void
    {
        $this->failedRecords[] = $record;
    }
}
