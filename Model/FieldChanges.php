<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

class FieldChanges
{
    /** Stream edited and removed scopes first, then additions. Keep memory bounded on multi-store saves. */
    public function byScope(array $before, array $after): \Generator
    {
        foreach ($before as $scope => $values) {
            $current = $after[$scope] ?? [];
            if ($values === $current) {
                continue;
            }
            $changes = $this->compare($values, $current);
            if ($changes) {
                yield $scope => $changes;
            }
        }
        foreach ($after as $scope => $values) {
            if (!isset($before[$scope]) && $values) {
                yield $scope => $this->compare([], $values);
            }
        }
    }

    /** Compare stored strings exactly, including the difference between a missing row, NULL and an empty string. */
    public function compare(array $before, array $after): array
    {
        if ($before === $after) {
            return [];
        }
        $changes = [];
        foreach ($before as $field => $old) {
            $present = array_key_exists($field, $after);
            if (!$present || $old !== $after[$field]) {
                $changes[$field] = [
                    'before' => $old,
                    'after' => $after[$field] ?? null,
                    'before_exists' => true,
                    'after_exists' => $present,
                ];
            }
        }
        foreach ($after as $field => $new) {
            if (!array_key_exists($field, $before)) {
                $changes[$field] = [
                    'before' => null,
                    'after' => $new,
                    'before_exists' => false,
                    'after_exists' => true,
                ];
            }
        }
        return $changes;
    }
}
