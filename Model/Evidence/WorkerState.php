<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class WorkerState
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** Serialize consumers across cron runners and Magento nodes sharing the journal database. */
    public function execute(string $worker, callable $work): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_admin_activity_evidence_state');
        $db->insertOnDuplicate($table, ['worker' => $worker], ['worker']);
        $db->beginTransaction();
        try {
            $state = $db->fetchRow($db->select()->from($table)->where('worker = ?', $worker)->forUpdate(true));
            $work($db, $state);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function update(AdapterInterface $db, string $worker, array $values): void
    {
        $db->update(
            $this->resource->getTableName('kramkit_admin_activity_evidence_state'),
            $values + ['updated_at' => gmdate('Y-m-d H:i:s')],
            ['worker = ?' => $worker]
        );
    }
}
