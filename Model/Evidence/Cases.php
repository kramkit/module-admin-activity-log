<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\App\ResourceConnection;

class Cases
{
    public const PAGE_SIZE = 30;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EventRecorder $recorder
    ) {
    }

    public function recent(?int $before = null): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_admin_activity_finding'))
            ->order('finding_id DESC')->limit(self::PAGE_SIZE + 1);
        if ($before !== null) {
            $query->where('finding_id < ?', $before);
        }
        return $db->fetchAll($query);
    }

    public function find(int $id): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('kramkit_admin_activity_finding'))
            ->where('finding_id = ?', $id)->limit(1));
        return $row === false ? null : $row;
    }

    /**
     * Include the reference ID when the supporting event has aged out of the journal.
     *
     * @param string[] $fields Fields selected from the event table by the caller's allowlist.
     */
    public function events(int $id, array $fields, string $scope = 'any'): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            ['reference' => $this->resource->getTableName('kramkit_admin_activity_finding_event')],
            ['reference_event_id' => 'event_id']
        )->joinLeft(
            ['event' => $this->resource->getTableName('kramkit_admin_activity_event')],
            'event.event_id = reference.event_id',
            array_unique(array_merge(['event_id'], $fields))
        )->where('reference.finding_id = ?', $id)->order('reference.event_id ASC');
        if ($scope === 'unscoped') {
            $query->where('event.event_id IS NOT NULL')->where('event.scope IS NULL');
        } elseif ($scope !== 'any') {
            $query->where('event.scope = ?', $scope);
        }
        return $db->fetchAll($query);
    }

    public function resolve(int $id, int $actorId, string $actorName): bool
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_admin_activity_finding');
        $db->beginTransaction();
        try {
            $changed = $db->update(
                $table,
                ['resolved_at' => gmdate('Y-m-d H:i:s')],
                ['finding_id = ?' => $id, 'resolved_at IS NULL']
            );
            if ($changed > 0 && $this->recorder->record(
                'evidence.finding_resolved',
                'success',
                $actorId,
                $actorName,
                'evidence_case',
                (string) $id
            ) === null) {
                throw new \RuntimeException('The case resolution could not be journaled.');
            }
            $db->commit();
            return $changed > 0;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
