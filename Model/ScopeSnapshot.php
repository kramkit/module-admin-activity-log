<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Preserve the store name and base currency independently of later scope edits. */
class ScopeSnapshot
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function describe(?string $scope): array
    {
        if (!preg_match('~^(default|websites|stores)/(\d+)$~D', (string) $scope, $match)) {
            return [];
        }
        try {
            $store = $match[1] === 'stores' ? $this->stores->getStore((int) $match[2]) : null;
            $website = $store ? $store->getWebsite()
                : ($match[1] === 'websites' ? $this->stores->getWebsite((int) $match[2]) : null);
            $label = $store ? $store->getName() : $website?->getName();
            $currency = (string) $this->config->getValue(
                'currency/options/base',
                $website ? 'websites' : 'default',
                $website ? $website->getId() : null
            );
            return [
                'scope_label' => $label === null ? null : mb_substr((string) $label, 0, 128),
                'base_currency' => preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null,
            ];
        } catch (\Throwable) {
            // Removing a scope must not prevent capture of the remaining physical evidence.
            return [];
        }
    }
}
