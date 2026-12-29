<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

class RecordedChange
{
    public static function decode(?string $payload): array
    {
        $changes = json_decode((string) $payload, true);
        if (!is_array($changes)) {
            return [];
        }
        return array_filter(
            $changes,
            static fn ($change): bool => is_array($change)
                && array_key_exists('before', $change)
                && array_key_exists('after', $change)
                && is_bool($change['before_exists'] ?? null)
                && is_bool($change['after_exists'] ?? null)
        );
    }

    public static function format(mixed $value, bool $exists): string
    {
        if (!$exists) {
            return (string) __('No stored row');
        }
        return match ($value) {
            null => (string) __('Stored NULL'),
            '' => (string) __('Empty string'),
            true => 'true',
            false => 'false',
            default => is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) $value,
        };
    }
}
