<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Diagnostics;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\Intake;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\FieldChanges;
use KramKit\AdminActivityLog\Model\Network;
use KramKit\AdminActivityLog\Model\ScopeSnapshot;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DeadlockException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ProductBatchRecorderTest extends TestCase
{
    private const TABLE = 'store_kramkit_admin_activity_event';

    public function testWritesFiveHundredAndOneChildrenWithExactQueueMarkers(): void
    {
        $before = $after = [];
        foreach (range(1, 501) as $id) {
            $before[$id]['default/0'] = ['sku' => 'fixture-' . $id, 'price' => '3.000000'];
            $after[$id]['default/0'] = ['sku' => 'fixture-' . $id, 'price' => '4.500000'];
        }

        $groups = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $db->expects(self::exactly(2))->method('insertMultiple')->with(self::TABLE, self::callback('is_array'))
            ->willReturnCallback(static function (string $table, array $rows) use (&$groups): int {
                $groups[] = $rows;
                return count($rows);
            });
        $db->expects(self::once())->method('insert')->with(self::TABLE, self::callback('is_array'))
            ->willReturnCallback(static function (string $table, array $row) use (&$groups): int {
                $groups[] = [$row];
                return 1;
            });
        $context = $this->context();
        $writer = new ChangeWriter($context, $this->recorder($db, $context, true), new FieldChanges());
        $writer->writeProducts($before, $after);

        self::assertSame([250, 250, 1], array_map('count', $groups));
        $rows = array_merge(...$groups);
        self::assertSame(array_map('strval', range(1, 501)), array_column($rows, 'entity_id'));
        foreach ([$rows[0], $rows[249], $rows[250], $rows[500]] as $row) {
            self::assertSame('product.updated', $row['event_type']);
            self::assertSame('fixture-' . $row['entity_id'], $row['product_sku']);
            self::assertSame('default/0', $row['scope']);
            self::assertSame(42, $row['actor_id']);
            self::assertSame('Opérateur', $row['actor_name']);
            self::assertSame(71, $row['parent_event_id']);
            self::assertSame('admin:42', $row['initiator']);
            self::assertSame('admin', $row['executor']);
            self::assertSame(str_repeat('a', 32), $row['correlation_id']);
            self::assertSame(1, $row['detection_pending']);
            self::assertSame(Rules::REPRICING, $row['pending_rule']);
            self::assertSame('admin/42', $row['pending_bucket']);
            self::assertSame(1, $row['forwarding_pending']);
            self::assertSame([
                'occurred_at_utc' => $row['occurred_at'],
                'operation' => 'product.updated',
                'outcome' => 'success',
                'channel' => 'admin',
                'parent_event_id' => 71,
            ], $this->decode($row['pending_evidence']));
            self::assertSame([
                'price' => $this->transition('3.000000', '4.500000', true, true),
            ], $this->decode($row['changes']));
        }
    }

    public function testPhysicalScopesKeepPriorSkuAndNullDistinctFromMissing(): void
    {
        $before = [
            1 => [
                'default/0' => ['sku' => 'ancien-é'],
                'stores/3' => ['special_price' => null],
                'stores/5' => ['price' => '6.250000'],
            ],
            2 => ['default/0' => ['sku' => 'removed']],
        ];
        $after = [
            1 => [
                'default/0' => ['sku' => 'nouveau-é'],
                'stores/4' => ['special_price' => null],
                'stores/5' => ['price' => '6.250000'],
            ],
            3 => ['default/0' => ['sku' => 'added']],
        ];
        $groups = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $db->expects(self::once())->method('insertMultiple')->willReturnCallback(
            static function (string $table, array $rows) use (&$groups): int {
                $groups[] = $rows;
                return count($rows);
            }
        );
        $db->expects(self::exactly(3))->method('insert')->willReturnCallback(static function (string $table, array $row) use (&$groups): int {
            $groups[] = [$row];
            return 1;
        });
        $context = $this->context();
        $writer = new ChangeWriter($context, $this->recorder($db, $context), new FieldChanges());
        $writer->writeProducts($before, $after);
        $writer->writeProducts($after, $after);

        self::assertSame([1, 2, 1, 1], array_map('count', $groups));
        $rows = array_merge(...$groups);
        self::assertSame(['1', '1', '1', '2', '3'], array_column($rows, 'entity_id'));
        self::assertSame(['default/0', 'stores/3', 'stores/4', 'default/0', 'default/0'], array_column($rows, 'scope'));
        self::assertSame([
            'product.updated', 'product.updated', 'product.updated', 'product.deleted', 'product.created',
        ], array_column($rows, 'event_type'));
        self::assertSame(
            ['nouveau-é', 'nouveau-é', 'nouveau-é', 'removed', 'added'],
            array_column($rows, 'product_sku')
        );
        self::assertSame('ancien-é', $rows[0]['prior_sku']);
        self::assertArrayNotHasKey('prior_sku', $rows[1]);
        self::assertArrayNotHasKey('prior_sku', $rows[2]);
        self::assertArrayNotHasKey('prior_sku', $rows[4]);
        self::assertSame(
            ['special_price' => $this->transition(null, null, true, false)],
            $this->decode($rows[1]['changes'])
        );
        self::assertSame(
            ['special_price' => $this->transition(null, null, false, true)],
            $this->decode($rows[2]['changes'])
        );
        foreach ($rows as $row) {
            self::assertArrayNotHasKey('detection_pending', $row);
            self::assertArrayNotHasKey('pending_rule', $row);
            self::assertArrayNotHasKey('pending_bucket', $row);
            self::assertArrayNotHasKey('forwarding_pending', $row);
            self::assertArrayNotHasKey('pending_evidence', $row);
        }
    }

    public function testBatchByteLimitUsesEncodedBytes(): void
    {
        $payload = str_repeat('é', 20000);
        $delta = ['description' => $this->transition(null, $payload, false, true)];
        $rows = [];
        foreach (range(1, 12) as $id) {
            $rows[] = ['product.updated', (string) $id, $delta, 'default/0', 'fixture-' . $id];
        }
        $groups = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $db->expects(self::exactly(2))->method('insertMultiple')->with(self::TABLE, self::callback('is_array'))
            ->willReturnCallback(static function (string $table, array $batch) use (&$groups): int {
                $groups[] = $batch;
                return count($batch);
            });
        $db->expects(self::never())->method('insert');
        $this->recorder($db, $this->context())->recordProducts($rows, 42, 'Operator');

        self::assertSame([6, 6], array_map('count', $groups));
        foreach ($groups as $batch) {
            self::assertSame($delta, $this->decode($batch[0]['changes']));
            self::assertLessThanOrEqual(262144, array_sum(array_map(
                static fn (array $row): int => strlen(implode('', $row)),
                $batch
            )));
        }
    }

    public function testRejectedBatchRetainsValidRowsInOrder(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $db->expects(self::once())->method('insertMultiple')->willThrowException(new \Zend_Db_Statement_Exception());
        $seen = [];
        $db->expects(self::exactly(3))->method('insert')->with(self::TABLE, self::callback('is_array'))
            ->willReturnCallback(static function (string $table, array $row) use (&$seen): int {
                if ($row['entity_id'] === '2') {
                    throw new \Zend_Db_Statement_Exception();
                }
                $seen[] = $row['entity_id'];
                return 1;
            });
        $diagnostics = $this->createMock(Diagnostics::class);
        $diagnostics->expects(self::once())->method('increment')->with('capture_error');
        $this->recorder($db, $this->context(), false, $diagnostics)->recordProducts($this->prices(), 42, 'Operator');

        self::assertSame(['1', '3'], $seen);
    }

    public function testDeadlockReachesTheTransactionOwnerWithoutSingleRowRetry(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(1);
        $db->expects(self::once())->method('insertMultiple')->willThrowException(new DeadlockException());
        $db->expects(self::never())->method('insert');

        $this->expectException(DeadlockException::class);
        $this->recorder($db, $this->context())->recordProducts($this->prices(), 42, 'Operator');
    }

    private function context(): Context
    {
        $context = $this->createStub(Context::class);
        $context->method('channel')->willReturn('admin');
        $context->method('executor')->willReturn('admin');
        $context->method('actorId')->willReturn(42);
        $context->method('actorName')->willReturn('Opérateur');
        $context->method('initiator')->willReturn('admin:42');
        $context->method('parentEventId')->willReturn(71);
        $context->method('correlationId')->willReturn(str_repeat('a', 32));
        return $context;
    }

    private function recorder(
        AdapterInterface $db,
        Context $context,
        bool $queueEnabled = false,
        ?Diagnostics $diagnostics = null
    ): EventRecorder {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn(self::TABLE);
        $policy = $this->createStub(Policy::class);
        $policy->method('detect')->willReturn($queueEnabled);
        $policy->method('forward')->willReturn($queueEnabled);
        return new EventRecorder(
            $resource,
            new NullLogger(),
            $context,
            new Intake($policy, new Rules(), new RedactedEvent()),
            $this->createStub(Revision::class),
            $this->createStub(Network::class),
            $diagnostics ?? $this->createStub(Diagnostics::class),
            $this->createStub(ScopeSnapshot::class)
        );
    }

    private function prices(): array
    {
        $delta = ['price' => $this->transition('3.000000', '4.500000', true, true)];
        return [
            ['product.updated', '1', $delta, 'default/0', 'fixture-1'],
            ['product.updated', '2', $delta, 'default/0', 'fixture-2'],
            ['product.updated', '3', $delta, 'default/0', 'fixture-3'],
        ];
    }

    private function transition(?string $before, ?string $after, bool $beforeExists, bool $afterExists): array
    {
        return [
            'before' => $before, 'after' => $after, 'before_exists' => $beforeExists, 'after_exists' => $afterExists,
        ];
    }

    private function decode(string $body): array
    {
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
