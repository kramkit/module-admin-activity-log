<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Impact;

use KramKit\AdminActivityLog\Block\Adminhtml\Event\CheckoutImpact;
use KramKit\AdminActivityLog\Controller\Adminhtml\Event\Index;
use KramKit\AdminActivityLog\Model\Correction\Targets;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Impact\CheckoutReport;
use KramKit\AdminActivityLog\Model\Impact\CheckoutValue;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class CheckoutImpactTest extends TestCase
{
    public function testOnlyRecordedTransitionsOnExactlyTheTenCheckoutPathsAreSupported(): void
    {
        $paths = array_merge(array_keys(Targets::all()), [
            'payment/checkmo/active', 'payment/banktransfer/active', 'payment/cashondelivery/active',
        ]);
        self::assertCount(10, array_unique($paths));
        foreach ($paths as $path) {
            self::assertNotNull(Rules::checkoutCheck($path));
            $report = $this->report([[], []])->forEvent($this->event($path, 'default/0'));
            self::assertSame('available', $report['state']);
        }

        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $reporter = new CheckoutReport(
            new Rules(),
            $resource,
            $this->createStub(StoreRepositoryInterface::class),
            $this->createStub(ScopeConfigInterface::class)
        );
        foreach ([
            $this->event('payment/checkmo/payable_to', 'default/0'),
            $this->event('payment/checkmo/active/extra', 'default/0'),
            $this->event('PAYMENT/CHECKMO/ACTIVE', 'default/0'),
            $this->event(Targets::GUEST_CHECKOUT, 'stores/0'),
            $this->event(Targets::GUEST_CHECKOUT, 'websites/0001'),
            array_replace($this->event(Targets::GUEST_CHECKOUT, 'default/0'), ['outcome' => 'failure']),
            array_replace($this->event(Targets::GUEST_CHECKOUT, 'default/0'), ['event_type' => 'config.created']),
        ] as $event) {
            self::assertNull($reporter->forEvent($event));
        }
    }

    public function testAllowedValuesPreserveZerosAndCompareDecimalsWithoutFloatConversion(): void
    {
        $stored = CheckoutValue::stored('amount', '00000000000000000000.000000000000');
        $resolved = CheckoutValue::resolved('amount', 0);
        self::assertSame('00000000000000000000.000000000000', $stored['value']);
        self::assertSame('same', CheckoutValue::resolvedComparison($stored, $resolved));
        self::assertSame('0.000001', CheckoutValue::resolved('amount', 1.0e-6)['value']);
        self::assertSame('0.01', CheckoutValue::resolved('positive_amount', 0.01)['value']);
        self::assertSame('invalid', CheckoutValue::resolved('positive_amount', '0.00')['state']);
        self::assertSame('invalid', CheckoutValue::resolved('flag', 1.0)['state']);
        self::assertSame('0', CheckoutValue::resolved('flag', false)['value']);
        self::assertSame('different', CheckoutValue::resolvedComparison(
            CheckoutValue::stored('amount', '99999999999999.000000000001'),
            CheckoutValue::resolved('amount', '99999999999999.000000000002')
        ));
        foreach (['secret', '2', 'false', "1\n", [], new \stdClass()] as $value) {
            self::assertSame(['state' => 'invalid', 'value' => null], CheckoutValue::resolved('flag', $value));
        }
        foreach (['-1', '1e3', '1,00', '1.0000000000001', true] as $value) {
            self::assertSame(['state' => 'invalid', 'value' => null], CheckoutValue::stored('amount', $value));
        }
        self::assertSame('null', CheckoutValue::stored('flag', null)['state']);
        self::assertSame('empty', CheckoutValue::stored('flag', '')['state']);
        self::assertSame('different', CheckoutValue::recordedComparison(
            CheckoutValue::stored('flag', null),
            false,
            CheckoutValue::stored('flag', '0')
        ));
    }

    public function testReportShowsLowerOverridesAndChecksBothScopeAndValueMismatches(): void
    {
        $path = Targets::GUEST_CHECKOUT;
        $event = $this->event($path, 'websites/3');
        $scopes = [$this->storeView(7), $this->storeView(8), $this->storeView(9), $this->storeView(10)];
        $stored = [
            $this->row($path, 'default', 0, '1'),
            $this->row($path, 'websites', 3, '1'),
            $this->row($path, 'stores', 8, '0'),
            $this->row($path, 'stores', 9, 'secret'),
            $this->row(strtoupper($path), 'stores', 10, '0'),
        ];
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(
            fn (int $id): StoreInterface => $this->store($id, $id === 9 ? 'stale_code' : 'view_' . $id)
        );
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(3))->method('getValue')->willReturnCallback(
            static function (string $requestedPath, string $scope, int $id) use ($path): string {
                self::assertSame($path, $requestedPath);
                self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
                self::assertContains($id, [7, 8, 10]);
                return '1';
            }
        );
        $report = $this->report([$scopes, $stored], $repository, $config)->forEvent($event);
        self::assertSame('different', $report['history_comparison']);
        self::assertSame(['websites/3', 'stores/8', 'stores/9', 'websites/3'], array_column($report['views'], 'source'));
        self::assertSame(['recorded', 'override', 'override', 'recorded'], array_column($report['views'], 'relation'));
        self::assertSame(['same', 'different', 'unknown', 'same'], array_column($report['views'], 'comparison'));
        self::assertSame('0', $report['views'][1]['stored']['value']);
        self::assertSame(['state' => 'invalid', 'value' => null], $report['views'][2]['stored']);
        self::assertSame(['state' => 'scope_mismatch', 'value' => null], $report['views'][2]['resolved']);
        self::assertStringNotContainsString('secret', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testDeletedStoreOverrideUsesParentAndMissingScopeHasNoSubstitute(): void
    {
        $path = Targets::FLAT_RATE;
        $event = array_replace($this->event($path, 'stores/7'), [
            'event_type' => 'config.deleted',
            'changes' => ['value' => ['before_exists' => true, 'before' => '0', 'after_exists' => false, 'after' => null]],
        ]);
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getById')->willReturn($this->store(7, 'view_7'));
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('24.50');
        $report = $this->report([
            [$this->storeView(7)],
            [$this->row($path, 'default', 0, '24.5000')],
        ], $repository, $config)->forEvent($event);

        self::assertSame('same', $report['history_comparison']);
        self::assertSame(CheckoutValue::MISSING, $report['current']);
        self::assertSame('default/0', $report['views'][0]['source']);
        self::assertSame('inherited', $report['views'][0]['relation']);
        self::assertSame('same', $report['views'][0]['comparison']);
        self::assertSame('missing', $this->report([[]])->forEvent($event)['state']);
    }

    public function testConfigReadsStopAtTheStoreViewLimit(): void
    {
        $scopes = [];
        for ($id = 1; $id <= CheckoutReport::VIEW_LIMIT + 1; $id++) {
            $scopes[] = $this->storeView($id);
        }
        $repository = $this->createStub(StoreRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(
            fn (int $id): StoreInterface => $this->store($id, 'view_' . $id)
        );
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::exactly(CheckoutReport::VIEW_LIMIT))->method('getValue')->willReturn('1');
        $report = $this->report([$scopes, []], $repository, $config)
            ->forEvent($this->event(Targets::GUEST_CHECKOUT, 'default/0'));
        self::assertTrue($report['has_next']);
        self::assertCount(CheckoutReport::VIEW_LIMIT, $report['views']);
        self::assertSame(CheckoutReport::VIEW_LIMIT, $report['views'][CheckoutReport::VIEW_LIMIT - 1]['store_id']);
        self::assertSame('resolved_only', $report['views'][0]['comparison']);
    }

    public function testLaterEmptyPagesDoNotImplyTheWebsiteWasDeleted(): void
    {
        $event = $this->event(Targets::GUEST_CHECKOUT, 'websites/3');
        $scopes = [$this->storeView(7)];
        $report = $this->report([[], $scopes, []])->forEvent($event, '3');
        self::assertSame('available', $report['state']);
        self::assertSame(3, $report['page']);
        self::assertSame([], $report['views']);
        self::assertFalse($report['has_next']);
        self::assertSame('missing', $this->report([[], []])->forEvent($event, '3')['state']);
    }

    public function testMalformedAndOverflowingPagesUseTheFirstPage(): void
    {
        $event = $this->event(Targets::GUEST_CHECKOUT, 'default/0');
        foreach ([null, 0, false, -2, '01', '1e2', "2\n", ['2'], '2623', PHP_INT_MAX] as $input) {
            self::assertSame(1, $this->report([[], []])->forEvent($event, $input)['page']);
        }
        self::assertSame(2622, $this->report([[], []])->forEvent($event, '2622')['page']);
    }

    public function testViewPermissionIsCheckedBeforeReadingTheReport(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')->with(Index::ADMIN_RESOURCE)->willReturn(false);
        $block = $this->getMockBuilder(CheckoutImpact::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthorization', 'getParentBlock'])
            ->getMock();
        $block->method('getAuthorization')->willReturn($authorization);
        $block->expects(self::once())->method('getParentBlock')->willReturn(new DataObject([
            'event' => $this->event(Targets::GUEST_CHECKOUT, 'default/0'),
        ]));
        self::assertNull($block->getReport());
    }

    private function report(
        array $results,
        ?StoreRepositoryInterface $stores = null,
        ?ScopeConfigInterface $config = null
    ): CheckoutReport {
        $resource = $this->createStub(ResourceConnection::class);
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'joinLeft', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('quoteInto')->willReturn('predicate');
        $db->expects(self::exactly(count($results)))->method('fetchAll')->willReturnOnConsecutiveCalls(...$results);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        return new CheckoutReport(
            new Rules(),
            $resource,
            $stores ?? $this->createStub(StoreRepositoryInterface::class),
            $config ?? $this->createStub(ScopeConfigInterface::class)
        );
    }

    private function event(string $path, string $scope): array
    {
        return [
            'entity_type' => 'config',
            'entity_id' => $path,
            'event_type' => 'config.updated',
            'outcome' => 'success',
            'scope' => $scope,
            'changes' => '{"value":{"before_exists":true,"before":"1","after_exists":true,"after":"0"}}',
        ];
    }

    private function storeView(int $id): array
    {
        return [
            'store_id' => $id,
            'store_code' => 'view_' . $id,
            'store_name' => 'View ' . $id,
            'website_id' => 3,
            'website_name' => 'Website 3',
            'is_active' => 1,
        ];
    }

    private function store(int $id, string $code): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn(3);
        $store->method('getCode')->willReturn($code);
        return $store;
    }

    private function row(string $path, string $scope, int $id, mixed $value): array
    {
        return ['path' => $path, 'scope' => $scope, 'scope_id' => $id, 'value' => $value];
    }
}
