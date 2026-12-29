<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Forwarder
{
    private const SEND_BATCH = 50;
    private const SEND_BATCHES = 20;
    private const VERIFY_BATCH = 1000;
    private const VERIFY_BATCHES = 10;
    private const BUDGET_NS = 2_000_000_000;
    private const WORKER = 'forwarding';
    private const EVENTS = 'kramkit_admin_activity_event';
    private const OUTBOX = 'kramkit_admin_activity_outbox';
    private const RESET_VERIFICATION = [
        'verified_sequence' => 0,
        'verified_digest' => null,
        'verify_target' => 0,
        'verify_target_digest' => null,
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $policy,
        private readonly WorkerState $state,
        private readonly FileSink $sink
    ) {
    }

    public function deliver(): void
    {
        if ($this->policy->forward()) {
            $this->sendPending();
        }
    }

    /** Explicit maintenance operation. Cron continues to respect the capture policy. */
    public function drain(): void
    {
        $this->sendPending();
        $this->verifyReceipts();
    }

    private function sendPending(): void
    {
        $deadline = hrtime(true) + self::BUDGET_NS;
        for ($batch = 0; $batch < self::SEND_BATCHES; ++$batch) {
            $continue = false;
            $this->state->execute(
                self::WORKER,
                function (AdapterInterface $db, array $state) use ($deadline, &$continue): void {
                    $continue = $this->deliverBatch($db, $state, $deadline);
                }
            );
            if (!$continue || hrtime(true) >= $deadline) {
                break;
            }
        }
    }

    private function deliverBatch(AdapterInterface $db, array $state, int $deadline): bool
    {
        if ($state['status'] === SinkException::INTEGRITY_ERROR) {
            return false;
        }
        $cursor = (int) $state['delivered_sequence'];
        $digest = $state['delivered_digest'];
        $streamId = $state['sink_id'];
        $acknowledged = [];
        $pending = null;
        $status = 'ready';

        try {
            [$directory, $streamId] = $this->open($state);
            for ($index = 0; $index < self::SEND_BATCH; ++$index) {
                $sequence = $cursor + 1;
                $receipt = $this->sink->read($directory, $streamId, $sequence, false);
                if ($receipt !== null) {
                    $eventId = $receipt['event']['event_id'];
                    $legacy = $this->validatePendingReceipt($db, $receipt, $digest, $acknowledged);
                } else {
                    $pending ??= $this->pendingRows($db, self::SEND_BATCH - $index, $acknowledged === []
                        ? [] : ['event_id NOT IN (?)' => array_keys($acknowledged)]);
                    $eventId = array_key_first($pending);
                    if ($eventId === null) {
                        break;
                    }
                    $record = $pending[$eventId];
                    $legacy = $record['legacy'];
                    $event = RedactedEvent::restore($eventId, $record['body'], $legacy);
                    $receipt = $this->sink->write($directory, $streamId, $sequence, $digest, $event);
                }

                // Synchronize each name before publishing its successor, so a crash can lose only the last name.
                $this->sink->syncDirectory($directory);
                $acknowledged[$eventId] = $legacy;
                unset($pending[$eventId]);
                $cursor = $sequence;
                $digest = $receipt['digest'];
                if (hrtime(true) >= $deadline) {
                    break;
                }
            }
        } catch (SinkException $error) {
            $status = $error->getMessage();
        }

        $this->acknowledge($db, $acknowledged);
        $values = [
            'status' => $status,
            'sink_id' => $status === 'ready' || $acknowledged !== [] ? $streamId : $state['sink_id'],
            'delivered_sequence' => $cursor,
            'delivered_digest' => $digest,
        ];
        if ($status === SinkException::INTEGRITY_ERROR) {
            $values += self::RESET_VERIFICATION;
        }
        $this->state->update($db, self::WORKER, $values);

        return $status === 'ready' && count($acknowledged) === self::SEND_BATCH;
    }

    private function validatePendingReceipt(AdapterInterface $db, array $receipt, ?string $digest, array $seen): bool
    {
        // A receipt can survive a rolled-back batch and precede an event that committed later.
        $eventId = $receipt['event']['event_id'];
        if (isset($seen[$eventId]) || $receipt['previous_digest'] !== $digest) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        $record = $this->pendingRows($db, 1, ['event_id = ?' => $eventId])[$eventId] ?? null;
        if ($record === null || $receipt['event'] !== RedactedEvent::restore($eventId, $record['body'], $record['legacy'])
        ) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        return $record['legacy'];
    }

    /** Read one bounded candidate set per queue. Existing receipt lookups use the same projections by ID. */
    private function pendingRows(AdapterInterface $db, int $limit, array $where): array
    {
        $sources = [
            self::OUTBOX => $db->select()->from($this->resource->getTableName(self::OUTBOX), ['event_id', 'body']),
            self::EVENTS => $db->select()->from($this->resource->getTableName(self::EVENTS), [
                'event_id', 'body' => 'pending_evidence',
            ])->where('forwarding_pending = 1'),
        ];
        $rows = [];
        foreach ($sources as $source => $query) {
            foreach ($where as $condition => $value) {
                $query->where($condition, $value);
            }
            foreach ($db->fetchAll($query->order('event_id ASC')->limit($limit)) as $record) {
                $eventId = (int) $record['event_id'];
                if (isset($rows[$eventId])) {
                    throw new SinkException(SinkException::INTEGRITY_ERROR);
                }
                $rows[$eventId] = ['legacy' => $source === self::OUTBOX, 'body' => $record['body']];
            }
        }
        ksort($rows);
        return $rows;
    }

    private function acknowledge(AdapterInterface $db, array $acknowledged): void
    {
        $legacy = array_keys($acknowledged, true, true);
        if ($legacy !== []) {
            $db->delete($this->resource->getTableName(self::OUTBOX), ['event_id IN (?)' => $legacy]);
        }
        $current = array_keys($acknowledged, false, true);
        if ($current !== []) {
            $db->update($this->resource->getTableName(self::EVENTS), [
                'forwarding_pending' => 0,
                'pending_evidence' => null,
            ], ['event_id IN (?)' => $current, 'forwarding_pending = ?' => 1]);
        }
    }

    public function verify(): void
    {
        if ($this->policy->forward()) {
            $this->verifyReceipts();
        }
    }

    private function verifyReceipts(): void
    {
        $deadline = hrtime(true) + self::BUDGET_NS;
        for ($batch = 0; $batch < self::VERIFY_BATCHES; ++$batch) {
            $continue = false;
            $this->state->execute(
                self::WORKER,
                function (AdapterInterface $db, array $state) use ($deadline, &$continue): void {
                    $continue = $this->verifyBatch($db, $state, $deadline);
                }
            );
            if (!$continue || hrtime(true) >= $deadline) {
                break;
            }
        }
    }

    private function verifyBatch(AdapterInterface $db, array $state, int $deadline): bool
    {
        try {
            [$directory, $streamId] = $this->open($state);
            $checked = (int) $state['verified_sequence'];
            $digest = $state['verified_digest'];
            $target = (int) $state['verify_target'];
            $targetDigest = $state['verify_target_digest'];
            if ($checked >= $target) {
                $checked = 0;
                $digest = null;
                $target = (int) $state['delivered_sequence'];
                $targetDigest = $state['delivered_digest'];
            }
            $end = min($checked + self::VERIFY_BATCH, $target);
            while ($checked < $end) {
                $receipt = $this->sink->read($directory, $streamId, ++$checked, true);
                if ($receipt['previous_digest'] !== $digest) {
                    throw new SinkException(SinkException::INTEGRITY_ERROR);
                }
                $digest = $receipt['digest'];
                if (hrtime(true) >= $deadline) {
                    break;
                }
            }
            if ($checked === $target && $digest !== $targetDigest) {
                throw new SinkException(SinkException::INTEGRITY_ERROR);
            }
            $status = $state['status'] ?? 'ready';
            if ($checked === $target && $status === SinkException::INTEGRITY_ERROR) {
                $this->verifyPendingHead($db, $directory, $streamId, $checked, $digest);
                $status = 'ready';
            }
            $this->state->update($db, self::WORKER, [
                'sink_id' => $streamId,
                'verified_sequence' => $checked,
                'verified_digest' => $digest,
                'verify_target' => $target,
                'verify_target_digest' => $targetDigest,
                'status' => $status,
            ]);
            return $checked < $target;
        } catch (SinkException $error) {
            $this->state->update($db, self::WORKER, self::RESET_VERIFICATION + [
                'status' => $state['status'] === SinkException::INTEGRITY_ERROR
                    ? SinkException::INTEGRITY_ERROR
                    : $error->getMessage(),
            ]);
            return false;
        }
    }

    /** Check the hand-off to delivery before lifting an integrity failure. */
    private function verifyPendingHead(
        AdapterInterface $db,
        string $directory,
        string $streamId,
        int $cursor,
        ?string $digest
    ): void {
        $receipt = $this->sink->read($directory, $streamId, $cursor + 1, false);
        if ($receipt !== null) {
            $this->validatePendingReceipt($db, $receipt, $digest, []);
            return;
        }

        $pending = $this->pendingRows($db, self::SEND_BATCH, []);
        foreach (array_slice($pending, 0, self::SEND_BATCH, true) as $eventId => $record) {
            RedactedEvent::restore($eventId, $record['body'], $record['legacy']);
        }
    }

    private function open(array $state): array
    {
        [$directory, $streamId] = $this->sink->open($this->policy->forwardDirectory());
        if ($state['sink_id'] !== null && $streamId !== $state['sink_id']) {
            throw new SinkException(SinkException::WRONG_SINK);
        }
        $cursor = (int) $state['delivered_sequence'];
        if ($cursor > 0) {
            $tip = $this->sink->read($directory, $streamId, $cursor, true);
            if ($tip['digest'] !== $state['delivered_digest']) {
                throw new SinkException(SinkException::INTEGRITY_ERROR);
            }
        }
        return [$directory, $streamId];
    }
}
