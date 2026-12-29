<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Api;

/**
 * Appends allowlisted physical value changes in the adapter's default database transaction.
 *
 * @api
 */
interface CaptureJournalInterface
{
    /**
     * Supply scoped snapshots under the same lock and connection used to persist the entity.
     *
     * @param array<string, array<string, bool|int|string|null>> $before Locked physical values before the write.
     * @param array<string, array<string, bool|int|string|null>> $after Locked physical values after the write.
     */
    public function record(CaptureAdapterInterface $adapter, int $entityId, array $before, array $after): void;
}
