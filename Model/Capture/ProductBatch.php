<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;

class ProductBatch
{
    public const FIELDS = ['price', 'special_price', 'status', 'visibility', 'sku'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $eav
    ) {
    }

    public function byId(array $ids, bool $lock): array
    {
        $unique = [];
        foreach ($ids as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $unique[$id] = $id;
            }
        }
        sort($unique, SORT_NUMERIC);
        return $this->batches($unique, 'entity_id', $lock);
    }

    public function bySku(array $skus): array
    {
        $skus = array_values(array_unique(array_filter($skus, static fn ($sku) => is_string($sku) && $sku !== '')));
        return $this->batches($skus, 'sku', false);
    }

    private function batches(array $keys, string $keyField, bool $lock): array
    {
        $products = [];
        // Resolve metadata once per snapshot. The next snapshot can observe a different backend.
        $attributes = null;
        foreach (array_chunk($keys, 500) as $chunk) {
            $products += $this->read($chunk, $keyField, $lock, $attributes);
        }
        return $products;
    }

    private function read(array $keys, string $keyField, bool $lock, ?array &$attributes): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('catalog_product_entity'),
            ['entity_id', 'sku']
        )->where($keyField . ' IN (?)', $keys)->order('entity_id')->forUpdate($lock);
        $products = [];
        foreach ($db->fetchPairs($query) as $id => $sku) {
            $products[(int) $id]['default/0'] = ['sku' => $sku];
        }
        if ($products === []) {
            return [];
        }

        $attributes ??= $this->attributes();
        $ids = array_keys($products);
        foreach ($attributes as $backend => $fields) {
            if ($fields === []) {
                continue;
            }
            $query = $db->select()->from(
                $this->resource->getTableName('catalog_product_entity_' . $backend),
                ['entity_id', 'store_id', 'attribute_id', 'value']
            )->where('entity_id IN (?)', $ids)->where('attribute_id IN (?)', array_keys($fields))
                ->order(['entity_id', 'attribute_id', 'store_id'])->forUpdate($lock);
            foreach ($db->fetchAll($query, [], \PDO::FETCH_NUM) as [$id, $store, $attribute, $value]) {
                $scope = (int) $store === 0 ? 'default/0' : 'stores/' . (int) $store;
                $products[(int) $id][$scope][$fields[(int) $attribute]] = $value === null ? null : (string) $value;
            }
        }
        return $products;
    }

    private function attributes(): array
    {
        $attributes = ['decimal' => [], 'int' => []];
        foreach (self::FIELDS as $field) {
            if ($field === 'sku') {
                continue;
            }
            $attribute = $this->eav->getAttribute(Product::ENTITY, $field);
            $backend = $attribute->getBackendType();
            if (isset($attributes[$backend]) && $attribute->getId()) {
                $attributes[$backend][(int) $attribute->getId()] = $field;
            }
        }
        return $attributes;
    }
}
