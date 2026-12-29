<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Impact extends Template
{
    public function priceLabel(string $field): Phrase
    {
        return $field === 'price' ? __('Regular price') : __('Special price');
    }

    public function storedValue(?string $value, bool $exists): Phrase|string
    {
        if (!$exists) {
            return __('No stored row');
        }
        return match ($value) {
            null => __('Stored NULL'),
            '' => __('Empty string'),
            default => $value,
        };
    }

    public function scopeLabel(int $id, array $scope): Phrase
    {
        return $id === 0
            ? __('Default (default/0)')
            : __('%1 (stores/%2, website #%3)', $scope['name'], $id, $scope['website_id']);
    }

    public function catalogState(string $state): Phrase
    {
        return match ($state) {
            'missing' => __('The product is no longer available. The recorded transition is shown above.'),
            'unsupported' => __('Current price impact is available for simple and virtual products. Current type: %1.',
                $this->getData('report')['catalog']['product']['type_id']),
            default => __('Current catalog pricing could not be read. The recorded transition is shown above.'),
        };
    }

    public function indexState(string $state): Phrase
    {
        return match ($state) {
            'ready' => __('No product price index lag detected'),
            'stale' => __('Index may be stale. Reindexing or pending changes may affect these values.'),
            'missing_stale' => __('Guest index row missing while the index may be stale'),
            'missing' => __('Guest index row missing'),
            'unavailable' => __('Active price index unavailable'),
            'different' => __('Indexed regular price differs from the current stored source'),
            'scope_mismatch' => __('Index default store is missing or differs from the current website default store'),
            'date_mismatch' => __('Index date differs from the current store date. Timed special prices may differ.'),
            default => __('Index freshness uncertain'),
        };
    }
}
