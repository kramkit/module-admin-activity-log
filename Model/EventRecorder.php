<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Evidence\Intake;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Psr\Log\LoggerInterface;

class EventRecorder implements ResetAfterRequestInterface
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger,
        private readonly Context $context,
        private readonly Intake $intake,
        private readonly Revision $revision,
        private readonly Network $network,
        private readonly Diagnostics $diagnostics,
        private readonly ScopeSnapshot $scopeSnapshot
    ) {
    }

    /** @internal Accept only projected field values and trusted identities from the capture adapters. */
    public function record(
        string $eventType,
        string $outcome,
        ?int $actorId = null,
        ?string $actorName = null,
        ?string $entityType = null,
        ?string $entityId = null,
        array $changes = [],
        ?string $scope = null,
        ?string $productSku = null,
        ?int $parentEventId = null
    ): ?int {
        try {
            $row = $this->project(
                $eventType, $outcome, $actorId, $actorName, $entityType, $entityId, $changes, $scope,
                $productSku, $parentEventId
            );
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('kramkit_admin_activity_event');
            $db->insert($table, $row);
            return (int) $db->lastInsertId($table);
        } catch (ConnectionException | DeadlockException | LockWaitException $error) {
            if ($entityType !== null) {
                throw $error;
            }
            $this->reportFailure($error);
        } catch (\Throwable $error) {
            $this->reportFailure($error);
        }
        return null;
    }

    /**
     * Only child events that do not return an ID can share an INSERT.
     * The caller owns the product transaction and the parent operation.
     *
     * @param iterable<array{string, string, array, string, ?string}> $changes
     * @internal
     */
    public function recordProducts(iterable $changes, ?int $actorId, ?string $actorName): void
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() < 1) {
            throw new \LogicException('Product batches require an active transaction.');
        }
        $table = $this->resource->getTableName('kramkit_admin_activity_event');
        $batch = [];
        $columns = [];
        $bytes = 0;
        foreach ($changes as [$event, $id, $delta, $scope, $sku]) {
            try {
                $row = $this->project($event, 'success', $actorId, $actorName, 'product', $id, $delta, $scope, $sku);
            } catch (ConnectionException | DeadlockException | LockWaitException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $this->reportFailure($error);
                continue;
            }
            $size = strlen(implode('', $row));
            $keys = array_keys($row);
            // Identical ordered columns keep omitted defaults and explicit zeroes distinct.
            if ($batch && (count($batch) >= 250 || $bytes + $size > 262144
                || $keys !== $columns)
            ) {
                $this->flushProducts($db, $table, $batch);
                $batch = [];
                $bytes = 0;
            }
            $columns = $keys;
            $batch[] = $row;
            $bytes += $size;
        }
        if ($batch) {
            $this->flushProducts($db, $table, $batch);
        }
    }

    private function flushProducts(
        \Magento\Framework\DB\Adapter\AdapterInterface $db,
        string $table,
        array $rows
    ): void {
        if (count($rows) > 1) {
            try {
                $db->insertMultiple($table, $rows);
                return;
            } catch (ConnectionException | DeadlockException | LockWaitException $error) {
                throw $error;
            } catch (DuplicateException | \Zend_Db_Statement_Exception $error) {
                // A rejected InnoDB statement has no partial rows. Isolate invalid data below.
            }
        }
        foreach ($rows as $row) {
            try {
                $db->insert($table, $row);
            } catch (ConnectionException | DeadlockException | LockWaitException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $this->reportFailure($error);
            }
        }
    }

    private function project(
        string $eventType,
        string $outcome,
        ?int $actorId = null,
        ?string $actorName = null,
        ?string $entityType = null,
        ?string $entityId = null,
        array $changes = [],
        ?string $scope = null,
        ?string $productSku = null,
        ?int $parentEventId = null
    ): array {
        $anonymous = $eventType === 'auth.credentials_rejected';
        $channel = $this->context->channel();
        $marker = $entityType === 'config' && Revision::supports($entityId) && $scope !== null
            ? $this->revision->forPath($entityId)->capture($scope) : null;
        $address = !$anonymous && in_array($channel, ['admin', 'rest', 'graphql'], true) ? $this->network->address() : null;
        return $this->prepare([
            'occurred_at' => gmdate('Y-m-d H:i:s'),
            'event_type' => $eventType,
            'outcome' => $outcome,
            'actor_id' => $anonymous ? null : $actorId,
            'actor_name' => $anonymous || $actorName === null ? null : mb_substr($actorName, 0, 128),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'product_sku' => $productSku,
            'prior_sku' => $entityType === 'product' ? ($changes['sku']['before'] ?? null) : null,
            'scope' => $scope,
            'channel' => $channel,
            'executor' => $this->context->executor(),
            'initiator' => $anonymous ? null : $this->context->initiator(),
            'parent_event_id' => $parentEventId ?? $this->context->parentEventId(),
            'correlation_id' => $this->context->correlationId(),
            'admin_session_ref' => !$anonymous && $actorId && $channel === 'admin'
                ? $this->network->sessionReference() : null,
            'network_address' => $address,
            'network_expires_at' => $address !== null ? $this->network->expiresAt() : null,
            'config_revision' => $marker['revision'] ?? null,
            'config_revision_epoch' => $marker['epoch'] ?? null,
            'retention_group' => $entityType === 'config' && str_starts_with((string) $entityId, 'kramkit_admin_activity/')
                ? 'governance' : Retention::group($eventType),
            'changed_fields' => $changes ? mb_substr(implode(', ', array_keys($changes)), 0, 512) : null,
            'changes' => $changes ?: null,
        ] + $this->scopeSnapshot->describe($scope));
    }

    private function prepare(array $row): array
    {
        $row += $this->intake->detection($row);
        $row += $this->intake->forwarding($row);
        if ($row['changes'] !== null) {
            $row['changes'] = json_encode($row['changes'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        // The redacted payload and detection marker share the journal's atomic INSERT.
        // Only omit SQL defaults. Keep explicit zero, an empty label and nested JSON nulls.
        foreach (array_keys($row, null, true) as $column) {
            unset($row[$column]);
        }
        return $row;
    }

    public function skip(string $code): void
    {
        $this->diagnostics->increment(match ($code) {
            'capture_transaction_unavailable', 'capture_async_status_unavailable', 'excluded_config_path' => $code,
            default => 'adapter_skipped',
        });
    }

    public function reportFailure(\Throwable $error): void
    {
        $this->diagnostics->increment('capture_error');
        try {
            $this->logger->error('Admin Activity Log could not capture an event.', ['type' => $error::class]);
        } catch (\Throwable) {
            // Preserve the original action even if diagnostics cannot be written.
        }
    }

    public function _resetState(): void
    {
        $this->context->_resetState();
    }
}
