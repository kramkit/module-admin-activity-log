<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Ui\Component\Listing;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\AuthorizationException;
use Psr\Log\LoggerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

class EventCollection extends SearchResult
{
    private const FIELDS = [
        'event_id', 'occurred_at', 'event_type', 'outcome', 'actor_id', 'channel',
        'entity_type', 'entity_id', 'product_sku', 'scope', 'correlation_id', 'changed_fields',
        'parent_event_id', 'held',
    ];

    public function __construct(
        EntityFactoryInterface $entityFactory,
        LoggerInterface $logger,
        FetchStrategyInterface $fetchStrategy,
        ManagerInterface $eventManager,
        private readonly AuthorizationInterface $access,
        $mainTable,
        $resourceModel = null,
        $identifierName = null,
        $connectionName = null
    ) {
        parent::__construct(
            $entityFactory, $logger, $fetchStrategy, $eventManager, $mainTable, $resourceModel,
            $identifierName, $connectionName
        );
    }

    private function fields(): array
    {
        return self::fieldsFor($this->access->isAllowed('KramKit_AdminActivityLog::personal'));
    }

    /** @return string[] */
    public static function fieldsFor(bool $includePersonal): array
    {
        return $includePersonal ? [...self::FIELDS, 'actor_name', 'initiator'] : self::FIELDS;
    }

    protected function _initSelect()
    {
        if (!$this->access->isAllowed('KramKit_AdminActivityLog::view')) {
            throw new AuthorizationException(__('Access to activity history is required.'));
        }
        parent::_initSelect();
        $this->addFieldToSelect($this->fields());
        return $this;
    }

    public function addFieldToFilter($field, $condition = null)
    {
        if (!is_string($field) || !in_array($field, $this->fields(), true)) {
            $this->getSelect()->where('1 = 0');
            return $this;
        }
        if (in_array($field, ['product_sku', 'entity_id', 'entity_type', 'scope', 'correlation_id'], true)) {
            $value = is_array($condition) ? ($condition['eq'] ?? null) : $condition;
            if (is_array($condition) && is_string($condition['like'] ?? null)) {
                $value = strtr(substr($condition['like'], 1, -1), ['\\\\' => '\\', '\\%' => '%', '\\_' => '_']);
            }
            if (!is_scalar($value)) {
                $this->getSelect()->where('1 = 0');
                return $this;
            }
            if ($field === 'product_sku') {
                return parent::addFieldToFilter(['product_sku', 'prior_sku'], [['eq' => $value], ['eq' => $value]]);
            }
            $condition = ['eq' => $value];
        }
        return parent::addFieldToFilter($field, $condition);
    }

    protected function _renderOrders()
    {
        $this->_orders = array_intersect_key($this->_orders, array_flip($this->fields()));
        if ($this->_orders === []) {
            $this->addOrder('occurred_at', self::SORT_ORDER_DESC);
        }

        if (!isset($this->_orders['event_id'])) {
            $this->addOrder('event_id', self::SORT_ORDER_DESC);
        }

        return parent::_renderOrders();
    }
}
