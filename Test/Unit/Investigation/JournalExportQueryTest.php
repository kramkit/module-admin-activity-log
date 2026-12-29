<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Investigation;

use KramKit\AdminActivityLog\Model\Investigation\JournalExportQuery;
use KramKit\AdminActivityLog\Ui\Component\Listing\EventCollection;
use Magento\Framework\Api\Filter as GridFilter;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\SearchCriteria;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProviderInterface;
use Magento\Framework\View\Element\UiComponentInterface;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JournalExportQueryTest extends TestCase
{
    public function testUsesTheGridFiltersAndCapsTheFirstPageWithoutCountingAllRows(): void
    {
        $request = $this->createMock(RequestInterface::class);
        $provider = $this->createMock(DataProviderInterface::class);
        $result = $this->createMock(EventCollection::class);
        $criteria = $this->criteria(['product_sku' => ['like'], 'event_id' => ['gteq', 'lteq']]);
        $filters = ['product_sku' => 'Papetería_東京', 'event_id' => ['from' => '3', 'to' => '9']];
        $sorting = ['field' => 'event_id', 'direction' => 'asc'];
        $request->expects(self::once())->method('setParams')->with([
            'namespace' => 'kramkit_admin_activity_event_listing',
            'filters' => $filters,
            'filters_modifier' => [],
            'sorting' => $sorting,
            'paging' => ['notLimits' => true],
        ])->willReturnSelf();
        $provider->method('getSearchCriteria')->willReturn($criteria);
        $provider->expects(self::once())->method('getSearchResult')->willReturn($result);
        $result->expects(self::once())->method('getItems')->willReturn([6 => new DataObject(['event_id' => '6'])]);
        $result->expects(self::never())->method('getTotalCount');
        $query = new JournalExportQuery($request, $this->listingFilter($provider));

        self::assertSame(
            [['product_sku', 'event_id'], [6 => ['event_id' => '6']]],
            $query->read(json_encode(['filters' => $filters, 'sorting' => $sorting]), EventCollection::fieldsFor(false), 1001)
        );
        self::assertSame(1, $criteria->getCurrentPage());
        self::assertSame(1001, $criteria->getPageSize());
    }

    public function testSkippedDateConditionFailsClosedBeforeDatabaseRead(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $provider = $this->createMock(DataProviderInterface::class);
        $provider->method('getSearchCriteria')->willReturn($this->criteria(['product_sku' => ['like']]));
        $provider->expects(self::never())->method('getSearchResult');
        $query = new JournalExportQuery($request, $this->listingFilter($provider));

        $this->expectException(LocalizedException::class);
        $query->read(
            '{"filters":{"product_sku":"Sample","occurred_at":{"from":"invalid"}}}',
            EventCollection::fieldsFor(false),
            1001
        );
    }

    #[DataProvider('invalidQueries')]
    public function testRejectsInvalidOrUnpermittedRequests(string $json): void
    {
        $request = $this->createMock(RequestInterface::class);
        $filter = $this->createMock(Filter::class);
        $request->expects(self::never())->method('setParams');
        $filter->expects(self::never())->method('getComponent');

        $this->expectException(LocalizedException::class);
        (new JournalExportQuery($request, $filter))->read($json, EventCollection::fieldsFor(false), 1001);
    }

    public static function invalidQueries(): array
    {
        return [
            'empty filter' => ['{"filters":{}}'],
            'malformed JSON' => ['{"filters":'],
            'personal filter' => ['{"filters":{"actor_name":"Reviewer"}}'],
            'field value filter' => ['{"filters":{"changes":"Test"}}'],
            'non-scalar text' => ['{"filters":{"scope":["stores/4"]}}'],
            'empty range' => ['{"filters":{"parent_event_id":{}}}'],
            'bad numeric range' => ['{"filters":{"event_id":{"to":"test"}}}'],
            'caller-selected namespace' => ['{"filters":{"scope":"stores/4"},"namespace":"test_listing"}'],
            'personal sort' => ['{"filters":{"scope":"stores/4"},"sorting":{"field":"actor_name","direction":"asc"}}'],
        ];
    }

    private function listingFilter(DataProviderInterface $provider): Filter
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getDataProvider')->willReturn($provider);
        $component = $this->createStub(UiComponentInterface::class);
        $component->method('getContext')->willReturn($context);
        $filter = $this->createMock(Filter::class);
        $filter->expects(self::once())->method('getComponent')->willReturn($component);
        $filter->expects(self::once())->method('prepareComponent')->with($component);
        return $filter;
    }

    private function criteria(array $conditions): SearchCriteria
    {
        $groups = [];
        foreach ($conditions as $field => $types) {
            foreach ($types as $type) {
                $groups[] = new FilterGroup(['filters' => [new GridFilter(['field' => $field, 'condition_type' => $type])]]);
            }
        }
        return (new SearchCriteria())->setFilterGroups($groups);
    }
}
