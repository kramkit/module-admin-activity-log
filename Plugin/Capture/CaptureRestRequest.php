<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Webapi\Controller\Rest\SynchronousRequestProcessor;

class CaptureRestRequest
{
    public function __construct(
        private readonly Context $context,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundProcess(SynchronousRequestProcessor $subject, callable $proceed, Request $request): mixed
    {
        $operation = static fn () => $proceed($request);
        if (!$this->context->canCapture() || !in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $operation();
        }

        return $this->operations->run('rest_write', $operation);
    }
}
