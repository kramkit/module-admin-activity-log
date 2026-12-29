<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Controller\Adminhtml\Event;

use KramKit\AdminActivityLog\Model\Investigation\Timeline as Investigation;
use KramKit\AdminActivityLog\Model\Investigation\TimelineFilters;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Timeline extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;
    private const ROUTE = 'kramkit_adminactivity/event/timeline';

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Investigation $investigation
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $request = $this->getRequest();
        $eventId = $this->positiveId($request->getParam('event_id'));
        $source = $eventId === null ? false : $this->investigation->findSource($eventId);
        if ($source === false) {
            $this->messageManager->addErrorMessage(__('The requested activity event could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/index');
        }

        $mode = $request->getParam('mode', Investigation::REQUEST);
        $canShowRequest = Investigation::hasRequest($source);
        $canShowRecord = Investigation::hasRecord($source);
        if (!(($mode === Investigation::REQUEST && $canShowRequest)
            || ($mode === Investigation::RECORD && $canShowRecord))
        ) {
            $this->messageManager->addErrorMessage(__('This timeline is unavailable for the source event.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_adminactivity/event/view', [
                'event_id' => $eventId,
            ]);
        }

        $anchor = ['event_id' => $eventId, 'mode' => $mode];
        try {
            $filters = TimelineFilters::fromInput(array_intersect_key(
                $request->getQueryValue(),
                array_flip(TimelineFilters::PARAMETERS)
            ));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage(__('Timeline filters were cleared. %1', $error->getMessage()));
            return $this->resultRedirectFactory->create()->setPath(self::ROUTE, $anchor);
        }

        $rawCursor = $request->getParam('cursor');
        $direction = $request->getParam('direction');
        $cursor = $this->positiveId($rawCursor);
        if (($rawCursor !== null || $direction !== null)
            && ($cursor === null || !in_array($direction, [Investigation::NEWER, Investigation::OLDER], true))
        ) {
            $this->messageManager->addNoticeMessage(__('The page reference was invalid. Showing the source timeline.'));
            return $this->resultRedirectFactory->create()->setPath(self::ROUTE, $anchor + [
                '_query' => $filters->values(),
            ]);
        }

        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend($mode === Investigation::RECORD
            ? __('Record and Scope History')
            : __('Request Timeline'));
        $page->getLayout()->getBlock('kramkit.adminactivity.timeline')->addData([
            'source_id' => $eventId,
            'mode' => $mode,
            'can_show_request' => $canShowRequest,
            'can_show_record' => $canShowRecord,
            'is_cursor_page' => $cursor !== null,
            'filters' => $filters->values(),
            'timeline' => $this->investigation->page($source, $mode, $cursor, $direction, $filters),
        ]);

        return $page;
    }

    private function positiveId(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        return $id === false ? null : $id;
    }
}
