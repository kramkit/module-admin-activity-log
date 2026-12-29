<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

use Magento\Framework\Exception\LocalizedException;

class Policy
{
    public const PLAN_LIFETIME = 900;
    public const WRITE_PERMISSION = 'Magento_Shipping::carriers';
    public const REQUEST_PERMISSION = 'KramKit_AdminActivityLog::correct';
    public const APPROVE_PERMISSION = 'KramKit_AdminActivityLog::approve';

    public function reasons(): array
    {
        return [
            'incorrect_rate' => __('Incorrect shipping price or threshold'),
            'ended_promotion' => __('Shipping promotion ended'),
            'accidental_override' => __('Unintended shipping override'),
        ];
    }

    public function source(array $event): array
    {
        $change = json_decode((string) $event['changes'], true)['value'] ?? [];
        if ($event['outcome'] !== 'success'
            || $event['entity_type'] !== 'config'
            || !Revision::supports($event['entity_id'])
            || !in_array($event['event_type'], ['config.created', 'config.updated', 'config.deleted'], true)
            || !preg_match('~^websites/([1-9][0-9]{0,9})$~D', (string) $event['scope'], $scope)
            || (int) $event['config_revision_epoch'] < 1
            || (int) $event['config_revision'] < 1
            || !is_bool($change['before_exists'] ?? null)
            || !is_bool($change['after_exists'] ?? null)
        ) {
            throw new LocalizedException(__('This event is outside the reviewed correction workflow.'));
        }

        $recordedBefore = $change['before_exists'] ? $this->numeric($change['before'] ?? null) : null;
        $recordedAfter = $change['after_exists'] ? $this->numeric($change['after'] ?? null) : null;
        if ($recordedBefore === $recordedAfter) {
            throw new LocalizedException(__('The source event has no reversible change.'));
        }

        // Preserve the original flat-rate review format for pending and completed RC2 plans.
        $target = $event['entity_id'] === Revision::PATH ? [] : ['path' => $event['entity_id']];
        return $target + [
            'websiteId' => (int) $scope[1],
            'epoch' => (int) $event['config_revision_epoch'],
            'revision' => (int) $event['config_revision'],
            'recordedBefore' => $recordedBefore,
            'recordedAfter' => $recordedAfter,
        ];
    }

    public function numeric(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $value)) {
            throw new LocalizedException(__('The correction requires a nonnegative numeric shipping amount.'));
        }

        return $value;
    }

    public function fingerprint(array $review): string
    {
        return hash('sha256', json_encode($review, JSON_THROW_ON_ERROR));
    }
}
