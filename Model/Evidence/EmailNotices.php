<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Mail\TransportInterface;

class EmailNotices
{
    private const WORKER = 'email';
    private const BATCH = 20;
    private const CLEANUP_BATCH = 500;
    private const BUDGET_NS = 2_000_000_000;
    private const MAX_AGE = 86_400;
    private const STALE_HANDOFF = 900;
    private const TERMINAL_RETENTION = 30 * 86_400;
    private const MAX_PREPARATION_FAILURES = 3;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $policy,
        private readonly WorkerState $state,
        private readonly FindingEmailMessage $message
    ) {
    }

    public function deliver(): void
    {
        if ($this->resource->getConnection()->getTransactionLevel() !== 0) {
            throw new \LogicException('Finding email must run outside an existing database transaction.');
        }
        $enabled = $this->policy->emailEnabled();
        $recipients = $enabled ? $this->policy->emailRecipientIds() : [];
        $this->state->execute(self::WORKER, function (AdapterInterface $db) use ($enabled, $recipients): void {
            $now = $this->now($db);
            $this->maintainQueue($db, $recipients, $now);
            $this->state->update($db, self::WORKER, ['status' => $enabled ? 'ready' : 'disabled']);
        });
        if (!$recipients) {
            return;
        }

        $deadline = hrtime(true) + self::BUDGET_NS;
        for ($index = 0; $index < self::BATCH && hrtime(true) < $deadline; ++$index) {
            $worked = false;
            $handoff = null;
            $this->state->execute(self::WORKER, function (AdapterInterface $db) use ($recipients, &$worked, &$handoff) {
                $now = $this->now($db);
                $notice = $this->nextNotice($db, $recipients, $now);
                if ($notice !== false) {
                    $worked = true;
                    $handoff = $this->prepareHandoff($db, $notice, $now);
                }
            });
            if ($handoff !== null) {
                [$notice, $address, $transport] = $handoff;
                $this->send($notice, $address, $transport);
            }
            if (!$worked) {
                break;
            }
        }
    }

    private function nextNotice(AdapterInterface $db, array $recipients, int $now): array|false
    {
        $table = $this->emailTable();
        $limit = $this->policy->alertLimit();
        $handoffs = $db->fetchPairs($db->select()->from($table, ['recipient_id', 'COUNT(*)'])
            ->where('recipient_id IN (?)', $recipients)->where('handoff_at > ?', $this->date($now - 3600))
            ->group('recipient_id'));
        $available = array_diff($recipients, array_keys(array_filter(
            $handoffs,
            static fn ($count): bool => (int) $count >= $limit
        )));
        if (!$available) {
            return false;
        }

        $query = $db->select()->from(['notice' => $table])
            ->joinLeft(
                ['finding' => $this->resource->getTableName('kramkit_admin_activity_finding')],
                'finding.finding_id = notice.finding_id',
                ['rule_code', 'resolved_at']
            )
            ->where('notice.status = ?', 'pending')
            ->where('notice.recipient_id IN (?)', array_values($available))
            ->where('notice.created_at > ?', $this->date($now - self::MAX_AGE))
            ->where('notice.retry_at IS NULL OR notice.retry_at <= ?', $this->date($now))
            ->order(['notice.created_at ASC', 'notice.notice_id ASC'])->limit(1);
        return $db->fetchRow($query);
    }

    private function prepareHandoff(AdapterInterface $db, array $notice, int $now): ?array
    {
        try {
            $address = $notice['rule_code'] !== null && $notice['resolved_at'] === null
                ? $this->message->recipientAddress((int) $notice['recipient_id'])
                : null;
            $transport = $address === null ? null : $this->message->prepare(
                $address,
                (int) $notice['finding_id'],
                $notice['rule_code']
            );
        } catch (\Throwable) {
            $this->updateNotice($db, $notice, 'pending', $this->preparationFailure($notice, $now));
            return null;
        }
        if ($transport === null) {
            $this->updateNotice($db, $notice, 'pending', $this->completed('suppressed', $now));
            return null;
        }

        // Commit before invoking the mail transport. No subsequent run can send a started handoff.
        $this->updateNotice($db, $notice, 'pending', [
            'status' => 'sending',
            'handoff_at' => $this->date($this->now($db)),
            'retry_at' => null,
        ]);
        return [$notice, $address, $transport];
    }

    private function send(array $notice, string $address, TransportInterface $transport): void
    {
        $db = $this->resource->getConnection();
        $now = $this->now($db);
        $recipient = (int) $notice['recipient_id'];
        try {
            $liveAddress = $this->policy->emailEnabled() && in_array($recipient, $this->policy->emailRecipientIds(), true)
                && $this->isOpen($db, (int) $notice['finding_id'])
                ? $this->message->recipientAddress($recipient) : null;
        } catch (\Throwable) {
            $this->updateNotice($db, $notice, 'sending', $this->preparationFailure($notice, $now) + ['handoff_at' => null]);
            return;
        }
        if ($liveAddress !== $address) {
            $values = $liveAddress === null
                ? $this->completed('suppressed', $now)
                : $this->preparationFailure($notice, $now);
            $this->updateNotice($db, $notice, 'sending', $values + ['handoff_at' => null]);
            return;
        }

        try {
            $transport->sendMessage();
            $status = 'handed_off';
        } catch (\Throwable) {
            // A transport exception does not establish whether the relay accepted the message.
            $status = 'uncertain';
        }
        $this->updateNotice($db, $notice, 'sending', $this->completed($status, $this->now($db)));
    }

    private function isOpen(AdapterInterface $db, int $findingId): bool
    {
        return (bool) $db->fetchOne(
            $db->select()->from($this->resource->getTableName('kramkit_admin_activity_finding'), 'finding_id')
                ->where('finding_id = ?', $findingId)->where('resolved_at IS NULL')
        );
    }

    private function preparationFailure(array $notice, int $now): array
    {
        $attempts = (int) $notice['attempts'] + 1;
        $values = $attempts >= self::MAX_PREPARATION_FAILURES
            ? $this->completed('failed', $now)
            : ['status' => 'pending', 'retry_at' => $this->date($now + 300 * $attempts)];
        return $values + ['attempts' => $attempts];
    }

    private function maintainQueue(AdapterInterface $db, array $recipients, int $now): void
    {
        $base = $db->select()->from($this->emailTable(), 'notice_id')->limit(self::CLEANUP_BATCH);
        $stale = (clone $base)->where('status = ?', 'sending')
            ->where('handoff_at <= ?', $this->date($now - self::STALE_HANDOFF))->order('handoff_at ASC');
        $this->completeBatch($db, $stale, 'sending', 'uncertain', $now);

        $pending = (clone $base)->where('status = ?', 'pending')->order('created_at ASC');
        $expired = (clone $pending)->where('created_at <= ?', $this->date($now - self::MAX_AGE));
        $this->completeBatch($db, $expired, 'pending', 'expired', $now);

        if ($recipients) {
            $pending->where('recipient_id NOT IN (?)', $recipients);
        }
        $this->completeBatch($db, $pending, 'pending', 'suppressed', $now);

        $old = $db->fetchCol((clone $base)
            ->where('completed_at <= ?', $this->date($now - self::TERMINAL_RETENTION))->order('completed_at ASC'));
        if ($old) {
            $db->delete($this->emailTable(), ['notice_id IN (?)' => $old]);
        }
    }

    private function completeBatch(AdapterInterface $db, Select $query, string $from, string $to, int $now): void
    {
        $ids = $db->fetchCol($query);
        if ($ids) {
            $db->update($this->emailTable(), $this->completed($to, $now), [
                'notice_id IN (?)' => $ids, 'status = ?' => $from,
            ]);
        }
    }

    private function updateNotice(AdapterInterface $db, array $notice, string $status, array $values): void
    {
        $db->update($this->emailTable(), $values, ['notice_id = ?' => $notice['notice_id'], 'status = ?' => $status]);
    }

    private function completed(string $status, int $now): array
    {
        return ['status' => $status, 'completed_at' => $this->date($now), 'retry_at' => null];
    }

    private function now(AdapterInterface $db): int
    {
        return (int) $db->fetchOne('SELECT UNIX_TIMESTAMP()');
    }

    private function date(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    private function emailTable(): string
    {
        return $this->resource->getTableName('kramkit_admin_activity_email_notice');
    }
}
