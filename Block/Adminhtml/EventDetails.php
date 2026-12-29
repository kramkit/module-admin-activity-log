<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml;

use KramKit\AdminActivityLog\Model\EventType;
use KramKit\AdminActivityLog\Model\Investigation\RecordedChange;
use KramKit\AdminActivityLog\Model\Investigation\Timeline;
use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use Magento\Backend\Block\Template;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use KramKit\AdminActivityLog\Model\StoredValues;

class EventDetails extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly StoreManagerInterface $storeManager,
        private readonly StoredValues $stored,
        private readonly \Magento\Config\Model\Config\Structure $configuration,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function recordUrl(): ?string
    {
        $event = $this->getData('event');
        $route = $this->getData('target_route');
        if ($route && $this->getData('current_values')) {
            return $this->getUrl($route[0], [$route[1] => (int) $event['entity_id']]);
        }
        if ($event['entity_type'] !== 'config' || !$this->stored->supportsConfig($event['entity_id'])) {
            return null;
        }
        try {
            $section = explode('/', $event['entity_id'])[0];
            $element = $this->configuration->getElement($section);
            if (!$element instanceof \Magento\Config\Model\Config\Structure\Element\Section || !$element->isAllowed()) {
                return null;
            }
            $params = ['section' => $section];
            if (preg_match('~^(websites|stores)/([1-9]\d*)$~D', $event['scope'], $match)) {
                if ($match[1] === 'websites') {
                    $params['website'] = $this->storeManager->getWebsite((int) $match[2])->getCode();
                } else {
                    $params['store'] = $this->storeManager->getStore((int) $match[2])->getCode();
                }
            }
            return $this->getUrl('adminhtml/system_config/edit', $params);
        } catch (\Throwable) {
            return null;
        }
    }

    public function fieldLabel(string $key): string
    {
        return (string) match ($key) {
            'price' => __('Regular price'),
            'special_price' => __('Special price'),
            'sku' => __('SKU'),
            'status' => __('Status'),
            'is_active' => __('Active'),
            'value' => __('Stored value'),
            'visibility' => __('Visibility'),
            'allowed_resources' => __('Granted permissions'),
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }

    public function fieldHistoryUrl(string $field): ?string
    {
        $event = $this->getData('event');
        if (!Timeline::hasRecord($event) || !array_key_exists($field, $this->getChanges())) {
            return null;
        }
        try {
            $filters = TimelineFilters::fromInput(['changed_field' => $field])->values();
        } catch (LocalizedException) {
            return null;
        }
        // The filter trims spaces; a changed key would no longer identify this field exactly.
        if (($filters['changed_field'] ?? null) !== $field) {
            return null;
        }
        return $this->getUrl('kramkit_adminactivity/event/timeline', [
            'event_id' => (int) $event['event_id'],
            'mode' => Timeline::RECORD,
            '_query' => $filters,
        ]);
    }

    private function scopeDetails(array $event): array
    {
        $scope = (string) $event['scope'];
        if (!preg_match('~^(default|websites|stores)/(\d+)$~D', $scope, $matches)) {
            return [];
        }
        try {
            [, $type, $id] = $matches;
            $store = $type === 'stores' ? $this->storeManager->getStore((int) $id) : null;
            $website = $store ? $store->getWebsite()
                : ($type === 'websites' ? $this->storeManager->getWebsite((int) $id) : null);
            $label = $store ? $store->getName() : ($website ? $website->getName() : __('Default'));
            $rows = [[__('Current scope name'), $label]];
            if (!in_array($event['entity_type'], ['product', 'config'], true)) {
                return $rows;
            }
            $base = $this->_scopeConfig->getValue(
                'currency/options/base',
                $website ? 'websites' : 'default',
                $website ? $website->getId() : null
            );
            $rows[] = [__('Base currency today'), $base];
            if ($type === 'default') {
                return $rows;
            }
            if ($event['entity_type'] === 'product') {
                $default = $this->getData('default_values') ?? [];
                foreach (array_keys($this->getChanges()) as $field) {
                    if (array_key_exists($field, $default)) {
                        $rows[] = [__('Default row today · %1', $this->fieldLabel($field)), $default[$field]];
                    }
                }
                return $rows;
            }
            $parents = $store ? ['websites/' . $website->getId(), 'default/0'] : ['default/0'];
            foreach ($parents as $parent) {
                $value = $this->stored->config($event['entity_id'], $parent);
                if (isset($value[$parent])) {
                    $rows[] = [__('Parent row today · %1', $parent), $value[$parent]['value']];
                    return $rows;
                }
            }
            $rows[] = [__('Parent row today'), __('No stored override. Check module defaults and deployment settings.')];
            return $rows;
        } catch (\Throwable) {
            return [[__('Current scope'), __('Unavailable. The historical scope ID is preserved.')]];
        }
    }

    public function getSummary(): array
    {
        $event = $this->getData('event');

        return [
            [__('Event ID'), $event['event_id']],
            [__('Occurred At (UTC)'), $event['occurred_at']],
            [__('Event Type'), EventType::label($event['event_type'])],
            [__('Outcome'), $event['outcome']],
            ...($this->personalRows($event)),
            [__('Channel'), $event['channel']],
            [__('Executor'), $event['executor']],
            [__('Admin User ID'), $event['actor_id']],
            [__('Entity Type'), $event['entity_type']],
            [__('Entity ID or Path'), $event['entity_id']],
            [__('Product SKU'), $event['product_sku']],
            [__('Scope at capture'), $event['scope']],
            ...($event['scope_label'] ? [[__('Scope name at capture'), $event['scope_label']]] : []),
            ...($event['base_currency'] ? [[__('Base currency at capture'), $event['base_currency']]] : []),
            ...$this->scopeDetails($event),
            [__('Retention group'), $event['retention_group']],
            [__('Retention hold'), (int) $event['held'] ? __('On') : __('Off')],
            [__('Correlation ID'), $event['correlation_id']],
        ];
    }

    private function personalRows(array $event): array
    {
        if (!array_key_exists('actor_name', $event)) {
            return [];
        }
        return [
            [__('Admin username at capture'), $event['actor_name']],
            [__('Initiator'), $event['initiator']],
            [__('Session reference'), $event['admin_session_ref']],
            [__('Network address'), $event['network_address']],
        ];
    }

    public function getChanges(): array
    {
        return RecordedChange::decode($this->getData('event')['changes']);
    }

    public function formatChangeValue(mixed $value, bool $exists): string
    {
        return RecordedChange::format($value, $exists);
    }

    public function compareCurrent(string $field, array $change): array
    {
        $current = $this->getData('current_values');
        if ($current === null) {
            return [__('Unavailable'), __('Unknown')];
        }
        $exists = array_key_exists($field, $current);
        $value = $current[$field] ?? null;
        $same = $exists === $change['after_exists'] && $value === $change['after'];
        return [$this->formatChangeValue($value, $exists), $same ? __('Matches') : __('Different')];
    }
}
