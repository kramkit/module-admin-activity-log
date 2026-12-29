<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Capture;

use Magento\Authorization\Model\Role;
use Magento\Catalog\Model\Category;
use Magento\Cms\Model\Block;
use Magento\Cms\Model\Page;
use Magento\Eav\Model\Config;
use Magento\Framework\Acl\AclResource\ProviderInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Integration\Model\Integration;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\SalesRule\Model\Rule;
use Magento\User\Model\User;

class EntityValues
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $eav,
        private readonly ProviderInterface $aclResources
    ) {
    }

    public function type(AbstractModel $model): ?string
    {
        return match (true) {
            $model instanceof User => 'admin_user',
            $model instanceof Integration => 'integration',
            $model instanceof Role && $model->getRoleType() === 'G' => 'role',
            $model instanceof Category => 'category',
            $model instanceof Page => 'cms_page',
            $model instanceof Block => 'cms_block',
            $model instanceof Order => 'order',
            $model instanceof Creditmemo => 'creditmemo',
            $model instanceof Rule => 'sales_rule',
            default => null,
        };
    }

    public function read(string $type, int $id, bool $lock = false): array
    {
        if ($id < 1) {
            return [];
        }
        [$table, $key, $fields] = match ($type) {
            'admin_user' => ['admin_user', 'user_id', ['is_active']],
            'role' => ['authorization_role', 'role_id', ['parent_id']],
            'integration' => ['integration', 'integration_id', ['status', 'setup_type']],
            'category' => ['catalog_category_entity', 'entity_id', ['parent_id', 'position', 'level']],
            'cms_page' => ['cms_page', 'page_id', ['is_active']],
            'cms_block' => ['cms_block', 'block_id', ['is_active']],
            'order' => ['sales_order', 'entity_id', ['state', 'status', 'store_id']],
            'creditmemo' => ['sales_creditmemo', 'entity_id', ['order_id', 'state', 'grand_total', 'store_id']],
            'source_item' => ['inventory_source_item', 'source_item_id', ['sku', 'source_code', 'quantity', 'status']],
            'sales_rule' => ['salesrule', 'rule_id', [
                'is_active', 'sort_order', 'stop_rules_processing', 'discount_amount', 'discount_qty', 'discount_step',
            ]],
            default => throw new \InvalidArgumentException('Unsupported entity type.'),
        };

        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName($table), $fields)
            ->where($key . ' = ?', $id)->forUpdate($lock);
        $row = $db->fetchRow($query);
        if ($row === false) {
            return [];
        }

        if ($type === 'order') {
            $this->filterOrderValues($db, $row);
        }
        $scope = isset($row['store_id']) ? 'stores/' . (int) $row['store_id'] : 'default/0';
        if ($type === 'source_item') {
            if (!preg_match('/^[a-zA-Z0-9_-]{1,255}$/D', $row['source_code'])) {
                return [];
            }
            $scope = 'source/' . $row['source_code'];
            unset($row['source_code']);
        }
        unset($row['store_id']);
        $row = array_map(static fn ($value) => $value === null ? null : (string) $value, $row);

        if ($type === 'category') {
            return $this->categoryValues($db, $id, $lock, $row);
        }

        $row += match ($type) {
            'admin_user' => ['role_ids' => $this->userRoleIds($db, $id, $lock)],
            'role' => $this->roleGrants($id, $lock),
            'integration' => $this->integrationGrants($id, $lock),
            'cms_page', 'cms_block' => [
                'store_ids' => $this->relationIds($db, $table . '_store', $key, $id, 'store_id', $lock),
            ],
            'sales_rule' => [
                'website_ids' => $this->relationIds($db, 'salesrule_website', 'rule_id', $id, 'website_id', $lock),
            ],
            default => [],
        };

        return [$scope => $row];
    }

    public function roleGrants(int $roleId, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from(
            $this->resource->getTableName('authorization_rule'),
            ['resource_id', 'permission']
        )->where('role_id = ?', $roleId)->order('resource_id')->forUpdate($lock));
        $knownResources = $this->getAclResourceIds($this->aclResources->getAclResources());
        $grants = [];
        foreach ($rows as $row) {
            if ($row['permission'] === 'allow' && isset($knownResources[$row['resource_id']])) {
                $grants[] = $row['resource_id'];
            }
        }

        return ['allowed_resources' => implode(', ', array_unique($grants))];
    }

    private function getAclResourceIds(array $resources): array
    {
        $ids = [];
        foreach ($resources as $resource) {
            $ids[$resource['id']] = true;
            $ids += $this->getAclResourceIds($resource['children'] ?? []);
        }
        return $ids;
    }

    public function integrationGrants(int $id, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $roleId = $db->fetchOne($db->select()->from($this->resource->getTableName('authorization_role'), ['role_id'])
            ->where('user_id = ?', $id)->where('user_type = ?', 1)->limit(1)->forUpdate($lock));
        return $roleId === false ? ['allowed_resources' => ''] : $this->roleGrants((int) $roleId, $lock);
    }

    private function userRoleIds(AdapterInterface $db, int $id, bool $lock): string
    {
        $query = $db->select()->from($this->resource->getTableName('authorization_role'), ['parent_id'])
            ->where('user_id = ?', $id)->where('user_type = ?', 2)->order('parent_id')->forUpdate($lock);
        return implode(', ', array_map('intval', $db->fetchCol($query)));
    }

    private function relationIds(
        AdapterInterface $db,
        string $table,
        string $key,
        int $id,
        string $field,
        bool $lock
    ): string {
        $query = $db->select()->from($this->resource->getTableName($table), [$field])
            ->where($key . ' = ?', $id)->order($field)->forUpdate($lock);
        return implode(', ', array_map('intval', $db->fetchCol($query)));
    }

    private function categoryValues(AdapterInterface $db, int $id, bool $lock, array $row): array
    {
        $values = ['default/0' => $row];
        $attributes = [];
        foreach (['is_active', 'is_anchor', 'include_in_menu'] as $code) {
            $attribute = $this->eav->getAttribute(Category::ENTITY, $code);
            if ($attribute->getId() && $attribute->getBackendType() === 'int') {
                $attributes[(int) $attribute->getId()] = $code;
            }
        }
        if (!$attributes) {
            return $values;
        }

        $query = $db->select()->from(
            $this->resource->getTableName('catalog_category_entity_int'),
            ['store_id', 'attribute_id', 'value']
        )->where('entity_id = ?', $id)->where('attribute_id IN (?)', array_keys($attributes))->forUpdate($lock);
        foreach ($db->fetchAll($query) as $attribute) {
            $scope = $attribute['store_id'] ? 'stores/' . (int) $attribute['store_id'] : 'default/0';
            $values[$scope][$attributes[(int) $attribute['attribute_id']]] =
                $attribute['value'] === null ? null : (string) (int) $attribute['value'];
        }
        return $values;
    }

    private function filterOrderValues(AdapterInterface $db, array &$row): void
    {
        $knownStates = [
            Order::STATE_NEW, Order::STATE_PENDING_PAYMENT, Order::STATE_PROCESSING, Order::STATE_COMPLETE,
            Order::STATE_CLOSED, Order::STATE_CANCELED, Order::STATE_HOLDED, Order::STATE_PAYMENT_REVIEW,
        ];
        if ($row['state'] !== null && !in_array($row['state'], $knownStates, true)) {
            unset($row['state']);
        }
        if ($row['status'] !== null && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,31}$/D', $row['status'])) {
            $query = $db->select()->from($this->resource->getTableName('sales_order_status'), ['status'])
                ->where('status = ?', $row['status']);
            if ($db->fetchOne($query) === false) {
                unset($row['status']);
            }
        } elseif ($row['status'] !== null) {
            unset($row['status']);
        }
    }
}
