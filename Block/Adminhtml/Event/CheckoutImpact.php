<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Block\Adminhtml\Event;

use KramKit\AdminActivityLog\Controller\Adminhtml\Event\Index;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Impact\CheckoutReport;
use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class CheckoutImpact extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly CheckoutReport $report,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getReport(): ?array
    {
        $parent = $this->getParentBlock();
        $event = $parent ? $parent->getData('event') : null;
        return is_array($event) && $this->getAuthorization()->isAllowed(Index::ADMIN_RESOURCE)
            ? $this->report->forEvent($event, $this->getRequest()->getParam('checkout_page'))
            : null;
    }

    public function pageUrl(int $page): string
    {
        $event = $this->getParentBlock()->getData('event');
        return $this->getUrl('kramkit_adminactivity/event/view', [
            'event_id' => (int) $event['event_id'],
            '_query' => ['checkout_page' => $page],
            '_fragment' => 'checkout-impact',
        ]);
    }

    public function storefrontCheck(string $path): ?Phrase
    {
        return Rules::checkoutCheck($path);
    }

    public function storedLabel(array $value, string $kind): Phrase|string
    {
        return match ($value['state']) {
            'missing' => __('No stored row'),
            'null' => __('Stored NULL'),
            'empty' => __('Empty stored row'),
            'invalid' => __('Unsupported stored value'),
            default => $this->numberLabel($value['value'], $kind),
        };
    }

    public function resolvedLabel(array $value, string $kind): Phrase|string
    {
        return match ($value['state']) {
            'missing' => __('No value returned'),
            'invalid' => __('Unsupported resolved value'),
            'scope_mismatch' => __('Magento scope differs from the current store view'),
            'scope_missing' => __('Magento could not resolve this store view'),
            'unavailable' => __('Unavailable'),
            default => $this->numberLabel($value['value'], $kind),
        };
    }

    public function sourceLabel(array $row): Phrase|string
    {
        return match ($row['relation']) {
            'recorded' => __('Explicit row at the recorded scope (%1)', $row['source']),
            'override' => __('Lower-scope override (%1)', $row['source']),
            'inherited' => __('Inherits from a higher scope (%1)', $row['source']),
            default => __('No stored row in the scope chain'),
        };
    }

    public function historyLabel(string $comparison): Phrase
    {
        return match ($comparison) {
            'same' => __('Matches the event’s recorded after-state.'),
            'different' => __('Differs from the event’s recorded after-state. Review later changes in the record history.'),
            default => __('The recorded after-state could not be compared with the current row.'),
        };
    }

    public function comparisonLabel(string $comparison): Phrase
    {
        return match ($comparison) {
            'same' => __('Values agree'),
            'different' => __('Values differ'),
            'resolved_only' => __('Resolved without a stored row'),
            default => __('Comparison unavailable'),
        };
    }

    private function numberLabel(string $value, string $kind): Phrase|string
    {
        if ($kind === 'flag') {
            return $value === '1' ? __('Yes (1)') : __('No (0)');
        }
        return $value;
    }
}
