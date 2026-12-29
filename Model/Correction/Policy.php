<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Policy
{
    public const PLAN_LIFETIME = 900;
    public const REQUEST_PERMISSION = 'KramKit_AdminActivityLog::correct';
    public const APPROVE_PERMISSION = 'KramKit_AdminActivityLog::approve';

    public function reasons(string $path): array
    {
        $reasons = ['accidental_override' => __('Unintended configuration override')];
        if ($path === Targets::FLAT_RATE || $path === Targets::FREE_SHIPPING) {
            return [
                'incorrect_rate' => __('Incorrect shipping price or threshold'),
                'ended_promotion' => __('Shipping promotion ended'),
            ] + $reasons;
        }
        return ['incorrect_setting' => __('Incorrect configuration value')] + $reasons;
    }

    public function source(array $event): array
    {
        $change = json_decode((string) $event['changes'], true)['value'] ?? [];
        $path = $event['entity_id'];
        if ($event['outcome'] !== 'success'
            || $event['entity_type'] !== 'config'
            || !Revision::supports($path)
            || !in_array($event['event_type'], ['config.created', 'config.updated', 'config.deleted'], true)
            || !preg_match('~^websites/([1-9][0-9]{0,9})$~D', (string) $event['scope'], $scope)
            || (int) $event['config_revision_epoch'] < 1
            || (int) $event['config_revision'] < 1
            || !is_bool($change['before_exists'] ?? null)
            || !is_bool($change['after_exists'] ?? null)
        ) {
            throw new LocalizedException(__('This event is outside the reviewed correction workflow.'));
        }

        $expectedAction = !$change['before_exists'] ? 'config.created'
            : ($change['after_exists'] ? 'config.updated' : 'config.deleted');
        if ($event['event_type'] !== $expectedAction) {
            throw new LocalizedException(__('The source event does not match the recorded change.'));
        }
        $recordedBefore = $change['before_exists'] ? $this->storedValue($path, $change['before'] ?? null) : null;
        $recordedAfter = $change['after_exists'] ? $this->storedValue($path, $change['after'] ?? null) : null;
        if ($recordedBefore === $recordedAfter) {
            throw new LocalizedException(__('The source event has no reversible change.'));
        }

        // Preserve the format of archived Flat Rate reviews and their fingerprints.
        $target = $path === Targets::FLAT_RATE ? [] : ['path' => $path];
        return $target + [
            'websiteId' => (int) $scope[1],
            'epoch' => (int) $event['config_revision_epoch'],
            'revision' => (int) $event['config_revision'],
            'recordedBefore' => $recordedBefore,
            'recordedAfter' => $recordedAfter,
        ];
    }

    public function storedValue(string $path, mixed $value): string
    {
        $type = Targets::type($path);
        if ($type === 'flag') {
            if ($value !== '0' && $value !== '1') {
                throw new LocalizedException(__('The correction requires a stored Yes or No value.'));
            }
            return $value;
        }

        if ($type === null || !is_string($value) || !preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $value)) {
            throw new LocalizedException(__('The correction requires a supported nonnegative amount.'));
        }
        if ($type === 'positive_amount' && strspn($value, '0.') === strlen($value)) {
            throw new LocalizedException(__('The minimum order amount must be greater than zero.'));
        }
        return $value;
    }

    public function defaultValue(string $path, mixed $value): ?string
    {
        return $value === null && Targets::defaultOptional($path) ? null : $this->storedValue($path, $value);
    }

    public function label(string $path): Phrase
    {
        return match ($path) {
            Targets::FLAT_RATE => __('Flat Rate price'),
            Targets::FREE_SHIPPING => __('Free Shipping minimum order amount'),
            Targets::FLAT_RATE_ENABLED => __('Flat Rate availability'),
            Targets::FREE_SHIPPING_ENABLED => __('Free Shipping availability'),
            Targets::GUEST_CHECKOUT => __('Allow Guest Checkout'),
            Targets::MINIMUM_ORDER_ENABLED => __('Minimum Order Amount validation'),
            Targets::MINIMUM_ORDER_AMOUNT => __('Minimum Order Amount'),
            default => __('Configuration setting'),
        };
    }

    public function impact(string $path): ?Phrase
    {
        return match ($path) {
            Targets::FREE_SHIPPING => __('A lower or missing minimum can make more orders eligible for free shipping.'),
            Targets::FLAT_RATE_ENABLED, Targets::FREE_SHIPPING_ENABLED => __(
                'This can add or remove a delivery method for eligible shoppers. Review the other carrier settings.'
            ),
            Targets::GUEST_CHECKOUT => __('This can change whether shoppers need an account to place an order.'),
            Targets::MINIMUM_ORDER_ENABLED, Targets::MINIMUM_ORDER_AMOUNT => __(
                'This can change which carts meet the order minimum. Review the enablement and amount together.'
            ),
            default => null,
        };
    }

    public function labelValue(string $path, ?string $value, bool $effective = false): string|Phrase
    {
        if ($value === null && !$effective) {
            return __('Inherit the configured default');
        }
        if (Targets::type($path) === 'flag') {
            return $value === '1' ? __('Yes') : __('No');
        }
        return $value ?? __('No minimum configured');
    }

    public function fingerprint(array $review): string
    {
        return hash('sha256', json_encode($review, JSON_THROW_ON_ERROR));
    }
}
