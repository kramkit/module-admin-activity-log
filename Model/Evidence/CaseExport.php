<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class CaseExport
{
    public const DEFAULT_FIELDS = ['event_id', 'occurred_at', 'event_type', 'outcome', 'entity_type', 'entity_id', 'scope'];
    private const OPTIONAL_FIELDS = ['product_sku', 'channel', 'correlation_id', 'changed_fields', 'changes'];
    private const PERSONAL_FIELDS = ['actor_id', 'actor_name'];

    public function __construct(
        private readonly Cases $cases,
        private readonly Csv $csv,
        private readonly EventRecorder $recorder,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function fields(): array
    {
        $fields = array_merge(self::DEFAULT_FIELDS, self::OPTIONAL_FIELDS);
        return $this->authorization->isAllowed('KramKit_AdminActivityLog::personal')
            ? array_merge($fields, self::PERSONAL_FIELDS)
            : $fields;
    }

    public function generate(int $caseId, mixed $requestedFields, mixed $requestedScope, int $actorId, string $actorName): string
    {
        if ($actorId <= 0
            || !$this->authorization->isAllowed('KramKit_AdminActivityLog::view')
            || !$this->authorization->isAllowed('KramKit_AdminActivityLog::findings')
            || !$this->authorization->isAllowed('KramKit_AdminActivityLog::export')
        ) {
            throw new LocalizedException(__('You do not have permission to export case evidence.'));
        }
        if ($this->cases->find($caseId) === null) {
            throw new LocalizedException(__('The requested case could not be found.'));
        }

        $fields = [];
        $scope = 'any';
        try {
            $fields = $this->validateFields($requestedFields);
            $scope = $this->validateScope($requestedScope);
            $events = $this->cases->events($caseId, $fields, $scope);
            $available = array_values(array_filter($events, static fn (array $event): bool => $event['event_id'] !== null));
            if ($available === []) {
                throw new LocalizedException(__('No available case evidence matches the selected scope.'));
            }
            if (count($available) < count($events)) {
                throw new LocalizedException(__('Some case evidence is no longer available. Select an available scope before exporting.'));
            }
            $csv = $this->csv->encode($fields, $available);
        } catch (\Throwable $error) {
            $this->audit($caseId, $actorId, $actorName, 'failure', $scope, $fields, 0);
            throw $error;
        }

        if ($this->audit($caseId, $actorId, $actorName, 'success', $scope, $fields, count($available)) === null) {
            throw new LocalizedException(__('The download was blocked because the export could not be journaled.'));
        }
        return $csv;
    }

    private function validateFields(mixed $fields): array
    {
        if (!is_array($fields) || $fields === [] || count($fields) > count($this->fields())) {
            throw new LocalizedException(__('Choose one or more available fields.'));
        }
        $allowed = $this->fields();
        foreach ($fields as $field) {
            if (!is_string($field) || !in_array($field, $allowed, true)) {
                throw new LocalizedException(__('An unavailable field was requested.'));
            }
        }
        return array_values(array_unique($fields));
    }

    private function validateScope(mixed $scope): string
    {
        if (!is_string($scope) || (
            !in_array($scope, ['any', 'unscoped'], true)
            && !preg_match('~^(default/0|websites/[0-9]{1,10}|stores/[0-9]{1,10})$~D', $scope)
        )) {
            throw new LocalizedException(__('Choose a valid evidence scope.'));
        }
        return $scope;
    }

    private function audit(int $caseId, int $actorId, string $actorName, string $outcome, string $scope, array $fields, int $rows): ?int
    {
        return $this->recorder->record(
            'evidence.case_export',
            $outcome,
            $actorId,
            $actorName,
            'evidence_case',
            (string) $caseId,
            [
                'scope_filter' => ['before' => null, 'after' => $scope, 'before_exists' => false, 'after_exists' => true],
                'fields' => ['before' => null, 'after' => implode(', ', $fields), 'before_exists' => false, 'after_exists' => true],
                'row_count' => ['before' => null, 'after' => (string) $rows, 'before_exists' => false, 'after_exists' => true],
            ]
        );
    }
}
