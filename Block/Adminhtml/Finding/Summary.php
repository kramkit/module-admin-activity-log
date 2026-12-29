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

    public function eventLabel(string $code): Phrase|string
    {
        return EventType::label($code);
    }

    public function findingUrl(int $findingId): string
    {
        return $this->getUrl('kramkit_adminactivity/finding/view', ['finding_id' => $findingId]);
    }
}
