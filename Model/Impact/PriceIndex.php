<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

use Magento\Catalog\Model\Indexer\Product\Price\PriceTableResolver;
use Magento\Catalog\Model\Indexer\Product\Price\TableMaintainer;
use Magento\Customer\Model\Indexer\CustomerGroupDimensionProvider;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\DimensionFactory;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Model\Indexer\WebsiteDimensionProvider;
use Psr\Log\LoggerInterface;

class PriceIndex
{
    private const GUEST_GROUP = 0;
    private const INDEXER = 'catalog_product_price';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly PriceTableResolver $tables,
        private readonly DimensionFactory $dimensions,
        private readonly IndexerRegistry $indexers,
        private readonly LoggerInterface $logger
    ) {
    }

    public function read(int $productId, array $websiteIds): array
    {
        $result = ['state' => 'unknown', 'rows' => []];
        if ($websiteIds === []) {
            return $result;
        }

        try {
            $result['state'] = $this->state();
        } catch (\Exception $error) {
            $this->logger->warning('The product price index state could not be read.', ['type' => $error::class]);
        }
        try {
            $result['rows'] = $this->readRows($productId, $websiteIds);
        } catch (\Exception $error) {
            $result['state'] = 'unknown';
            $this->logger->warning('The product price index rows could not be read.', ['type' => $error::class]);
        }
        return $result;
    }

    private function state(): string
    {
        $indexer = $this->indexers->get(self::INDEXER);
        if (!$indexer->isValid()) {
            return 'stale';
        }
        if ($indexer->isScheduled()) {
            $view = $indexer->getView();
            if (!$view->isIdle() || $view->getChangelog()->getVersion() > (int) $view->getState()->getVersionId()) {
                return 'stale';
            }
        }
        return 'ready';
    }

    private function readRows(int $productId, array $websiteIds): array
    {
        $db = $this->resource->getConnection('indexer');
        $guest = $this->dimensions->create(CustomerGroupDimensionProvider::DIMENSION_NAME, (string) self::GUEST_GROUP);
        $byTable = [];
        foreach ($websiteIds as $websiteId) {
            $dimension = $this->dimensions->create(WebsiteDimensionProvider::DIMENSION_NAME, (string) $websiteId);
            $table = $this->tables->resolve(TableMaintainer::MAIN_INDEX_TABLE, [$dimension, $guest]);
            $byTable[$table][] = $websiteId;
        }

        // Resolve native active tables in every dimension mode and use a bounded number of SQL round trips.
        $available = array_flip($db->fetchCol(
            $db->select()->from('information_schema.tables', ['TABLE_NAME'])
                ->where('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME IN (?)', array_keys($byTable))
        ));
        $rows = array_fill_keys($websiteIds, ['available' => false]);
        $selects = [];
        foreach (array_intersect_key($byTable, $available) as $table => $ids) {
            $selects[] = $db->select()->from(['p' => $table], ['website_id', 'price', 'final_price'])
                ->joinLeft(
                    ['w' => $this->resource->getTableName('catalog_product_index_website')],
                    'w.website_id = p.website_id',
                    ['default_store_id', 'website_date']
                )
                ->where('p.entity_id = ?', $productId)
                ->where('p.customer_group_id = ?', self::GUEST_GROUP)
                ->where('p.website_id IN (?)', $ids);
            foreach ($ids as $id) {
                $rows[$id]['available'] = true;
            }
        }

        if ($selects !== []) {
            foreach ($db->fetchAll($db->select()->union($selects, 'UNION ALL')) as $row) {
                $rows[(int) $row['website_id']] += [
                    'price' => $row['price'],
                    'final_price' => $row['final_price'],
                    'default_store_id' => $row['default_store_id'],
                    'website_date' => $row['website_date'],
                ];
            }
        }
        return $rows;
    }
}
