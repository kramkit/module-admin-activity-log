<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Investigation;

use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\Csv;
use KramKit\AdminActivityLog\Ui\Component\Listing\EventCollection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class JournalExport
{
    public const RESOURCE = 'KramKit_AdminActivityLog::journal_export';
    public const MAX_ROWS = 1000;

    public function __construct(
        private readonly JournalExportQuery $query,
        private readonly Csv $csv,
        private readonly EventRecorder $recorder,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function generate(mixed $payload, int $actorId, string $actorName): string
    {
        if ($actorId <= 0 || !$this->authorization->isAllowed(self::RESOURCE)
            || !$this->authorization->isAllowed('KramKit_AdminActivityLog::view')
        ) {
            throw new LocalizedException(__('You do not have permission to export the activity journal.'));
        }
        $personal = $this->authorization->isAllowed('KramKit_AdminActivityLog::personal');
        $columns = EventCollection::fieldsFor($personal);
        [$filterFields, $rows] = $this->query->read($payload, $columns, self::MAX_ROWS + 1);
        $count = count($rows);
        if ($count > self::MAX_ROWS) {
            throw new LocalizedException(__('Refine the journal filters to export %1 matching entries or fewer.', self::MAX_ROWS));
        }
        if ($count === 0) {
            throw new LocalizedException(__('No journal entries match the applied filters.'));
        }

        $csv = $this->csv->encode($columns, $rows);
        $receipt = $this->recorder->record(
            'evidence.journal_export',
            'success',
            $actorId,
            $actorName,
            'journal',
            changes: [
                'filter_fields' => $this->addedField(implode(', ', $filterFields)),
                'row_count' => $this->addedField((string) $count),
                'includes_personal_columns' => $this->addedField($personal ? '1' : '0'),
            ]
        );
        if ($receipt === null || $receipt <= 0) {
            throw new LocalizedException(__('The download was blocked because the export could not be journaled.'));
        }
        return $csv;
    }

    private function addedField(string $value): array
    {
        return ['before' => null, 'after' => $value, 'before_exists' => false, 'after_exists' => true];
    }
}
