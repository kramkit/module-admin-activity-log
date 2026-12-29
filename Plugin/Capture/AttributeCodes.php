<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use KramKit\AdminActivityLog\Model\Capture\AttributeCode;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\AttributeRepository;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Collection;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ConfigInterface as Events;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;

/** Read only the codes consumed by the stock repository during a tracked product update. */
class AttributeCodes
{
    private const PLUGIN = 'kramkit_activity_attribute_codes';

    private ?int $set = null;
    private ?Collection $collection = null;
    private int $size = 0;

    public function __construct(
        private readonly ProductInventory $inventory,
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly PluginListInterface $plugins,
        private readonly Events $events
    ) {
    }

    public function aroundGetList(
        AttributeRepository $subject,
        callable $proceed,
        $entityTypeCode,
        SearchCriteriaInterface $searchCriteria
    ): mixed {
        $id = $entityTypeCode === Product::ENTITY ? $this->inventory->activeAttributeSet() : null;
        if ($this->set !== null) {
            $outer = $this->set;
            $this->set = null;
            try {
                return $proceed($entityTypeCode, $searchCriteria);
            } finally {
                $this->set = $outer;
            }
        }
        if (!$id || $searchCriteria->getPageSize() || $searchCriteria->getSortOrders()
            || $this->config::class !== Config::class
            || !$this->native($subject, AttributeRepository::class, 'getList')
            || $this->events->getObservers('core_collection_abstract_load_before')
            || $this->events->getObservers('core_collection_abstract_load_after')
        ) {
            return $proceed($entityTypeCode, $searchCriteria);
        }

        $this->set = $id;
        try {
            return $proceed($entityTypeCode, $searchCriteria);
        } finally {
            $this->collection = null;
            $this->set = null;
            $this->size = 0;
        }
    }

    public function aroundGetIterator(Collection $subject, callable $proceed): mixed
    {
        if (!$this->set || $this->collection !== null || !$this->eligible($subject)) {
            return $proceed();
        }

        // The repository reads only getAttributeCode() from this iterator, then loads its real
        // attribute through get(). Avoid a second EAV config lookup for every attribute in the set.
        $this->collection = $subject;
        $select = $subject->getSelect();
        $original = $select->getPart(Select::COLUMNS);
        try {
            $select->reset(Select::COLUMNS)->columns(['attribute_id', 'attribute_code'], 'main_table');
            // Use the collection's own fetch so deferred ordering, limits and filters are rendered.
            $rows = $subject->getData();
        } finally {
            $select->setPart(Select::COLUMNS, $original);
            $subject->resetData();
        }

        $items = [];
        foreach ($rows as $row) {
            if (!isset($row['attribute_id']) || !is_string($row['attribute_code'] ?? null)
                || isset($items[$row['attribute_id']])
            ) {
                $this->collection = null;
                return $proceed();
            }
            $items[$row['attribute_id']] = new AttributeCode($row['attribute_code']);
        }
        $this->size = count($items);
        return new \ArrayIterator($items);
    }

    public function aroundCount(Collection $subject, callable $proceed): int
    {
        return $subject === $this->collection ? $this->size : $proceed();
    }

    private function eligible(Collection $subject): bool
    {
        if (!$this->native($subject, Collection::class, 'getIterator')
            || !$this->native($subject, Collection::class, 'count')
        ) {
            return false;
        }
        $methods = [
            'getData', 'resetData', 'load', 'loadWithFilter', 'getSelect', 'getNewEmptyItem', 'addItem',
            'beforeAddLoadedItem', 'getItems', 'getFilter', 'addFilter', 'setOrder', 'addOrder',
        ];
        foreach ($methods as $method) {
            if ($this->plugins->getNext(Collection::class, $method)) {
                return false;
            }
        }
        if ($subject->isLoaded() || $subject->getPageSize() || $subject->getFilter([])
            || $subject->getConnection() !== $this->resource->getConnection()
            || $subject->getConnection()->getTransactionLevel() < 1
        ) {
            return false;
        }
        $select = $subject->getSelect();
        $where = $select->getPart(Select::WHERE);
        return count($where) === 2 && $where[0] === "(`entity_type_code` = 'catalog_product')"
            && in_array($where[1], ["AND ((`attribute_set_id` = {$this->set}))",
                "AND ((`attribute_set_id` = '{$this->set}'))"], true)
            && array_keys($select->getPart(Select::FROM)) === [
                'main_table', 'entity_type', 'eav_entity_attribute', 'additional_table',
            ]
            && $select->getPart(Select::COLUMNS) === [['main_table', '*', null]]
            && !$select->getPart(Select::HAVING) && !$select->getPart(Select::ORDER)
            && !$select->getPart(Select::LIMIT_COUNT);
    }

    private function native(object $subject, string $class, string $method): bool
    {
        return in_array($subject::class, [$class, $class . '\\Interceptor'], true)
            && $this->plugins->getNext($class, $method) === [DefinitionInterface::LISTENER_AROUND => self::PLUGIN]
            && !$this->plugins->getNext($class, $method, self::PLUGIN);
    }
}
