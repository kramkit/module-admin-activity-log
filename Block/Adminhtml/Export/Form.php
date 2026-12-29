<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Export;

use KramKit\AdminActivityLog\Model\Evidence\CaseExport;
use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Form extends Template
{
    public function fieldLabel(string $field): Phrase|string
    {
        return match ($field) {
            'event_id' => __('Event ID'),
            'occurred_at' => __('Event Time (UTC)'),
            'event_type' => __('Event Type'),
            'outcome' => __('Outcome'),
            'entity_type' => __('Entity Type'),
            'entity_id' => __('Entity ID or Path'),
            'scope' => __('Storage Scope'),
            'product_sku' => __('Product SKU'),
            'channel' => __('Execution Channel'),
            'correlation_id' => __('Correlation ID'),
            'changed_fields' => __('Changed Field Names'),
            'changes' => __('Recorded Values Before and After'),
            'actor_id' => __('Admin Account ID'),
            'actor_name' => __('Admin Username'),
            default => $field,
        };
    }

    public function selectedByDefault(string $field): bool
    {
        return in_array($field, CaseExport::DEFAULT_FIELDS, true);
    }
}
