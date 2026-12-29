<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use KramKit\AdminActivityLog\Api\CaptureAdapterInterface;
use KramKit\AdminActivityLog\Api\CaptureJournalInterface;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\App\ResourceConnection;

class AdapterJournal implements CaptureJournalInterface
{
    public function __construct(
        private readonly Context $context,
        private readonly ResourceConnection $resource,
        private readonly ChangeWriter $writer,
        private readonly EventRecorder $recorder
    ) {
    }

    public function record(CaptureAdapterInterface $adapter, int $entityId, array $before, array $after): void
    {
        if (!$this->context->canCapture()) {
            return;
        }
        if ($this->resource->getConnection()->getTransactionLevel() < 1) {
            $this->recorder->skip('capture_transaction_unavailable');
            return;
        }

        $type = $adapter->entityType();
        try {
            $fields = $adapter->fields();
            if ($entityId < 1 || !preg_match('/^ext_[a-z0-9_]{1,28}$/D', $type)
                || count($fields) > 5
            ) {
                throw new \InvalidArgumentException('Invalid capture adapter declaration.');
            }
            $previous = $this->validate($before, $fields);
            $current = $this->validate($after, $fields);
        } catch (\InvalidArgumentException $error) {
            $this->recorder->reportFailure($error);
            return;
        }

        $this->writer->write($type, (string) $entityId, $previous, $current);
    }

    private function validate(array $snapshot, array $fields): array
    {
        foreach ($snapshot as $scope => &$values) {
            if (!is_string($scope) || !preg_match('~^(?:default/0|(?:websites|stores)/[1-9][0-9]{0,9})$~D', $scope)
                || !is_array($values)
            ) {
                throw new \InvalidArgumentException('Invalid capture adapter scope.');
            }
            foreach ($values as $field => &$value) {
                if (!is_string($field) || !preg_match('/^[a-z][a-z0-9_]{0,21}$/D', $field) || !isset($fields[$field])) {
                    throw new \InvalidArgumentException('Invalid capture adapter field.');
                }
                $value = $this->normalize($fields[$field], $value);
            }
            unset($value);
        }
        unset($values);
        return $snapshot;
    }

    private function normalize(string $classification, mixed $value): ?string
    {
        if ($value === null && in_array($classification, ['boolean', 'integer', 'decimal'], true)) {
            return null;
        }
        if ($classification === 'boolean' && in_array($value, [true, false, 0, 1, '0', '1'], true)) {
            return (string) (int) $value;
        }
        if (is_int($value) || is_string($value)) {
            $value = (string) $value;
            if ($classification === 'integer' && preg_match('/^-?[0-9]{1,19}$/D', $value)) {
                return $value;
            }
            if ($classification === 'decimal' && preg_match('/^-?[0-9]{1,19}(?:\.[0-9]{1,12})?$/D', $value)) {
                return $value;
            }
        }
        throw new \InvalidArgumentException('Invalid capture adapter value.');
    }
}
