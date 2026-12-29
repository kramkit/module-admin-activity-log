<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml;

use KramKit\AdminActivityLog\Model\Target;
use Magento\Backend\Block\Template;
use KramKit\AdminActivityLog\Model\Investigation\RecordUpdates;

class RecordHistory extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly RecordUpdates $updates,
        private readonly Target $targets,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** The first render reads the list and its high-water mark in one query. */
    public function snapshot(): ?array
    {
        $type = (string) $this->getData('target');
        $route = $this->targets->route($type);
        if (!$route) {
            return null;
        }
        $id = filter_var($this->getRequest()->getParam($route[1]), FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            return null;
        }
        try {
            $rows = $this->updates->recent($type, $id);
            if ($rows === null) {
                return null;
            }
            return [
                'rows' => $rows,
                'url' => $this->getUrl('kramkit_adminactivity/event/updates', [
                    'target' => $type, 'record' => $id, 'after' => (int) ($rows[0]['event_id'] ?? 0),
                ]),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
