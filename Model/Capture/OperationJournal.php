<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\App\ResourceConnection;

class OperationJournal
{
    public function __construct(
        private readonly Context $context,
        private readonly EventRecorder $recorder,
        private readonly ResourceConnection $resource
    ) {
    }

    public function run(
        string $kind,
        callable $operation,
        ?string $id = null,
        string $entityType = 'operation',
        ?callable $succeeded = null,
        bool $recordTerminal = true
    ): mixed {
        $actorId = $this->context->actorId();
        $actorName = $this->context->actorName();
        $initiator = $this->context->initiator();
        $channel = $this->context->channel();
        $correlation = $this->context->correlationId();
        $id ??= bin2hex(random_bytes(16));
        $parentId = $this->append(
            'operation.started',
            'observed',
            $actorId,
            $actorName,
            $entityType,
            $id,
            ['operation_kind' => ['before' => null, 'after' => $kind, 'before_exists' => false, 'after_exists' => true]]
        );

        return $this->context->run(
            function () use ($operation, $actorId, $actorName, $entityType, $id, $succeeded, $recordTerminal) {
                try {
                    $result = $operation();
                } catch (\Throwable $error) {
                    try {
                        $this->append('operation.failed', 'failure', $actorId, $actorName, $entityType, $id);
                    } catch (\Throwable $captureError) {
                        $this->recorder->reportFailure($captureError);
                    }
                    throw $error;
                }
                if (!$recordTerminal) {
                    return $result;
                }
                if ($result === false || ($succeeded !== null && !$succeeded($result))) {
                    $this->append('operation.failed', 'failure', $actorId, $actorName, $entityType, $id);
                } else {
                    $this->append('operation.completed', 'success', $actorId, $actorName, $entityType, $id);
                }
                return $result;
            },
            $channel,
            $correlation,
            $parentId ?? $this->context->parentEventId(),
            $initiator,
            $actorId,
            $actorName
        );
    }

    private function append(
        string $eventType,
        string $outcome,
        ?int $actorId,
        ?string $actorName,
        string $type,
        string $id,
        array $changes = []
    ): ?int {
        $transactionLevel = 0;
        try {
            $transactionLevel = $this->resource->getConnection()->getTransactionLevel();
            return $this->recorder->record($eventType, $outcome, $actorId, $actorName, $type, $id, $changes);
        } catch (\Throwable $error) {
            if ($transactionLevel > 0) {
                throw $error;
            }
            $this->recorder->reportFailure($error);
            return null;
        }
    }
}
