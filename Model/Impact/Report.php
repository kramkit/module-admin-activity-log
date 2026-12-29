<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Impact;

use KramKit\AdminActivityLog\Model\StoredValues;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\GroupRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Report
{
    private const BASE_CURRENCY = 'currency/options/base';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoredValues $storedValues,
        private readonly StoreManagerInterface $storeManager,
        private readonly GroupRepositoryInterface $groups,
        private readonly ScopeConfigInterface $config,
        private readonly TimezoneInterface $timezone,
        private readonly PriceIndex $priceIndex,
        private readonly LoggerInterface $logger
    ) {
    }

    public function forEvent(int $eventId): ?array
    {
        if ($eventId < 1) {
            return null;
        }

        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_admin_activity_event'), [
            'event_id', 'occurred_at', 'event_type', 'outcome', 'entity_type', 'entity_id',
            'product_sku', 'scope', 'scope_label', 'base_currency', 'changes',
        ])->where('event_id = ?', $eventId);
        $event = $db->fetchRow($query);
        if ($event === false || !PriceEvent::supports($event)) {
            return null;
        }

        $report = [
            'event' => $event,
            'changes' => PriceEvent::changes($event),
            'catalog' => [],
            'state' => 'unavailable',
        ];
        try {
            $report['catalog'] = $this->catalog($event, (int) $event['entity_id']);
            $report['state'] = $report['catalog']['state'];
        } catch (\Exception $error) {
            $this->logger->warning('Current catalog data could not be read for a product price investigation.', [
                'event_id' => $eventId,
                'type' => $error::class,
            ]);
        }
        return $report;
    }

    private function catalog(array $event, int $productId): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('catalog_product_entity'), ['sku', 'type_id'])
            ->where('entity_id = ?', $productId);
        $product = $db->fetchRow($query);
        if ($product === false || $event['event_type'] === 'product.deleted') {
            return ['state' => 'missing'];
        }
        if (!in_array($product['type_id'], [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL], true)) {
            return ['state' => 'unsupported', 'product' => $product];
        }

        $global = PriceSource::isGlobal($this->config->getValue(Store::XML_PATH_PRICE_SCOPE));
        if ($global === null) {
            return ['state' => 'unavailable'];
        }
        $stored = $this->storedValues->product($productId);
        if ($stored === []) {
            return ['state' => 'missing'];
        }

        return ['state' => 'available', 'product' => $product, 'global' => $global]
            + $this->sites($event, $productId, $stored, $global);
    }

    private function sites(array $event, int $productId, array $stored, bool $global): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('catalog_product_website'), ['website_id'])
            ->where('product_id = ?', $productId)->where('website_id > 0')->order('website_id');
        $websiteIds = array_map('intval', $db->fetchCol($query));
        $websiteModels = $this->storeManager->getWebsites();
        $storeModels = $this->storeManager->getStores();
        $defaultStoreIds = [];
        foreach ($this->groups->getList() as $group) {
            $defaultStoreIds[(int) $group->getId()] = (int) $group->getDefaultStoreId();
        }
        $index = $this->priceIndex->read($productId, $websiteIds);
        $eventStoreId = PriceEvent::storeId($event);
        $eventStore = $storeModels[$eventStoreId] ?? null;
        $eventWebsiteId = $eventStore ? (int) $eventStore->getWebsiteId() : null;
        $sites = [];
        $scopes = [];
        foreach ($websiteIds as $id) {
            $website = $websiteModels[$id] ?? null;
            $defaultStoreId = $website ? ($defaultStoreIds[(int) $website->getDefaultGroupId()] ?? 0) : 0;
            $defaultStore = $storeModels[$defaultStoreId] ?? null;
            if ($defaultStore && (int) $defaultStore->getWebsiteId() !== $id) {
                $defaultStore = null;
            }
            $row = $index['rows'][$id] ?? [];
            $fields = $defaultStore ? PriceSource::fields($stored, (int) $defaultStore->getId(), $global) : [];
            $sites[$id] = [
                'name' => $website?->getName(),
                'currency' => $this->currency($website?->getBaseCurrencyCode()),
                'default_store_id' => $defaultStore?->getId(),
                'default_store' => $defaultStore?->getName(),
                'selected' => $eventWebsiteId === $id,
                'index' => $row,
                'index_state' => $defaultStore
                    ? $this->websiteIndexState($row, $index['state'], $fields, $defaultStore)
                    : 'unknown',
            ];
        }
        foreach ($storeModels as $id => $store) {
            $websiteId = (int) $store->getWebsiteId();
            if (isset($sites[$websiteId]) || $id === $eventStoreId) {
                $scopes[$id] = [
                    'name' => $store->getName(),
                    'website_id' => $websiteId,
                    'currency' => $this->currency($store->getBaseCurrencyCode()),
                    'fields' => PriceSource::fields($stored, (int) $id, $global),
                ];
            }
        }
        return [
            'sites' => $sites,
            'scopes' => $scopes,
            'default_currency' => $this->currency($this->config->getValue(self::BASE_CURRENCY)),
            'default_fields' => PriceSource::fields($stored, 0, $global),
            'event_store_id' => $eventStoreId,
            'event_website_id' => $eventWebsiteId,
        ];
    }

    private function websiteIndexState(array $row, string $state, array $fields, Store $defaultStore): string
    {
        $state = PriceSource::indexState($row, $state, $fields['price']);
        if ($state !== 'ready') {
            return $state;
        }
        if ((int) ($row['default_store_id'] ?? 0) !== (int) $defaultStore->getId()) {
            return 'scope_mismatch';
        }
        if ($fields['special_price']['source'] !== null
            && ($row['website_date'] ?? null) !== $this->timezone->scopeDate($defaultStore)->format('Y-m-d')
        ) {
            return 'date_mismatch';
        }
        return 'ready';
    }

    private function currency(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{3}$/D', $value) ? $value : null;
    }
}
