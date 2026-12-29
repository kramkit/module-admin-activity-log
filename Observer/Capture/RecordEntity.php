<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Observer\Capture;

use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\EntityValues;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class RecordEntity implements ObserverInterface, ResetAfterRequestInterface
{
    private \WeakMap $pending;

    public function __construct(
        private readonly Context $context,
        private readonly EntityValues $values,
        private readonly ChangeWriter $writer,
        private readonly EventRecorder $recorder,
        private readonly ResourceConnection $resource
    ) {
        $this->pending = new \WeakMap();
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $model = $event->getData('object');
        if (!$model instanceof AbstractModel) {
            return;
        }
        try {
            $type = $this->values->type($model);
            if ($type === null) {
                return;
            }
            if (str_ends_with($event->getName(), '_before')) {
                unset($this->pending[$model]);
                if ($this->context->canCapture()) {
                    $this->begin($model, $type);
                }
            } elseif (isset($this->pending[$model])) {
                $pending = $this->pending[$model];
                unset($this->pending[$model]);
                $id = (int) $model->getId() ?: $pending['id'];
                if ($id > 0) {
                    $this->writer->write($type, (string) $id, $pending['values'], $this->values->read($type, $id, true));
                }
            }
        } catch (ConnectionException | DeadlockException | LockWaitException $exception) {
            throw $exception;
        } catch (\Throwable $error) {
            $this->recorder->reportFailure($error);
        }
    }

    private function begin(AbstractModel $model, string $type): void
    {
        $connection = $this->resource->getConnection();
        if ($model->getResource()->getConnection() !== $connection || $connection->getTransactionLevel() < 1) {
            $this->recorder->skip('capture_transaction_unavailable');
            return;
        }
        $id = (int) $model->getId();
        $this->pending[$model] = ['id' => $id, 'values' => $this->values->read($type, $id, true)];
    }

    public function _resetState(): void
    {
        $this->pending = new \WeakMap();
    }
}
