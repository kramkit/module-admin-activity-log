<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Phrase;

class EventType implements OptionSourceInterface
{
    private static function labels(): array
    {
        return [
            'auth.credentials_accepted' => __('Backend credentials accepted'),
            'auth.credentials_rejected' => __('Backend credentials rejected'),
            'auth.logout' => __('Admin signed out'),
            'product.created' => __('Product created'),
            'product.updated' => __('Product updated'),
            'product.deleted' => __('Product deleted'),
            'evidence.journal_export' => __('Filtered activity journal exported'),
            'evidence.case_export' => __('Activity case exported'),
            'config.corrected' => __('Configuration correction applied'),
            'correction.rejected' => __('Configuration correction rejected'),
            'config.created' => __('Configuration value added'),
            'config.updated' => __('Configuration value changed'),
            'config.deleted' => __('Configuration value removed'),
        ];
    }

    public static function label(string $code): Phrase|string
    {
        return self::labels()[$code] ?? $code;
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach (self::labels() as $code => $label) {
            $options[] = ['value' => $code, 'label' => $label];
        }
        return $options;
    }
}
