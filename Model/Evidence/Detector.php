<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Detector
{
    private const BATCH = 500;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $policy,
        private readonly Rules $rules,
        private readonly WorkerState $state
    ) {
    }

    /** Report work in either source, including legacy signals left by an earlier worker. */
    public function execute(): bool
    {
        $backlog = false;
        $this->state->execute('detection', function (AdapterInterface $db) use (&$backlog): void {
            $signals = $this->resource->getTableName('kramkit_admin_activity_signal');
            $events = $this->resource->getTableName('kramkit_admin_activity_event');
            $this->stage($db, $events, $signals);
            $pending = $db->select()->from($signals)->where('evaluated_at IS NULL')
                ->order(['event_id ASC', 'rule_code ASC'])->limit(self::BATCH + 1);
            $now = gmdate('Y-m-d H:i:s');

            $batch = $db->fetchAll($pending);
            $backlog = count($batch) > self::BATCH;
            if ($backlog) {
                array_pop($batch);
            }
            if ($batch) {
                $recipients = ['notice' => $this->activeRecipients($db, $this->policy->recipientIds())];
                if ($this->policy->emailEnabled()) {
                    $recipients['email_notice'] = $this->activeRecipients($db, $this->policy->emailRecipientIds());
                }
                $this->evaluateBatch($db, $batch, $recipients, $now);
                // Each rule is a distinct signal. A page boundary may split one event's rules.
                foreach ($this->byRule($batch) as $rule => $ids) {
                    $db->update($signals, ['evaluated_at' => $now], [
                        'event_id IN (?)' => $ids, 'rule_code = ?' => $rule, 'evaluated_at IS NULL',
                    ]);
                }
            }
            $backlog = $backlog || (bool) $db->fetchOne($db->select()->from($events, 'event_id')
                ->where('detection_pending = 1')->limit(1));
            $this->state->update($db, 'detection', ['status' => 'ready']);
        });
        return $backlog;
    }

    /** The worker lock, signal insert, flag clear and findings commit as one unit. */
    private function stage(AdapterInterface $db, string $events, string $signals): void
    {
        $batch = $db->fetchAll($db->select()->from($events, [
            'event_id', 'occurred_at', 'rule_code' => 'pending_rule', 'bucket' => 'pending_bucket',
        ])->where('detection_pending = 1')->order('event_id ASC')->limit(self::BATCH));
        if (!$batch) {
            return;
        }
        $db->insertMultiple($signals, $batch);
        $db->update($events, [
            'detection_pending' => 0,
            'pending_rule' => null,
            'pending_bucket' => null,
        ], ['event_id IN (?)' => array_column($batch, 'event_id')]);
    }

    private function evaluateBatch(AdapterInterface $db, array $batch, array $recipients, string $now): void
    {
        $evaluatedTimes = [];
        $knownWindows = [];
        $batchWindows = $this->qualifyingBatchWindows($batch);
        foreach ($batch as $signal) {
            $rule = $signal['rule_code'];
            $bucket = $signal['bucket'];
            $at = $signal['occurred_at'];
            if ($this->rules->windowSeconds($rule) === 0) {
                $this->evaluate($db, $signal, $recipients, $now, []);
                continue;
            }
            // Equal-time triggers select the same window, even when the supporting IDs differ.
            if (isset($evaluatedTimes[$rule][$bucket][$at])) {
                continue;
            }
            $evaluatedTimes[$rule][$bucket][$at] = true;
            $windows = $knownWindows[$rule][$bucket] ?? [];
            $start = $batchWindows[$rule][$bucket][$at] ?? $at;
            if ($this->overlaps($windows, $start, $at)) {
                continue;
            }
            $window = $this->evaluate($db, $signal, $recipients, $now, $windows);
            if ($window !== null) {
                $knownWindows[$rule][$bucket][] = $window;
            }
        }
    }

    /** The batch can prove a backward window qualifies. A finding still uses the exact indexed evidence. */
    private function qualifyingBatchWindows(array $batch): array
    {
        $times = [];
        foreach ($batch as $signal) {
            if ($this->rules->windowSeconds($signal['rule_code']) > 0) {
                $times[$signal['rule_code']][$signal['bucket']][] = $signal['occurred_at'];
            }
        }
        $windows = [];
        foreach ($times as $rule => $buckets) {
            $seconds = $this->rules->windowSeconds($rule);
            $previous = $this->rules->threshold($rule) - 1;
            foreach ($buckets as $bucket => $instants) {
                sort($instants, SORT_STRING);
                $count = count($instants);
                for ($index = $previous; $index < $count; ++$index) {
                    $at = $instants[$index];
                    $start = gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') - $seconds);
                    if ($instants[$index - $previous] >= $start) {
                        $windows[$rule][$bucket][$at] = $start;
                    }
                }
            }
        }
        return $windows;
    }

    private function overlaps(array $windows, string $start, string $end): bool
    {
        foreach ($windows as [$windowStart, $windowEnd]) {
            if ($windowEnd >= $start && $windowStart <= $end) {
                return true;
            }
        }
        return false;
    }

    private function evaluate(
        AdapterInterface $db,
        array $signal,
        array $recipients,
        string $now,
        array $knownWindows
    ): ?array {
        $rule = $signal['rule_code'];
        $window = $this->supportingEvents($db, $signal);
        if ($window === null) {
            return null;
        }
        [$start, $end, $ids] = $window;
        if ($this->overlaps($knownWindows, $start, $end)) {
            return null;
        }
        $findings = $this->resource->getTableName('kramkit_admin_activity_finding');
        $existing = $db->select()->from($findings, ['window_start', 'window_end'])->where('rule_code = ?', $rule);

        if ($this->rules->windowSeconds($rule) > 0) {
            $existing->where('bucket = ?', $signal['bucket'])
                ->where('window_end >= ?', $start)
                ->where('window_start <= ?', $end);
        } else {
            $existing->where('trigger_event_id = ?', $signal['event_id']);
        }
        $match = $db->fetchRow($existing->limit(1));
        if ($match !== false) {
            return [$match['window_start'], $match['window_end']];
        }

        $db->insert($findings, [
            'rule_code' => $rule,
            'bucket' => $signal['bucket'],
            'trigger_event_id' => $signal['event_id'],
            'window_start' => $start,
            'window_end' => $end,
            'created_at' => $now,
        ]);
        $findingId = (int) $db->lastInsertId($findings);
        $events = $this->resource->getTableName('kramkit_admin_activity_finding_event');
        $db->insertMultiple($events, array_map(
            static fn ($id): array => ['finding_id' => $findingId, 'event_id' => $id],
            $ids
        ));
        foreach (array_filter($recipients) as $channel => $userIds) {
            $notices = $this->resource->getTableName('kramkit_admin_activity_' . $channel);
            $db->insertMultiple($notices, array_map(
                static fn ($id): array => ['finding_id' => $findingId, 'recipient_id' => $id, 'created_at' => $now],
                $userIds
            ));
        }
        return [$start, $end];
    }

    private function supportingEvents(AdapterInterface $db, array $signal): ?array
    {
        $seconds = $this->rules->windowSeconds($signal['rule_code']);
        $at = $signal['occurred_at'];
        if ($seconds === 0) {
            return [$at, $at, [$signal['event_id']]];
        }

        $instant = strtotime($at . ' UTC');
        $needed = $this->rules->threshold($signal['rule_code']);
        $base = $db->select()
            ->from($this->resource->getTableName('kramkit_admin_activity_signal'), ['event_id', 'occurred_at'])
            ->where('rule_code = ?', $signal['rule_code'])
            ->where('bucket = ?', $signal['bucket'])
            ->where('event_id != ?', $signal['event_id'])
            ->limit($needed - 1);
        $before = (clone $base)->where('occurred_at >= ?', gmdate('Y-m-d H:i:s', $instant - $seconds))
            ->where('occurred_at <= ?', $at)->order(['occurred_at DESC', 'event_id DESC']);
        $future = (clone $base)->where('occurred_at > ?', $at)
            ->where('occurred_at <= ?', gmdate('Y-m-d H:i:s', $instant + $seconds))
            ->order(['occurred_at ASC', 'event_id ASC']);

        $events = array_reverse($db->fetchAll($before));
        $events[] = $signal;
        if (count($events) >= $needed) {
            return [gmdate('Y-m-d H:i:s', $instant - $seconds), $at, array_column($events, 'event_id')];
        }

        // A lower event ID can commit after later events have already been evaluated.
        foreach ($db->fetchAll($future) as $event) {
            $end = $event['occurred_at'];
            $start = gmdate('Y-m-d H:i:s', strtotime($end . ' UTC') - $seconds);
            $events[] = $event;
            $events = array_values(array_filter($events, static fn (array $item): bool => $item['occurred_at'] >= $start));
            if (count($events) >= $needed) {
                return [$start, $end, array_column($events, 'event_id')];
            }
        }
        return null;
    }

    private function activeRecipients(AdapterInterface $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $db->fetchCol(
            $db->select()->from($this->resource->getTableName('admin_user'), ['user_id'])
                ->where('user_id IN (?)', $ids)->where('is_active = 1')
        );
    }

    /** Give cleanup its own transaction even when new detection work keeps arriving. */
    public function prune(): bool
    {
        $more = false;
        $this->state->execute('detection', function (AdapterInterface $db) use (&$more): void {
            $signals = $this->resource->getTableName('kramkit_admin_activity_signal');
            $before = gmdate('Y-m-d H:i:s', time() - 86400);
            $expired = $db->fetchAll(
                $db->select()->from($signals, ['event_id', 'rule_code', 'evaluated_at'])
                    ->where('evaluated_at < ?', $before)->order('evaluated_at ASC')->limit(self::BATCH)
            );
            if ($expired) {
                // Protect the full evidence window on both sides of an outstanding handoff.
                $events = $this->resource->getTableName('kramkit_admin_activity_event');
                foreach ([$signals => 'evaluated_at IS NULL', $events => 'detection_pending = 1'] as $table => $flag) {
                    $first = $db->fetchOne($db->select()->from($table, ['MIN(occurred_at)'])->where($flag));
                    if (is_string($first)) {
                        $before = min($before, gmdate('Y-m-d H:i:s', strtotime($first . ' UTC') - 86400));
                    }
                }
                $expired = array_filter($expired, static fn (array $row): bool => $row['evaluated_at'] < $before);
                foreach ($this->byRule($expired) as $rule => $ids) {
                    $db->delete($signals, ['event_id IN (?)' => $ids, 'rule_code = ?' => $rule]);
                }
            }
            $findings = $this->resource->getTableName('kramkit_admin_activity_finding');
            $cases = $db->fetchCol(
                $db->select()->from($findings, ['finding_id'])->where(
                    'resolved_at < ?',
                    gmdate('Y-m-d H:i:s', time() - $this->policy->findingDays() * 86400)
                )->order('resolved_at ASC')->limit(self::BATCH)
            );
            if ($cases !== []) {
                $db->delete($findings, ['finding_id IN (?)' => $cases]);
            }
            $more = count($expired) === self::BATCH || count($cases) === self::BATCH;
        });
        return $more;
    }

    private function byRule(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['rule_code']][] = $row['event_id'];
        }
        return $groups;
    }
}
