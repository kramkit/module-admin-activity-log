<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AtomicCapture;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\EntityValues;
use Magento\Framework\App\ResourceConnection;
use Magento\Integration\Model\AuthorizationService;

class CaptureIntegrationGrantRemoval
{
    public function __construct(
        private readonly Context $context,
        private readonly ResourceConnection $resource,
        private readonly AtomicCapture $atomic,
        private readonly EntityValues $values,
        private readonly ChangeWriter $writer
    ) {
    }

    public function aroundRemovePermissions(AuthorizationService $subject, callable $proceed, $integrationId): mixed
    {
        $id = filter_var($integrationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || !$this->context->canCapture()) {
            return $proceed($integrationId);
        }

        return $this->atomic->execute(
            $this->resource->getConnection(),
            fn () => ['default/0' => $this->values->integrationGrants($id, true)],
            static fn () => $proceed($integrationId),
            fn (array $before, array $after) => $this->writer->write(
                'integration',
                (string) $id,
                $before,
                $after,
                'integration.grants_updated'
            )
        );
    }
}
