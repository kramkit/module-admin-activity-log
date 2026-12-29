<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\Investigation\RecordUpdates;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

class Updates extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly RecordUpdates $updates
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $request = $this->getRequest();
        $type = $request->getParam('target');
        $id = filter_var($request->getParam('record'), FILTER_VALIDATE_INT);
        $after = filter_var($request->getParam('after'), FILTER_VALIDATE_INT);
        if (!is_string($type) || $id === false || $after === false) {
            return $result->setHttpResponseCode(400)->setData(['error' => true]);
        }
        try {
            $rows = $this->updates->recent($type, $id, $after);
        } catch (\Throwable) {
            return $result->setHttpResponseCode(503)->setData(['error' => true]);
        }
        if ($rows === null) {
            return $result->setHttpResponseCode(403)->setData(['error' => true]);
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'url' => $this->getUrl('kramkit_adminactivity/event/view', ['event_id' => (int) $row['event_id']]),
                'label' => (string) __('#%1 · %2 UTC · %3 · %4 · %5',
                    $row['event_id'], $row['occurred_at'], $row['scope'], $row['event_type'], $row['changed_fields']
                ),
            ];
        }
        return $result->setData(['items' => $items]);
    }
}
