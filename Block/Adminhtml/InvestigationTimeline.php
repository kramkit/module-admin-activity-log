<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class InvestigationTimeline extends Template
{
    public function timelineUrl(
        string $mode,
        ?int $cursor = null,
        ?string $direction = null,
        bool $includeFilters = true
    ): string {
        $params = ['event_id' => (int) $this->getData('source_id'), 'mode' => $mode];
        if ($cursor !== null && $direction !== null) {
            $params += ['cursor' => $cursor, 'direction' => $direction];
        }
        if ($includeFilters && $this->getData('filters')) {
            $params['_query'] = $this->getData('filters');
        }
        return $this->getUrl('kramkit_adminactivity/event/timeline', $params);
    }

    public function eventUrl(int $eventId): string
    {
        return $this->getUrl('kramkit_adminactivity/event/view', ['event_id' => $eventId]);
    }

    public function actor(array $event): Phrase|string
    {
        if (($event['actor_name'] ?? '') !== '') {
            return $event['actor_name'];
        }
        if (isset($event['actor_id'])) {
            return __('Admin #%1', $event['actor_id']);
        }
        return isset($event['initiator']) ? __('Initiated by %1', $event['initiator']) : __('Unavailable');
    }

    public function target(array $event, bool $canViewPersonal): Phrase|string
    {
        $type = $event['entity_type'] ?? '';
        if ($type === '') {
            return __('None recorded');
        }
        $id = $event['entity_id'] ?? '';
        if ($id !== '' && ($canViewPersonal || in_array($type, [
            'product', 'category', 'config', 'source_item', 'sales_rule', 'cms_page', 'cms_block',
        ], true))) {
            return __('%1 / %2', $type, $id);
        }
        return $type;
    }
}
