<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\AuthorizationInterface;

class Target
{
    private const EDIT = [
        'product' => ['catalog/product/edit', 'id', 'Magento_Catalog::products'],
        'category' => ['catalog/category/edit', 'id', 'Magento_Catalog::categories'],
        'admin_user' => ['adminhtml/user/edit', 'user_id', 'Magento_User::acl_users'],
        'role' => ['adminhtml/user_role/editrole', 'rid', 'Magento_User::acl_roles'],
        'integration' => ['adminhtml/integration/edit', 'id', 'Magento_Integration::integrations'],
        'cms_page' => ['cms/page/edit', 'page_id', 'Magento_Cms::save'],
        'cms_block' => ['cms/block/edit', 'block_id', 'Magento_Cms::block'],
        'order' => ['sales/order/view', 'order_id', 'Magento_Sales::actions_view'],
        'creditmemo' => ['sales/order_creditmemo/view', 'creditmemo_id', 'Magento_Sales::sales_creditmemo'],
        'sales_rule' => ['sales_rule/promo_quote/edit', 'id', 'Magento_SalesRule::quote'],
    ];

    public function __construct(private readonly AuthorizationInterface $access)
    {
    }

    public function route(string $type): ?array
    {
        $definition = self::EDIT[$type] ?? null;
        return $definition && $this->access->isAllowed('KramKit_AdminActivityLog::view')
            && $this->access->isAllowed($definition[2]) ? $definition : null;
    }
}
