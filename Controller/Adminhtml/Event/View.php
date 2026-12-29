<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\StoredValues;
use KramKit\AdminActivityLog\Model\Capture\EntityValues;
use KramKit\AdminActivityLog\Model\Correction\Policy;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use KramKit\AdminActivityLog\Model\Target;
use KramKit\AdminActivityLog\Model\Impact\PriceEvent;
use Magento\Framework\Exception\LocalizedException;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    private const RELATED_EVENT_LIMIT = 10;

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pageFactory,
        private readonly ResourceConnection $resource,
        private readonly StoredValues $storedValues,
        private readonly EntityValues $entities,
        private readonly Target $targets,
        private readonly Policy $policy
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $parameter = $this->getRequest()->getParam('event_id');
        $eventId = is_scalar($parameter)
            ? filter_var($parameter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $event = $eventId === false ? false : $this->findEvent($eventId);

        if ($event === false) {
            $this->messageManager->addErrorMessage(__('The requested activity event could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }

        if (($event['network_expires_at'] ?? '') <= gmdate('Y-m-d H:i:s')) {
            if (isset($event['network_address'])) {
                $event['network_address'] = null;
            }
        }
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Activity Event #%1', $eventId));
        $details = $page->getLayout()->getBlock('kramkit.adminactivity.event');
        $details->setData('event', $event);
        $current = $this->readCurrentValues($event);
        $details->setData('current_values', $current === null ? null : ($current[$event['scope']] ?? []));
        $details->setData('default_values', $current['default/0'] ?? []);
        $details->setData('can_hold', $this->_authorization->isAllowed(Hold::ADMIN_RESOURCE));
        $details->setData('can_correct', $this->canCorrect($event));
        $details->setData('can_check_price', PriceEvent::supports($event)
            && $this->_authorization->isAllowed(\Magento\Catalog\Controller\Adminhtml\Product::ADMIN_RESOURCE));
        $details->setData('target_route', $this->targets->route((string) $event['entity_type']));
        $details->setData('related_events', $this->findRelatedEvents($event['correlation_id'], $eventId));
        $details->setData('history', $this->findHistory($event));

        return $page;
    }

    private function canCorrect(array $event): bool
    {
        $permission = Targets::permission($event['entity_id']);
        if ($permission === null || !$this->_authorization->isAllowed(Policy::REQUEST_PERMISSION)
            || !$this->_authorization->isAllowed($permission)
        ) {
            return false;
        }
        try {
            $this->policy->source($event);
            return true;
        } catch (LocalizedException) {
            return false;
        }
    }

    private function readCurrentValues(array $event): ?array
    {
        try {
            return match ($event['entity_type']) {
                'product' => $this->storedValues->product((int) $event['entity_id']),
                'config' => $this->storedValues->config($event['entity_id'], $event['scope']),
                'category', 'admin_user', 'role', 'integration', 'cms_page', 'cms_block', 'creditmemo',
                'order', 'source_item', 'sales_rule' => $this->entities->read($event['entity_type'], (int) $event['entity_id']),
                default => null,
            };
        } catch (\Throwable) {
            // Keep the historical event readable if the current record cannot be retrieved.
            return null;
        }
    }

    private function findHistory(array $event): array
    {
        if ($event['entity_type'] === null || $event['entity_id'] === null || $event['scope'] === null) {
            return [];
        }
        $query = $this->selectFields(['event_id', 'occurred_at', 'actor_name', 'actor_id', 'event_type', 'changed_fields'])
            ->where('entity_type = ?', $event['entity_type'])
            ->where('entity_id = ?', $event['entity_id'])
            ->where('scope = ?', $event['scope'])
            ->where('event_id != ?', $event['event_id'])
            ->order('event_id DESC')
            ->limit(self::RELATED_EVENT_LIMIT);

        return $this->resource->getConnection()->fetchAll($query);
    }

    private function findEvent(int $eventId): array|false
    {
        $query = $this->selectFields([
            'event_id', 'occurred_at', 'event_type', 'outcome', 'actor_id', 'actor_name',
            'entity_type', 'entity_id', 'product_sku', 'scope', 'correlation_id', 'changes', 'channel', 'executor',
            'initiator', 'network_address', 'network_expires_at', 'admin_session_ref', 'parent_event_id', 'config_revision',
            'config_revision_epoch', 'held', 'retention_group', 'scope_label', 'base_currency',
        ])
            ->where('event_id = ?', $eventId);

        return $this->resource->getConnection()->fetchRow($query);
    }

    private function findRelatedEvents(string $correlationId, int $eventId): array
    {
        $query = $this->selectFields(['event_id', 'event_type', 'entity_type', 'entity_id', 'scope'])
            ->where('correlation_id = ?', $correlationId)
            ->where('event_id != ?', $eventId)
            ->order(['occurred_at DESC', 'event_id DESC'])
            ->limit(self::RELATED_EVENT_LIMIT);

        return $this->resource->getConnection()->fetchAll($query);
    }

    private function selectFields(array $fields): Select
    {
        if (!$this->_authorization->isAllowed('KramKit_AdminActivityLog::personal')) {
            $fields = array_values(array_diff($fields, ['actor_name', 'initiator', 'network_address', 'network_expires_at', 'admin_session_ref']));
        }
        return $this->resource->getConnection()->select()
            ->from($this->resource->getTableName('kramkit_admin_activity_event'), $fields);
    }
}
