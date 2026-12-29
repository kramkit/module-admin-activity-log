<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;

class AtomicCapture
{
    public function __construct(private readonly EventRecorder $recorder)
    {
    }

    public function execute(
        AdapterInterface $connection,
        callable $read,
        callable $operation,
        callable $record
    ): mixed {
        $startLevel = $connection->getTransactionLevel();
        $connection->beginTransaction();
        try {
            try {
                $before = $read();
            } catch (ConnectionException | DeadlockException | LockWaitException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $this->recorder->reportFailure($error);
                $before = null;
            }

            $result = $operation();
            if ($before !== null) {
                try {
                    $record($before, $read());
                } catch (ConnectionException | DeadlockException | LockWaitException $error) {
                    throw $error;
                } catch (\Throwable $error) {
                    $this->recorder->reportFailure($error);
                }
            }
            $connection->commit();
            return $result;
        } catch (\Throwable $error) {
            while ($connection->getTransactionLevel() > $startLevel) {
                $connection->rollBack();
            }
            throw $error;
        }
    }
}
