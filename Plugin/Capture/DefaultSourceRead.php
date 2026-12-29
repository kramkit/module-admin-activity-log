<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Inventory\Model\ResourceModel\SourceItem\Collection;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Inventory\Model\SourceItem;

/** Share Magento's exact unpaged lookup, preserving its normal collection and repository plugins. */
class DefaultSourceRead
{
    private const PLUGIN = 'kramkit_activity_default_source_read';

    private ?\WeakMap $observations = null;

    public function __construct(
        private readonly ProductInventory $inventory,
        private readonly ResourceConnection $resource,
        private readonly PluginListInterface $plugins
    ) {
    }

    public function aroundGetData(Collection $subject, callable $proceed): mixed
    {
        $sku = $this->inventory->lookupSku();
        if ($sku === null || $subject->isLoaded() || $subject->getPageSize() || !$this->nativeRead($subject)) {
            return $proceed();
        }
        $db = $subject->getConnection();
        $select = $subject->getSelect();
        if ($db !== $this->resource->getConnection() || $db->getTransactionLevel() < 1
            || count($select->getPart(Select::FROM)) !== 1
            || $select->getPart(Select::LIMIT_COUNT) || $select->getPart(Select::GROUP)
            || $select->getPart(Select::WHERE) !== [
                '((`sku` = ' . $db->quote($sku) . '))',
                "AND ((`source_code` = 'default'))",
            ]
        ) {
            return $proceed();
        }

        $select->forUpdate(true);
        $rows = $proceed();
        if (is_array($rows) && count($rows) === 1) {
            $row = reset($rows);
            if (isset($row['source_item_id'], $row['sku'], $row['source_code'], $row['quantity'], $row['status'])
                && $row['sku'] === $sku && $row['source_code'] === 'default'
            ) {
                $this->observations ??= new \WeakMap();
                $this->observations[$subject] = $row;
            }
        }
        return $rows;
    }

    private function nativeRead(Collection $subject): bool
    {
        $class = Collection::class;
        if (!in_array($subject::class, [$class, $class . '\\Interceptor'], true)) {
            return false;
        }
        foreach (['getData', 'getSize'] as $method) {
            if ($this->plugins->getNext($class, $method) !== [DefinitionInterface::LISTENER_AROUND => self::PLUGIN]
                || $this->plugins->getNext($class, $method, self::PLUGIN)
            ) {
                return false;
            }
        }
        return true;
    }

    public function aroundGetSize(Collection $subject, callable $proceed): int
    {
        $row = $this->observations[$subject] ?? null;
        if (!$row || !$subject->isLoaded() || $this->inventory->lookupSku() !== $row['sku']) {
            return $proceed();
        }
        unset($this->observations[$subject]);
        $items = $subject->getItems();
        $item = reset($items);
        if (count($items) !== 1 || !$item instanceof SourceItem || $item::class !== SourceItem::class
            || (string) $item->getId() !== (string) $row['source_item_id'] || $item->getSku() !== $row['sku']
            || $item->getSourceCode() !== $row['source_code']
        ) {
            return $proceed();
        }
        $this->inventory->observed($item, $row);
        return 1;
    }
}
