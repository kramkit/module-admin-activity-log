<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

class FieldChanges
{
    /** Compare stored strings exactly, including the difference between a missing row, NULL and an empty string. */
    public function compare(array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($before + $after) as $field) {
            $hadValue = array_key_exists($field, $before);
            $hasValue = array_key_exists($field, $after);
            if ($hadValue && $hasValue && $before[$field] === $after[$field]) {
                continue;
            }
            $changes[$field] = [
                'before' => $before[$field] ?? null,
                'after' => $after[$field] ?? null,
                'before_exists' => $hadValue,
                'after_exists' => $hasValue,
            ];
        }
        return $changes;
    }
}
