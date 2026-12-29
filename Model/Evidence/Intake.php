<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

class Intake
{
    public function __construct(
        private readonly Policy $policy,
        private readonly Rules $rules,
        private readonly RedactedEvent $redaction
    ) {
    }

    /** Persist the pending rule with the event itself, including in an enclosing business transaction. */
    public function detection(array $event): array
    {
        $signal = $this->policy->detect() ? $this->rules->signal($event) : null;
        return $signal === null ? [] : [
            'detection_pending' => 1,
            'pending_rule' => $signal[0],
            'pending_bucket' => $signal[1],
        ];
    }

    /** Freeze the redacted projection as part of the journal INSERT. */
    public function forwarding(array $event): array
    {
        return $this->policy->forward() ? [
            'forwarding_pending' => 1,
            'pending_evidence' => json_encode($this->redaction->payload($event), JSON_THROW_ON_ERROR),
        ] : [];
    }
}
