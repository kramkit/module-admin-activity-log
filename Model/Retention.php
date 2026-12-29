<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

class Retention
{
    private const GROUPS = ['auth', 'catalog', 'config', 'business', 'governance', 'legacy'];
    private const BATCH = 250;
    private const PATH = 'kramkit_admin_activity/retention/';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly WorkerState $state,
        private readonly EventRecorder $events
    ) {
    }

    public static function group(string $type): string
    {
        return match (explode('.', $type, 2)[0]) {
            'auth', 'session' => 'auth',
            'product', 'category', 'source_item' => 'catalog',
            'config' => 'config',
            'admin_user', 'role', 'integration', 'correction', 'evidence', 'policy', 'finding' => 'governance',
            default => 'business',
        };
    }

    public function enabled(): bool
    {
        return (string) $this->config->getValue(self::PATH . 'enabled') === '1';
    }

    public function preview(): array
    {
        return $this->batch($this->resource->getConnection(), false);
    }

    public function prune(): array
    {
        $summary = [];
        $this->state->execute('retention', function (AdapterInterface $db) use (&$summary): void {
            $summary = $this->batch($db, true);
            $this->state->update($db, 'retention', ['status' => 'complete']);
        });
        return $summary;
    }

    public function hold(int $id, bool $held, int $actor, string $name): void
    {
        $db = $this->resource->getConnection();
        $events = $this->table('event');
        $db->beginTransaction();
        try {
            $current = $db->fetchOne($db->select()->from($events, 'held')->where('event_id = ?', $id)->forUpdate());
            if ($current === false || (bool) $current === $held) {
                throw new LocalizedException(__('Refresh the event and check its current hold status.'));
            }
            $db->update($events, ['held' => (int) $held], ['event_id = ?' => $id]);
            if (!$this->events->record(
                $held ? 'policy.hold' : 'policy.release',
                'success',
                $actor,
                $name,
                'event',
                (string) $id,
                scope: 'default/0',
                parentEventId: $id
            )) {
                throw new LocalizedException(__('The hold could not be recorded.'));
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private function batch(AdapterInterface $db, bool $apply): array
    {
        $now = time();
        $events = $this->table('event');
        $summary = [];
        $due = gmdate('Y-m-d H:i:s', $now);
        $network = $db->select()->from($events, 'event_id')
            ->where('network_expires_at <= ?', $due)->order('network_expires_at')
            ->limit(self::BATCH)->forUpdate($apply);
        $ids = $db->fetchCol($network);
        $summary['network'] = ['cutoff' => $due, 'eligible' => count($ids), 'processed' => $apply && $ids
            ? $db->update($events, ['network_address' => null, 'network_expires_at' => null], ['event_id IN (?)' => $ids])
            : 0];

        foreach (self::GROUPS as $group) {
            $path = self::PATH . $group . '_days';
            $interval = (string) $this->config->getValue($path);
            if (!PolicyValue::valid($path, $interval)) {
                $summary[$group] = ['cutoff' => 'invalid', 'eligible' => 0, 'processed' => 0];
                continue;
            }
            $cutoff = gmdate('Y-m-d H:i:s', $now - (int) $interval * 86400);
            $delete = $apply && $this->enabled();
            $query = $db->select()->from(['e' => $events], 'event_id')
                ->where('retention_group = ?', $group)->where('occurred_at < ?', $cutoff)->where('held = 0')
                ->where('detection_pending = 0')->where('forwarding_pending = 0')
                ->order(['occurred_at', 'event_id'])->limit(self::BATCH)->forUpdate($delete);
            foreach (['signal' => 'event_id', 'outbox' => 'event_id', 'finding_event' => 'event_id',
                'correction' => 'source_event_id', 'correction_receipt' => 'receipt_event_id'] as $table => $column) {
                $name = $table === 'correction_receipt' ? 'correction' : $table;
                $protected = $db->select()->from(['p' => $this->table($name)], $column)
                    ->where("p.$column = e.event_id");
                $query->where('NOT EXISTS (' . $protected . ')');
            }
            $ids = $db->fetchCol($query);
            $summary[$group] = ['cutoff' => $cutoff, 'eligible' => count($ids), 'processed' => $delete && $ids
                ? $db->delete($events, ['event_id IN (?)' => $ids, 'held = ?' => 0]) : 0];
        }
        return $summary;
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_admin_activity_' . $name);
    }
}
