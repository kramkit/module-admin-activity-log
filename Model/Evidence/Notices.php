<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Notices
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $policy,
        private readonly WorkerState $state
    ) {
    }

    public function deliver(): void
    {
        $this->state->execute('notices', function (AdapterInterface $db): void {
            $recipients = array_values(array_unique(array_map('intval', $this->policy->recipientIds())));
            if ($recipients !== []) {
                $this->deliverRecipients($db, $recipients);
            }
            $this->state->update($db, 'notices', ['status' => 'ready']);
        });
    }

    private function deliverRecipients(AdapterInterface $db, array $recipients): void
    {
        $table = $this->resource->getTableName('kramkit_admin_activity_notice');
        $instant = time();
        $now = gmdate('Y-m-d H:i:s', $instant);
        $after = gmdate('Y-m-d H:i:s', $instant - 3600);
        $limit = $this->policy->alertLimit();
        $sent = $db->fetchPairs($db->select()->from($table, ['recipient_id', 'COUNT(*)'])
            ->where('recipient_id IN (?)', $recipients)->where('delivered_at > ?', $after)->group('recipient_id'));

        foreach ($recipients as $recipientId) {
            $remaining = $limit - (int) ($sent[$recipientId] ?? 0);
            if ($remaining <= 0) {
                continue;
            }
            $pending = $db->fetchCol($db->select()->from($table, ['finding_id'])
                ->where('recipient_id = ?', $recipientId)->where('delivered_at IS NULL')
                ->order(['created_at ASC', 'finding_id ASC'])->limit($remaining));
            if ($pending !== []) {
                $db->update($table, ['delivered_at' => $now], [
                    'finding_id IN (?)' => $pending,
                    'recipient_id = ?' => $recipientId,
                    'delivered_at IS NULL',
                ]);
            }
        }
    }

    public function unread(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $db = $this->resource->getConnection();
        $absoluteLimit = 50;
        return $db->fetchAll(
            $db->select()->from(['notice' => $this->resource->getTableName('kramkit_admin_activity_notice')])
                ->joinInner(
                    ['finding' => $this->resource->getTableName('kramkit_admin_activity_finding')],
                    'finding.finding_id = notice.finding_id',
                    ['rule_code']
                )->where('notice.recipient_id = ?', $userId)
                ->where('notice.delivered_at IS NOT NULL')
                ->where('notice.read_at IS NULL')
                ->order(['notice.delivered_at DESC', 'notice.finding_id DESC'])->limit($absoluteLimit)
        );
    }

    public function markRead(int $userId, int $findingId): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName('kramkit_admin_activity_notice'),
            ['read_at' => gmdate('Y-m-d H:i:s')],
            ['recipient_id = ?' => $userId, 'finding_id = ?' => $findingId, 'delivered_at IS NOT NULL', 'read_at IS NULL']
        );
    }
}
