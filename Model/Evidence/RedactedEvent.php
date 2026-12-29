<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

/** External evidence uses a fixed projection and collapses unknown operation names. */
class RedactedEvent
{
    private const FAMILIES = [
        'auth', 'product', 'config', 'admin_user', 'role', 'integration', 'cms_page', 'cms_block',
        'category', 'order', 'creditmemo', 'sales_rule', 'source_item', 'inventory', 'request', 'operation', 'audit',
        'policy', 'correction', 'evidence', 'import',
    ];
    private const ACTIONS = [
        'credentials_accepted', 'credentials_rejected', 'logout', 'session_observed', 'session_terminated',
        'corrected', 'created', 'updated', 'deleted', 'grants_updated', 'started', 'completed', 'failed', 'cancelled',
        'case_export', 'journal_export', 'finding_resolved', 'hold', 'release', 'row_rejected', 'applied', 'rejected', 'approved', 'requested',
    ];
    private const CHANNELS = ['admin', 'rest', 'graphql', 'cli', 'cron', 'queue', 'bulk', 'system', 'unattributed', 'unknown'];
    private const OUTCOMES = ['success', 'failure', 'committed', 'denied', 'observed', 'unknown'];

    public static function channel(array $event): string
    {
        $channel = $event['channel'] ?? '';
        return in_array($channel, self::CHANNELS, true) ? $channel : 'unknown';
    }

    public function project(int $eventId, array $event): array
    {
        return ['event_id' => $eventId] + $this->payload($event);
    }

    public function payload(array $event): array
    {
        $outcome = (string) $event['outcome'];

        return [
            'occurred_at_utc' => (string) $event['occurred_at'],
            'operation' => self::operation((string) $event['event_type']),
            'outcome' => in_array($outcome, self::OUTCOMES, true) ? $outcome : 'unknown',
            'channel' => self::channel($event),
            'parent_event_id' => isset($event['parent_event_id']) ? (int) $event['parent_event_id'] : null,
        ];
    }

    /** Reconstruct the exact v1 event from either queue and enforce the receipt's privacy allowlist. */
    public static function restore(int $eventId, ?string $body, bool $legacy): array
    {
        try {
            $payload = $body === null ? null : json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        if ($legacy) {
            if (($payload['event_id'] ?? null) !== $eventId) {
                throw new SinkException(SinkException::INTEGRITY_ERROR);
            }
            unset($payload['event_id']);
        }
        if (!is_array($payload) || array_keys($payload) !== [
            'occurred_at_utc', 'operation', 'outcome', 'channel', 'parent_event_id',
        ] || !is_string($payload['occurred_at_utc'])
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $payload['occurred_at_utc'])
            || !is_string($payload['operation']) || self::operation($payload['operation']) !== $payload['operation']
            || !in_array($payload['outcome'], self::OUTCOMES, true)
            || !in_array($payload['channel'], self::CHANNELS, true)
            || ($payload['parent_event_id'] !== null && (!is_int($payload['parent_event_id']) || $payload['parent_event_id'] < 0))
        ) {
            throw new SinkException(SinkException::INTEGRITY_ERROR);
        }
        return ['event_id' => $eventId] + $payload;
    }

    private static function operation(string $name): string
    {
        $parts = explode('.', $name, 2);
        return count($parts) === 2 && in_array($parts[0], self::FAMILIES, true) && in_array($parts[1], self::ACTIONS, true)
            ? $name : 'activity.event';
    }
}
