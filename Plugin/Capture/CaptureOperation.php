<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\AsynchronousOperations\Model\ConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Bulk\OperationInterface;
use Magento\Framework\MessageQueue\MessageEncoder;

class CaptureOperation
{
    public function __construct(
        private readonly Context $context,
        private readonly MessageEncoder $encoder,
        private readonly ResourceConnection $resource,
        private readonly EventRecorder $recorder
    ) {
    }

    public function aroundProcess(object $subject, callable $proceed, string|OperationInterface $message): mixed
    {
        $run = static fn () => $proceed($message);
        $identifiers = $this->identify($message);
        if ($identifiers === null) {
            return $run();
        }
        [$uuid, $lookupField, $key, $before, $parent] = $identifiers;
        $keyAfter = $message instanceof OperationInterface ? $message->getId(...) : static fn () => $key;
        return $this->execute($run, $uuid, $lookupField, $keyAfter, $before, $parent);
    }

    private function identify(string|OperationInterface $input): ?array
    {
        try {
            $message = is_string($input) ? $this->encoder->decode(ConfigInterface::SYSTEM_TOPIC_NAME, $input) : $input;
            if (!$message instanceof OperationInterface) {
                return null;
            }
            $uuid = (string) $message->getBulkUuid();
            $key = $this->key($message->getId());
            if (!CaptureBulk::isUuid($uuid) || (is_string($input) && $key === null)) {
                return null;
            }
            $lookupField = is_string($input) ? 'operation_key' : 'id';
            $before = $key === null ? null : $this->status($uuid, $lookupField, $key);
            $parent = $this->parent($uuid);
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
            return null;
        }
        return [$uuid, $lookupField, $key, $before, $parent];
    }

    private function execute(
        callable $run,
        string $uuid,
        string $lookupField,
        callable $keyAfter,
        ?int $before,
        ?array $parent
    ): mixed {
        $correlation = $parent['correlation_id'] ?? bin2hex(random_bytes(16));
        $initiator = $parent['initiator'] ?? null;
        return $this->context->run(
            function () use ($run, $before, $uuid, $lookupField, $keyAfter) {
                try {
                    $result = $run();
                } catch (\Throwable $error) {
                    $this->recordOutcome($uuid . ':' . ($this->key($keyAfter()) ?? 'unresolved'), 'failure');
                    throw $error;
                }
                try {
                    $key = $this->key($keyAfter());
                    if ($key === null) {
                        $this->recorder->skip('capture_async_status_unavailable');
                        return $result;
                    }
                    $operationId = $uuid . ':' . $key;
                    $status = $this->status($uuid, $lookupField, $key);
                    if ($status === OperationInterface::STATUS_TYPE_COMPLETE && $status !== $before) {
                        $this->recordOutcome($operationId, 'success');
                    } elseif (in_array($status, [
                        OperationInterface::STATUS_TYPE_RETRIABLY_FAILED,
                        OperationInterface::STATUS_TYPE_NOT_RETRIABLY_FAILED,
                        OperationInterface::STATUS_TYPE_REJECTED,
                    ], true)) {
                        $this->recordOutcome($operationId, 'failure');
                    } elseif ($status === null) {
                        $this->recorder->skip('capture_async_status_unavailable');
                    }
                } catch (\Throwable $error) {
                    $this->recorder->reportFailure($error);
                }
                return $result;
            },
            'queue',
            $correlation,
            isset($parent['event_id']) ? (int) $parent['event_id'] : null,
            $initiator
        );
    }

    private function key(mixed $value): ?int
    {
        $key = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $key === false ? null : $key;
    }

    private function status(string $uuid, string $lookupField, int $key): ?int
    {
        $db = $this->resource->getConnection();
        $value = $db->fetchOne($db->select()->from($this->resource->getTableName('magento_operation'), ['status'])
            ->where('bulk_uuid = ?', $uuid)->where($lookupField . ' = ?', $key));
        return $value === false ? null : (int) $value;
    }

    private function parent(string $uuid): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from(
            $this->resource->getTableName('kramkit_admin_activity_event'),
            ['event_id', 'correlation_id', 'initiator']
        )->where('entity_type = ?', 'bulk')->where('entity_id = ?', $uuid)
            ->where('event_type = ?', 'operation.started')->order('event_id ASC')->limit(1));
        return $row === false ? null : $row;
    }

    private function recordOutcome(string $operationId, string $outcome): void
    {
        try {
            $this->recorder->record(
                $outcome === 'success' ? 'operation.completed' : 'operation.failed',
                $outcome,
                null,
                null,
                'bulk_item',
                $operationId
            );
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
        }
    }
}
