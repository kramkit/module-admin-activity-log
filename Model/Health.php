<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use KramKit\AdminActivityLog\Model\Evidence\Policy;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

class Health
{
    private const CRON_JOBS = [
        'detection' => ['kramkit_activity_detect', 300],
        'forwarding' => ['kramkit_activity_forward', 300],
        'verification' => ['kramkit_activity_verify', 900],
        'email' => ['kramkit_activity_email', 300],
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EventRecorder $recorder,
        private readonly Retention $retention,
        private readonly Policy $policy
    ) {
    }

    public function snapshot(bool $apply = false): array
    {
        $db = $this->resource->getConnection();
        $select = fn (string $table, array|string $fields): Select => $db->select()->from(
            $this->resource->getTableName('kramkit_admin_activity_' . $table),
            $fields
        );
        $eventTime = $this->queueColumns('occurred_at');
        $legacyProjection = $select('outbox', ['event_time' => new Expression(
            "CASE WHEN JSON_VALID(body) THEN JSON_UNQUOTE(JSON_EXTRACT(body, '$.occurred_at_utc')) END"
        )]);
        $legacyTime = "CASE WHEN event_time REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'"
            . ' THEN event_time END';
        $queues = [
            'delivery' => $this->queueTotals(
                $db,
                $select('event', $eventTime)->where('forwarding_pending = 1'),
                $db->select()->from(['legacy' => $legacyProjection], $this->queueColumns($legacyTime))
            ),
            'detection' => $this->queueTotals(
                $db,
                $select('event', $eventTime)->where('detection_pending = 1'),
                $select('signal', $eventTime)->where('evaluated_at IS NULL')
            ),
        ];
        $detection = $this->policy->detect();
        $forwarding = $this->policy->forward();
        $email = $this->policy->emailEnabled();
        $lastSuccess = $db->fetchPairs($db->select()->from($this->resource->getTableName('cron_schedule'), [
            'job_code', 'finished_at' => 'MAX(finished_at)',
        ])->where('job_code IN (?)', array_column(self::CRON_JOBS, 0))
            ->where('status = ?', 'success')->group('job_code'));
        $now = time();
        $emailRows = $db->fetchAll($select('email_notice', [
            'status', 'total' => 'COUNT(*)', 'oldest' => 'MIN(created_at)',
        ])->group('status'));
        $emailCounts = [];
        $oldestEmail = null;
        foreach ($emailRows as $row) {
            $emailCounts[$row['status']] = (int) $row['total'];
            if ($row['status'] === 'pending') {
                $oldestEmail = $row['oldest'];
            }
        }
        return [
            'last_event' => $db->fetchRow(
                $select('event', ['event_id', 'occurred_at'])->order('event_id DESC')->limit(1)
            ),
            'diagnostics' => $db->fetchAll($select('health', ['metric', 'incidents', 'last_seen'])),
            'detection' => $detection,
            'forwarding' => $forwarding,
            'finding_email' => [
                'enabled' => $email,
                'counts' => $emailCounts,
                'oldest_pending_at' => $oldestEmail,
                'oldest_pending_age_seconds' => $this->ageInSeconds($oldestEmail, $now),
            ],
        ] + $this->queueMetrics($queues, $now) + [
            'workers' => $db->fetchAll($select('evidence_state', [
                'worker', 'status', 'updated_at', 'delivered_sequence', 'verified_sequence',
            ])),
            'worker_heartbeats' => $this->heartbeats($lastSuccess, $detection, $forwarding, $email, $now),
            'deletion_enabled' => $this->retention->enabled(),
            'retention' => $apply ? $this->retention->prune() : $this->retention->preview(),
        ];
    }

    private function queueColumns(string $timeExpression): array
    {
        return [
            'pending' => 'COUNT(*)',
            'timestamped' => new Expression("COUNT($timeExpression)"),
            'oldest_at' => new Expression("MIN($timeExpression)"),
            'latest_at' => new Expression("MAX($timeExpression)"),
        ];
    }

    /**
     * Read both sources in one statement, including during a concurrent detection transfer.
     *
     * @param AdapterInterface $db
     * @param Select ...$sources
     * @return array
     */
    private function queueTotals(AdapterInterface $db, Select ...$sources): array
    {
        $queue = $db->select()->from(
            ['queue_sources' => $db->select()->union($sources, Select::SQL_UNION_ALL)],
            [
                'pending' => 'SUM(pending)', 'timestamped' => 'SUM(timestamped)',
                'oldest_at' => 'MIN(oldest_at)', 'latest_at' => 'MAX(latest_at)',
            ]
        );
        return $db->fetchRow($queue);
    }

    private function queueMetrics(array $queues, int $now): array
    {
        $metrics = [];
        foreach ($queues as $name => $queue) {
            $count = (int) $queue['pending'];
            $oldest = $queue['oldest_at'];
            // A valid older event must not hide a clock error in another source.
            $complete = (int) $queue['timestamped'] === $count && $count > 0
                && $this->ageInSeconds($queue['latest_at'], $now) !== null;
            $age = $complete ? $this->ageInSeconds($oldest, $now) : null;
            $metrics['pending_' . $name] = $count;
            $metrics['oldest_pending_' . $name . '_at'] = $age === null ? null : $oldest;
            $metrics['oldest_pending_' . $name . '_age_seconds'] = $age;
        }
        return $metrics;
    }

    private function heartbeats(array $lastSuccess, bool $detection, bool $forwarding, bool $email, int $now): array
    {
        $heartbeats = [];
        foreach (self::CRON_JOBS as $name => [$jobCode, $limit]) {
            $enabled = match ($name) {
                'detection' => $detection,
                'email' => $email,
                default => $forwarding,
            };
            $at = $lastSuccess[$jobCode] ?? null;
            $age = $this->ageInSeconds($at, $now);
            $heartbeats[$name] = [
                'last_success_at' => $at,
                'age_seconds' => $age,
                'stale_after_seconds' => $limit,
                'status' => match (true) {
                    !$enabled => 'disabled',
                    $at === null => 'missing',
                    $age === null => 'invalid',
                    $age > $limit => 'stalled',
                    default => 'current',
                },
            ];
        }
        return $heartbeats;
    }

    private function ageInSeconds(?string $at, int $now): ?int
    {
        if ($at === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $at || $date->getTimestamp() > $now) {
            return null;
        }
        return $now - $date->getTimestamp();
    }

    public function selfTest(): bool
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel()) {
            throw new \LogicException('Start the self-test outside any existing transaction.');
        }
        $events = $this->resource->getTableName('kramkit_admin_activity_event');
        $db->beginTransaction();
        try {
            $id = $this->recorder->record('diagnostic.self_test', 'observed');
            if (!$id) {
                return false;
            }
            $query = $db->select()->from($events, 'event_type')->where('event_id = ?', $id);
            $ok = $db->fetchOne($query) === 'diagnostic.self_test';
        } finally {
            $db->rollBack();
        }
        return $ok && $db->fetchOne($query) === false;
    }
}
