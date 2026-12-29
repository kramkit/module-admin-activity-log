<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Finding;

use KramKit\AdminActivityLog\Model\EventType;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Summary extends Template
{
    public function ruleLabel(string $code): Phrase|string
    {
        return Rules::label($code);
    }

    public function explanation(string $code): Phrase
    {
        return Rules::explanation($code);
    }

    /** @return array{scope: string, inheritance: Phrase, storefront: Phrase}|null */
    public function checkoutReview(array $case): ?array
    {
        if ($case['rule_code'] !== Rules::CHECKOUT) {
            return null;
        }
        [$scope, $path] = array_pad(explode(':', $case['bucket'], 2), 2, '');
        $storefront = Rules::checkoutCheck($path);
        $inheritance = match (strstr($scope, '/', true)) {
            'default' => __('Check storefronts that inherit Default Config. A website or store view with its own override can behave differently.'),
            'websites' => __('Compare this website with Default Config and check storefronts that inherit the website setting. If an override was removed, verify the inherited default.'),
            'stores' => __('Compare this store view with its website and Default Config. If an override was removed, verify the value inherited by this store view.'),
            default => null,
        };
        if ($storefront === null || $inheritance === null) {
            return null;
        }
        return ['scope' => $scope, 'inheritance' => $inheritance, 'storefront' => $storefront];
    }

    public function eventLabel(string $code): Phrase|string
    {
        return EventType::label($code);
    }

    public function findingUrl(int $findingId): string
    {
        return $this->getUrl('kramkit_adminactivity/finding/view', ['finding_id' => $findingId]);
    }
}
