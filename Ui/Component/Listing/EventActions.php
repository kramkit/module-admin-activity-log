<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Ui\Component\Listing;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

class EventActions extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource): array
    {
        foreach ($dataSource['data']['items'] ?? [] as $index => $row) {
            $dataSource['data']['items'][$index][$this->getName()]['view'] = [
                'href' => $this->urlBuilder->getUrl(
                    'kramkit_adminactivity/event/view',
                    ['event_id' => (int) $row['event_id']]
                ),
                'label' => __('View'),
            ];
        }

        return $dataSource;
    }
}
