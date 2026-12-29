<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Correction;

class Targets
{
    public const FLAT_RATE = 'carriers/flatrate/price';
    public const FREE_SHIPPING = 'carriers/freeshipping/free_shipping_subtotal';
    public const FLAT_RATE_ENABLED = 'carriers/flatrate/active';
    public const FREE_SHIPPING_ENABLED = 'carriers/freeshipping/active';
    public const GUEST_CHECKOUT = 'checkout/options/guest_checkout';
    public const MINIMUM_ORDER_ENABLED = 'sales/minimum_order/active';
    public const MINIMUM_ORDER_AMOUNT = 'sales/minimum_order/amount';

    private const SHIPPING_PERMISSION = 'Magento_Shipping::carriers';
    private const SALES_PERMISSION = 'Magento_Sales::config_sales';

    /** @var array<string, array{command: string, permission: string, type: string, defaultOptional?: bool}> */
    private const SETTINGS = [
        self::FLAT_RATE => [
            'command' => 'flat-rate', 'permission' => self::SHIPPING_PERMISSION, 'type' => 'amount',
        ],
        self::FREE_SHIPPING => [
            'command' => 'free-shipping', 'permission' => self::SHIPPING_PERMISSION, 'type' => 'amount',
            'defaultOptional' => true,
        ],
        self::FLAT_RATE_ENABLED => [
            'command' => 'flat-rate-enabled', 'permission' => self::SHIPPING_PERMISSION, 'type' => 'flag',
        ],
        self::FREE_SHIPPING_ENABLED => [
            'command' => 'free-shipping-enabled', 'permission' => self::SHIPPING_PERMISSION, 'type' => 'flag',
        ],
        self::GUEST_CHECKOUT => [
            'command' => 'guest-checkout', 'permission' => 'Magento_Checkout::checkout', 'type' => 'flag',
        ],
        self::MINIMUM_ORDER_ENABLED => [
            'command' => 'minimum-order-enabled', 'permission' => self::SALES_PERMISSION, 'type' => 'flag',
            'defaultOptional' => true,
        ],
        self::MINIMUM_ORDER_AMOUNT => [
            'command' => 'minimum-order-amount', 'permission' => self::SALES_PERMISSION, 'type' => 'positive_amount',
            'defaultOptional' => true,
        ],
    ];

    public static function all(): array
    {
        return self::SETTINGS;
    }

    public static function permission(?string $path): ?string
    {
        return self::SETTINGS[$path]['permission'] ?? null;
    }

    public static function type(string $path): ?string
    {
        return self::SETTINGS[$path]['type'] ?? null;
    }

    public static function defaultOptional(string $path): bool
    {
        return self::SETTINGS[$path]['defaultOptional'] ?? false;
    }
}
