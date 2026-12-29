<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\App\ResourceConnection;

class Diagnostics
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function increment(string $metric): void
    {
        try {
            $db = $this->resource->getConnection();
            $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_admin_activity_health'));
            $db->query(
                "INSERT INTO {$table} (metric, incidents, last_seen) VALUES (?, 1, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE incidents = incidents + 1, last_seen = UTC_TIMESTAMP()",
                [$metric]
            );
        } catch (\Throwable) {
            // Storage itself may be offline. The standard application logger is independent.
        }
    }
}
