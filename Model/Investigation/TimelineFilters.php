<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class TimelineFilters
{
    public const PARAMETERS = ['changed_field', 'actor_id', 'channel', 'from_utc', 'to_utc'];
    public const FIELD_MAX_LENGTH = 512;
    public const CHANNELS = ['admin', 'rest', 'graphql', 'cli', 'cron', 'queue', 'bulk', 'system', 'unattributed', 'unknown'];

    private function __construct(
        private readonly array $values
    ) {
    }

    public static function fromInput(array $input): self
    {
        $field = self::value($input, 'changed_field');
        if ($field !== null && (!mb_check_encoding($field, 'UTF-8')
            || mb_strlen($field, 'UTF-8') > self::FIELD_MAX_LENGTH
            || preg_match('/[\x00-\x1F\x7F]/', $field))) {
            throw new LocalizedException(__('Enter a changed field name of up to %1 characters.',
                self::FIELD_MAX_LENGTH));
        }

        $actor = self::value($input, 'actor_id');
        if ($actor !== null && (!preg_match('/^[1-9][0-9]{0,9}$/D', $actor) || $actor > 4294967295)) {
            throw new LocalizedException(__('Enter a valid positive numeric Admin ID.'));
        }

        $channel = self::value($input, 'channel');
        if ($channel !== null && !in_array($channel, self::CHANNELS, true)) {
            throw new LocalizedException(__('Select a supported event channel.'));
        }

        $from = self::date(self::value($input, 'from_utc'), false);
        $to = self::date(self::value($input, 'to_utc'), true);
        if ($from !== null && $to !== null && $from > $to) {
            throw new LocalizedException(__('The UTC start time must be at or before the end time.'));
        }

        return new self(array_filter([
            'changed_field' => $field,
            'actor_id' => $actor,
            'channel' => $channel,
            'from_utc' => $from,
            'to_utc' => $to,
        ], static fn (?string $value): bool => $value !== null));
    }

    public function values(): array
    {
        return $this->values;
    }

    public function apply(Select $query): void
    {
        if (isset($this->values['actor_id'])) {
            $query->where('actor_id = ?', (int) $this->values['actor_id']);
        }
        if (isset($this->values['channel'])) {
            $query->where('channel = ?', $this->values['channel']);
        }
        if (isset($this->values['from_utc'])) {
            $query->where('occurred_at >= ?', $this->values['from_utc']);
        }
        if (isset($this->values['to_utc'])) {
            $query->where('occurred_at <= ?', $this->values['to_utc']);
        }
        if (isset($this->values['changed_field'])) {
            $field = $this->values['changed_field'];
            // Use complete JSON keys when present. Older summary-only rows can have a truncated final field.
            $db = $query->getConnection();
            $summary = $db->quoteInto(
                "LOCATE(CAST(? AS BINARY), CAST(CONCAT(', ', changed_fields, IF(CHAR_LENGTH(changed_fields) < 512,"
                . " ', ', '')) AS BINARY)) > 0",
                ', ' . $field . ', '
            );
            $json = $db->quoteInto('JSON_CONTAINS(JSON_KEYS(changes), JSON_QUOTE(?))', $field);
            $query->where(
                'CASE WHEN JSON_VALID(changes) THEN ' . $json
                . ' ELSE ' . (str_contains($field, ', ') ? '0' : $summary) . ' END',
                null,
                Select::TYPE_CONDITION
            );
        }
    }

    private static function value(array $input, string $key): ?string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) {
            throw new LocalizedException(__('Enter a single value for each timeline filter.'));
        }
        $value = trim($value, ' ');
        return $value === '' ? null : $value;
    }

    private static function date(?string $value, bool $upper): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = str_replace('T', ' ', $value);
        if (strlen($value) === 16) {
            $value .= $upper ? ':59' : ':00';
        }
        $date = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'))
            : false;
        if (!$date || $date->format('Y-m-d H:i:s') !== $value || $value < '1000-01-01 00:00:00') {
            throw new LocalizedException(__('Enter a valid UTC date and time.'));
        }
        return $value;
    }
}
