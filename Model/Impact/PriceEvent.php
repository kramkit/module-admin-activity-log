<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

/** Identify a recorded physical product price transition without consulting live catalog data. */
final class PriceEvent
{
    public const FIELDS = ['price', 'special_price'];

    public static function positiveId(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value))) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    public static function supports(array $event): bool
    {
        return ($event['entity_type'] ?? null) === 'product'
            && ($event['outcome'] ?? null) === 'success'
            && self::positiveId($event['entity_id'] ?? null) !== null
            && self::storeId($event) !== null
            && self::changes($event) !== [];
    }

    public static function storeId(array $event): ?int
    {
        $scope = $event['scope'] ?? '';
        if ($scope === 'default/0') {
            return 0;
        }
        return is_string($scope) && preg_match('~^stores/([1-9][0-9]*)$~D', $scope, $match)
            ? self::positiveId($match[1])
            : null;
    }

    public static function changes(array $event): array
    {
        $json = $event['changes'] ?? null;
        $changes = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($changes)) {
            return [];
        }

        $result = [];
        foreach (self::FIELDS as $field) {
            $change = $changes[$field] ?? null;
            if (is_array($change) && self::validSide($change, 'before') && self::validSide($change, 'after')) {
                $result[$field] = $change;
            }
        }
        return $result;
    }

    private static function validSide(array $change, string $side): bool
    {
        if (!is_bool($change[$side . '_exists'] ?? null) || !array_key_exists($side, $change)) {
            return false;
        }
        $value = $change[$side];
        return $value === null || ($change[$side . '_exists'] && is_string($value)
            && ($value === '' || preg_match('/^-?[0-9]{1,20}(?:\.[0-9]{1,12})?$/D', $value)));
    }
}
