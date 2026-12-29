<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AtomicCapture;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\EntityValues;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Model\AbstractModel;
use Magento\User\Model\ResourceModel\User;

class CaptureUserDelete
{
    public function __construct(
        private readonly Context $context,
        private readonly AtomicCapture $atomic,
        private readonly EntityValues $values,
        private readonly ChangeWriter $writer,
        private readonly ResourceConnection $resource
    ) {
    }

    public function aroundDelete(User $subject, callable $proceed, AbstractModel $user): mixed
    {
        $id = (int) $user->getId();
        if ($id < 1 || !$this->context->canCapture() || $subject->getConnection() !== $this->resource->getConnection()) {
            return $proceed($user);
        }
        return $this->atomic->execute(
            $subject->getConnection(),
            fn () => $this->values->read('admin_user', $id, true),
            fn () => $proceed($user),
            fn (array $before, array $after) => $this->writer->write('admin_user', (string) $id, $before, $after)
        );
    }
}
