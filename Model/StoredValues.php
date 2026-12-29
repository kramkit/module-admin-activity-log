<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class StoredValues implements ResetAfterRequestInterface
{
    /** @var array<int, array{string, array<int, string>, int}> */
    private array $productQueries = [];

    /** @var array{array<int, string>, list<array{string, string}>}|null */
    private ?array $productProjection = null;

    private const PRODUCT_ATTRIBUTES = [
        'decimal' => ['price', 'special_price'],
        'int' => ['status', 'visibility'],
    ];

    private const CONFIG_FIELDS = [
        'admin/security/session_lifetime',
        'admin/security/lockout_failures',
        'admin/security/lockout_threshold',
        'admin/security/password_lifetime',
        'catalog/price/scope',
        'cataloginventory/options/show_out_of_stock',
        'checkout/options/guest_checkout',
        'payment/checkmo/active',
        'payment/banktransfer/active',
        'payment/cashondelivery/active',
        'carriers/flatrate/active',
        'carriers/flatrate/price',
        'carriers/freeshipping/active',
        'carriers/freeshipping/free_shipping_subtotal',
        'sales/minimum_order/active',
        'sales/minimum_order/amount',
        'web/secure/use_in_frontend',
        'web/secure/use_in_adminhtml',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EavConfig $eavConfig
    ) {
    }

    public function supportsConfig(string $path): bool
    {
        return in_array($path, self::CONFIG_FIELDS, true) || in_array($path, PolicyValue::FIELDS, true);
    }

    public function config(string $path, string $scope, bool $forUpdate = false): array
    {
        if (!$this->supportsConfig($path) || !preg_match('~^(default|websites|stores)/(\d+)$~D', $scope, $parts)) {
            throw new \InvalidArgumentException('Unsupported configuration target.');
        }

        $connection = $this->resource->getConnection();
        $query = $connection->select()->from($this->resource->getTableName('core_config_data'), ['value'])
            ->where('scope = ?', $parts[1])
            ->where('scope_id = ?', (int) $parts[2])
            ->where('path = ?', $path)
            ->forUpdate($forUpdate);
        $row = $connection->fetchRow($query);
        if ($row === false) {
            return [];
        }

        $value = $row['value'];
        if (in_array($path, PolicyValue::FIELDS, true)) {
            $value = PolicyValue::valid($path, (string) $value) ? (string) $value : '[invalid]';
        } elseif ($value !== null && $value !== '' && !preg_match('/^-?\d{1,20}(?:\.\d{1,12})?$/D', $value)) {
            throw new \UnexpectedValueException('Unsupported numeric configuration value.');
        }
        return [$scope => ['value' => $value]];
    }

    public function product(
        int $productId,
        bool $forUpdate = false,
        ?string $sourceSku = null,
        ?array &$stock = null
    ): array {
        $stock = [];
        if ($productId < 1) {
            return [];
        }

        $key = (int) $forUpdate + ($sourceSku === null ? 0 : 2);
        [$statement, $names, $parameters] = $this->productQueries[$key]
            ??= $this->productQuery($forUpdate, $sourceSku !== null);
        $bind = array_fill(0, $parameters, $productId);
        if ($sourceSku !== null) {
            $bind[] = $sourceSku;
        }
        $db = $this->resource->getConnection();
        $result = [];
        // All query arms project scope, field and value first. Only stock has the final three fields.
        foreach ($db->fetchAll($statement, $bind, \PDO::FETCH_NUM) as $row) {
            [$scopeId, $attributeId, $value] = $row;
            $attributeId = (int) $attributeId;
            if ($attributeId === -1) {
                [, , , $source, $quantity, $status] = $row;
                $stock[(int) $scopeId]['source/' . $source] = [
                    'sku' => (string) $value,
                    'quantity' => (string) $quantity,
                    'status' => (string) $status,
                ];
                continue;
            }
            $scope = (int) $scopeId === 0 ? 'default/0' : 'stores/' . (int) $scopeId;
            $result[$scope][$names[$attributeId]] = $value === null ? null : (string) $value;
        }
        return isset($result['default/0']['sku']) ? $result : [];
    }

    /** Cache only the projection. Each read uses fresh rows and locks each query block separately. */
    private function productQuery(bool $forUpdate, bool $includeSource): array
    {
        [$names, $fields] = $this->productProjection ??= $this->productFields();
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $extra = $includeSource ? ', NULL AS source_code, NULL AS quantity, NULL AS status' : '';
        $parts = [];
        foreach ($fields as [$columns, $from]) {
            $parts[] = "SELECT {$columns}{$extra} FROM {$from}{$lock}";
        }
        $parameters = count($parts);
        if ($includeSource) {
            // Lock stock last. Read the stored SKU and exact DECIMAL without an intermediate JSON document.
            $db = $this->resource->getConnection();
            $source = $db->quoteIdentifier($this->resource->getTableName('inventory_source_item'));
            $parts[] = "SELECT source_item_id, -1, sku, source_code, quantity, status FROM {$source}"
                . " WHERE source_code = 'default' AND sku = ?{$lock}";
        }
        return ['(' . implode(') UNION ALL (', $parts) . ')', $names, $parameters];
    }

    /** Resolve EAV metadata once for the before and after queries. Never cache product values. */
    private function productFields(): array
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName('catalog_product_entity'));
        $fields = [['0 AS store_id, 0 AS attribute_id, sku AS value', "{$table} WHERE entity_id = ?"]];
        $names = [0 => 'sku'];
        foreach (self::PRODUCT_ATTRIBUTES as $type => $codes) {
            $attributes = [];
            foreach ($codes as $code) {
                $attribute = $this->eavConfig->getAttribute(Product::ENTITY, $code);
                if ($attribute->getBackendType() === $type && (int) $attribute->getId() > 0) {
                    $attributes[(int) $attribute->getId()] = $code;
                }
            }
            if ($attributes) {
                $names += $attributes;
                $table = $db->quoteIdentifier($this->resource->getTableName('catalog_product_entity_' . $type));
                $ids = implode(',', array_keys($attributes));
                $fields[] = ['store_id, attribute_id, value', "{$table} WHERE entity_id = ? AND attribute_id IN ({$ids})"];
            }
        }
        return [$names, $fields];
    }

    public function _resetState(): void
    {
        $this->productProjection = null;
        $this->productQueries = [];
    }
}
