<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

use Magento\Store\Model\Store;

final class PriceSource
{
    public static function isGlobal(mixed $setting): ?bool
    {
        // A new Magento website can have no explicit price scope setting.
        return match ($setting) {
            null, Store::PRICE_SCOPE_GLOBAL, (string) Store::PRICE_SCOPE_GLOBAL => true,
            Store::PRICE_SCOPE_WEBSITE, (string) Store::PRICE_SCOPE_WEBSITE => false,
            default => null,
        };
    }

    public static function fields(array $stored, int $storeId, bool $global): array
    {
        $default = $stored['default/0'] ?? [];
        $local = $storeId === 0 ? $default : ($stored['stores/' . $storeId] ?? []);
        $fields = [];
        foreach (PriceEvent::FIELDS as $field) {
            $exists = array_key_exists($field, $local);
            $sourceScope = !$global && $exists ? $storeId : 0;
            $source = $sourceScope === 0 ? $default : $local;
            $fields[$field] = [
                'stored' => $local[$field] ?? null,
                'stored_exists' => $exists,
                'source' => $source[$field] ?? null,
                'source_exists' => array_key_exists($field, $source),
                'source_store_id' => $sourceScope,
            ];
        }
        return $fields;
    }

    public static function indexState(array $indexRow, string $indexerState, array $regularSource): string
    {
        if (!($indexRow['available'] ?? false)) {
            return 'unavailable';
        }
        if (!array_key_exists('price', $indexRow)) {
            return $indexerState === 'stale' ? 'missing_stale' : 'missing';
        }
        if ($indexerState === 'stale') {
            return 'stale';
        }
        if ($indexRow['price'] === null || $indexRow['final_price'] === null || $regularSource['source'] === null) {
            return 'unknown';
        }
        if (self::normalize($indexRow['price']) !== self::normalize($regularSource['source'])) {
            return 'different';
        }
        return $indexerState;
    }

    private static function normalize(string $price): string
    {
        return str_contains($price, '.') ? rtrim(rtrim($price, '0'), '.') : $price;
    }
}
