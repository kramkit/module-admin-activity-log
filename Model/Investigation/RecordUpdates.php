<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

use KramKit\AdminActivityLog\Model\Target;
use Magento\Framework\App\ResourceConnection;

/** Cross-scope activity for an authorized native record, without personal fields or stored values. */
class RecordUpdates
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Target $targets
    ) {
    }

    public function recent(string $type, int $id, int $after = 0): ?array
    {
        if ($id < 1 || $after < 0 || !$this->targets->route($type)) {
            return null;
        }
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from(
            $this->resource->getTableName('kramkit_admin_activity_event'),
            ['event_id', 'occurred_at', 'event_type', 'scope', 'changed_fields']
        )->where('entity_type = ?', $type)->where('entity_id = ?', (string) $id)
            ->where('event_id > ?', $after)->order('event_id DESC')->limit(5));
    }
}
