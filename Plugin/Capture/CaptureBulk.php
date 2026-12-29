<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use Magento\AsynchronousOperations\Model\BulkManagement;

class CaptureBulk
{
    public function __construct(
        private readonly Context $context,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundScheduleBulk(
        BulkManagement $subject,
        callable $proceed,
        $bulkUuid,
        array $operations,
        $description,
        $userId = null
    ): mixed {
        $operation = static fn () => $proceed($bulkUuid, $operations, $description, $userId);
        if (!is_string($bulkUuid) || !self::isUuid($bulkUuid) || !$this->context->canCapture()) {
            return $operation();
        }

        return $this->operations->run('native_bulk', $operation, $bulkUuid, 'bulk');
    }

    public static function isUuid(string $uuid): bool
    {
        return preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $uuid) === 1;
    }
}
