<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Observer;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\FieldChanges;
use KramKit\AdminActivityLog\Model\StoredValues;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\Value;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class RecordChanges implements ObserverInterface, ResetAfterRequestInterface
{
    private \WeakMap $pending;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Context $context,
        private readonly StoredValues $values,
        private readonly FieldChanges $diff,
        private readonly ProductInventory $inventory,
        private readonly EventRecorder $recorder
    ) {
        $this->pending = new \WeakMap();
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $model = $event->getData('data_object');
        if (!$model instanceof Product && !$model instanceof Value) {
            return;
        }
        try {
            if (str_ends_with($event->getName(), '_before')) {
                unset($this->pending[$model]);
                $this->begin($model);
            } elseif (isset($this->pending[$model])) {
                $snapshot = $this->pending[$model];
                unset($this->pending[$model]);
                $this->finish($model, $snapshot);
            }
        } catch (ConnectionException | DeadlockException | LockWaitException $error) {
            // Magento owns the transaction and must handle its rollback.
            throw $error;
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
        }
    }

    private function begin(Product|Value $model): void
    {
        $actor = $this->context->captureActor();
        if ($actor === null) {
            return;
        }
        if ($model instanceof Value && !$this->values->supportsConfig((string) $model->getPath())) {
            $this->recorder->skip('excluded_config_path');
            return;
        }
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() < 1 || $model->getResource()->getConnection() !== $db) {
            $this->recorder->skip('capture_transaction_unavailable');
            return;
        }
        $this->pending[$model] = [
            'actor_id' => $actor[0],
            'actor_name' => $actor[1],
            'values' => $this->read($model, true),
        ];
    }

    private function read(Product|Value $model, bool $starting = false): array
    {
        // Locking reads see the last committed writer even if the transaction has an older consistent snapshot.
        if ($model instanceof Product) {
            return $this->inventory->snapshot($model, $starting);
        }
        return $this->values->config(
            (string) $model->getPath(),
            $model->getScope() . '/' . (int) $model->getScopeId(),
            forUpdate: true
        );
    }

    private function finish(Product|Value $model, array $snapshot): void
    {
        $before = $snapshot['values'];
        $after = $this->read($model);
        if ($before === $after) {
            return;
        }
        $type = $model instanceof Product ? 'product' : 'config';
        $id = $model instanceof Product ? (string) $model->getId() : (string) $model->getPath();
        $action = match (true) {
            !$before => 'created',
            !$after => 'deleted',
            default => 'updated',
        };
        $event = $type . '.' . $action;
        $sku = $after['default/0']['sku'] ?? $before['default/0']['sku'] ?? null;
        $scopes = $this->diff->byScope($before, $after);

        // Each row participates in the same default-connection transaction as the model write.
        if ($type === 'product' && (count($before) > 1 || count($after) > 1) && $scopes->valid()) {
            // A product can have several stored scopes even when only one changes.
            $firstScope = $scopes->key();
            $firstChanges = $scopes->current();
            $scopes->next();
            if ($scopes->valid()) {
                $this->recorder->recordProducts(
                    $this->scopedProductEvents([$event, $id, $firstChanges, $firstScope, $sku], $scopes),
                    $snapshot['actor_id'],
                    $snapshot['actor_name']
                );
                return;
            }
            $scopes = [$firstScope => $firstChanges];
        }
        foreach ($scopes as $scope => $changes) {
            $this->recorder->record(
                $event,
                'success',
                $snapshot['actor_id'],
                $snapshot['actor_name'],
                $type,
                $id,
                $changes,
                $scope,
                $sku
            );
        }
    }

    /** @param array{string, string, array, string, ?string} $first */
    private function scopedProductEvents(array $first, \Generator $remaining): \Generator
    {
        yield $first;
        [$event, $id, , , $sku] = $first;
        foreach (new \NoRewindIterator($remaining) as $scope => $changes) {
            yield [$event, $id, $changes, $scope, $sku];
        }
    }

    public function _resetState(): void
    {
        $this->pending = new \WeakMap();
    }
}
