<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

use KramKit\AdminActivityLog\Model\Correction\Targets;

class CheckoutValue
{
    public const MISSING = ['state' => 'missing', 'value' => null];

    public static function kind(string $path): ?string
    {
        return Targets::type($path) ?? match ($path) {
            'payment/checkmo/active', 'payment/banktransfer/active', 'payment/cashondelivery/active' => 'flag',
            default => null,
        };
    }

    public static function stored(string $kind, mixed $value): array
    {
        return match ($value) {
            null => ['state' => 'null', 'value' => null],
            '' => ['state' => 'empty', 'value' => null],
            default => self::validated($kind, $value),
        };
    }

    public static function resolved(string $kind, mixed $value): array
    {
        if ($value === null) {
            return self::MISSING;
        }
        if ($kind === 'flag' && is_bool($value)) {
            $value = (int) $value;
        } elseif ($kind !== 'flag' && is_float($value) && is_finite($value)) {
            $decimal = sprintf('%.12F', $value);
            if ((float) $decimal === $value) {
                $value = rtrim(rtrim($decimal, '0'), '.');
            }
        }
        return self::validated($kind, $value);
    }

    private static function validated(string $kind, mixed $value): array
    {
        $number = is_string($value) || is_int($value) ? (string) $value : '';
        $valid = $kind === 'flag'
            ? in_array($number, ['0', '1'], true)
            : preg_match('/^[0-9]{1,20}(?:\.[0-9]{1,12})?$/D', $number) === 1
                && ($kind === 'amount' || ($kind === 'positive_amount' && strpbrk($number, '123456789') !== false));
        return $valid ? ['state' => 'value', 'value' => $number] : ['state' => 'invalid', 'value' => null];
    }

    public static function recordedComparison(array $recorded, bool $exists, array $stored): string
    {
        if ($exists !== ($stored['state'] !== 'missing')) {
            return 'different';
        }
        if (!$exists) {
            return 'same';
        }
        if ($recorded['state'] === 'invalid' || $stored['state'] === 'invalid') {
            return 'unknown';
        }
        return $recorded === $stored ? 'same' : 'different';
    }

    public static function resolvedComparison(array $stored, array $resolved): string
    {
        if ($stored['state'] === 'missing' && $resolved['state'] === 'value') {
            return 'resolved_only';
        }
        if ($stored['state'] !== 'value' || $resolved['state'] !== 'value') {
            return 'unknown';
        }
        return self::normalize($stored['value']) === self::normalize($resolved['value']) ? 'same' : 'different';
    }

    private static function normalize(string $number): string
    {
        $parts = explode('.', $number, 2);
        return ltrim($parts[0], '0') . '.' . rtrim($parts[1] ?? '', '0');
    }
}
