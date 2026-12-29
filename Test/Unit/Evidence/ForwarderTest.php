<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\FileSink;
use KramKit\AdminActivityLog\Model\Evidence\Forwarder;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\SinkException;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ForwarderTest extends TestCase
{
    private const OUTBOX = 'kramkit_admin_activity_outbox';
    private const EVENTS = 'kramkit_admin_activity_event';
    private const STREAM = '0123456789abcdef0123456789abcdef';

    private array $state = [
        'sink_id' => null,
        'delivered_sequence' => 0,
        'delivered_digest' => null,
        'verified_sequence' => 0,
        'verified_digest' => null,
        'verify_target' => 0,
        'verify_target_digest' => null,
        'status' => null,
    ];
    private int $transactions = 0;
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if ($this->directory === null) {
            return;
        }
        foreach (array_diff(scandir($this->directory), ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        rmdir($this->directory);
    }

    public function testDeliveryCapsCatchUpAndAcknowledgesSyncedReceiptsInBatches(): void
    {
        $next = 1;
        $published = 0;
        $synced = 0;
        $sink = $this->createMock(FileSink::class);
        $sink->expects(self::exactly(20))->method('open')->willReturn(['/evidence', self::STREAM]);
        $sink->method('read')->willReturnCallback(
            static fn (string $directory, string $stream, int $sequence, bool $required): ?array =>
                $required ? ['digest' => (string) $sequence] : null
        );
        $sink->expects(self::exactly(1000))->method('write')->willReturnCallback(
            static function (
                string $directory,
                string $stream,
                int $sequence,
                ?string $previous,
                array $event
            ) use (&$published, &$synced): array {
                self::assertSame($published, $synced);
                self::assertSame(++$published, $sequence);
                self::assertSame($sequence, $event['event_id']);
                self::assertSame($sequence === 1 ? null : (string) ($sequence - 1), $previous);
                return ['digest' => (string) $sequence];
            }
        );
        $sink->expects(self::exactly(1000))->method('syncDirectory')->willReturnCallback(
            static function () use (&$synced): void {
                ++$synced;
            }
        );

        $db = $this->database();
        $db->expects(self::never())->method('delete');
        $db->expects(self::exactly(40))->method('fetchAll')->willReturnCallback(
            function (Select $query) use (&$next): array {
                self::assertSame([['event_id', 'ASC']], $query->getPart(Select::ORDER));
                self::assertSame(50, $query->getPart(Select::LIMIT_COUNT));
                if ($this->isLegacy($query)) {
                    return [];
                }
                self::assertSame(['(forwarding_pending = 1)'], $query->getPart(Select::WHERE));
                return $this->rows(range($next, $next + 49), false);
            }
        );
        $db->expects(self::exactly(20))->method('update')->willReturnCallback(
            static function (string $table, array $values, array $where) use (&$next, &$synced): int {
                self::assertSame(self::EVENTS, $table);
                self::assertSame($next + 49, $synced);
                self::assertSame(['forwarding_pending' => 0, 'pending_evidence' => null], $values);
                self::assertSame(['event_id IN (?)' => range($next, $synced), 'forwarding_pending = ?' => 1], $where);
                $next += 50;
                return 50;
            }
        );

        $this->forwarder($db, $sink)->deliver();
        self::assertSame(20, $this->transactions);
        self::assertSame(1000, $this->state['delivered_sequence']);
        self::assertSame('1000', $this->state['delivered_digest']);
        self::assertSame(0, $this->state['verified_sequence']);
    }

    public function testInterruptedBatchReconcilesPublishedReceiptsBeforeALowerEventId(): void
    {
        $sink = $this->mountedSink();
        $replaying = false;
        $acknowledgements = [];
        $db = $this->database();
        $db->expects(self::exactly(8))->method('fetchAll')->willReturnCallback(
            function (Select $query) use (&$replaying): array {
                $legacy = $this->isLegacy($query);
                $where = $query->getPart(Select::WHERE);
                if (!$legacy) {
                    self::assertSame('(forwarding_pending = 1)', array_shift($where));
                }
                if (!$replaying) {
                    self::assertSame([], $where);
                    return $legacy ? $this->rows([1002]) : $this->rows([1003], false);
                }
                if (!$legacy) {
                    $where = [substr($where[0], strlen('AND '))];
                }
                return match ($where) {
                    ['(event_id = 1002)'] => $legacy ? $this->rows([1002]) : [],
                    ['(event_id = 1003)'] => $legacy ? [] : $this->rows([1003], false),
                    ['(event_id NOT IN (1002, 1003))'] => $legacy ? [] : $this->rows([1001], false),
                    default => throw new \LogicException('Unexpected pending evidence lookup. ' . json_encode($where)),
                };
            }
        );
        $db->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$replaying, &$acknowledgements): int {
                if (!$replaying) {
                    throw new \RuntimeException('Interrupted before acknowledgement');
                }
                $acknowledgements[] = $where['event_id IN (?)'];
                return count($where['event_id IN (?)']);
            }
        );
        $db->expects(self::once())->method('update')->willReturnCallback(
            static function (string $table, array $values, array $where) use (&$acknowledgements): int {
                $acknowledgements[] = $where['event_id IN (?)'];
                return count($where['event_id IN (?)']);
            }
        );

        $forwarder = $this->forwarder($db, $sink);
        try {
            $forwarder->deliver();
            self::fail('The first batch must stop before acknowledgement.');
        } catch (\RuntimeException $error) {
            self::assertSame('Interrupted before acknowledgement', $error->getMessage());
        }
        self::assertSame(0, $this->state['delivered_sequence']);
        $first = $sink->read($this->directory, self::STREAM, 1, true);
        $second = $sink->read($this->directory, self::STREAM, 2, true);

        $replaying = true;
        $forwarder->deliver();
        self::assertSame([[1002], [1003, 1001]], $acknowledgements);
        self::assertSame($first, $sink->read($this->directory, self::STREAM, 1, true));
        self::assertSame($second, $sink->read($this->directory, self::STREAM, 2, true));
        $third = $sink->read($this->directory, self::STREAM, 3, true);
        self::assertSame(1001, $third['event']['event_id']);
        self::assertSame($second['digest'], $third['previous_digest']);
        self::assertSame($third['digest'], $this->state['delivered_digest']);
        self::assertSame(3, $this->state['delivered_sequence']);
    }

    public function testMissingReceiptsPauseDeliveryAndInvalidateAnIncompleteVerificationPass(): void
    {
        $sink = $this->mountedSink();
        $first = $sink->write($this->directory, self::STREAM, 1, null, ['event_id' => 1]);
        $tip = $sink->write($this->directory, self::STREAM, 2, $first['digest'], ['event_id' => 2]);
        $this->state = [
            'sink_id' => self::STREAM,
            'delivered_sequence' => 2,
            'delivered_digest' => $tip['digest'],
            'verified_sequence' => 1,
            'verified_digest' => $first['digest'],
            'verify_target' => 2,
            'verify_target_digest' => $tip['digest'],
            'status' => 'ready',
        ];
        $db = $this->database();
        $db->expects(self::exactly(2))->method('fetchAll')->willReturn([]);
        $db->expects(self::never())->method('delete');
        $forwarder = $this->forwarder($db, $sink);

        unlink($this->directory . '/00000000000000000002.json');
        $forwarder->deliver();
        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);
        self::assertSame(2, $this->state['delivered_sequence']);
        self::assertSame(0, $this->state['verified_sequence']);
        self::assertSame(0, $this->state['verify_target']);

        $sink->write($this->directory, self::STREAM, 2, $first['digest'], ['event_id' => 2]);
        unlink($this->directory . '/00000000000000000001.json');
        $forwarder->verify();
        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);
        $forwarder->deliver();
        self::assertSame($tip['digest'], $this->state['delivered_digest']);

        $sink->write($this->directory, self::STREAM, 1, null, ['event_id' => 1]);
        $forwarder->verify();
        self::assertSame('ready', $this->state['status']);
        self::assertSame(2, $this->state['verified_sequence']);
        self::assertSame($tip['digest'], $this->state['verified_digest']);
    }

    #[DataProvider('invalidPendingRows')]
    public function testInvalidPendingEvidenceRemainsQueuedWithoutWritingAReceipt(array $legacy, array $current): void
    {
        $sink = $this->mountedSink();
        $db = $this->database();
        $db->expects(self::exactly(4))->method('fetchAll')->willReturnOnConsecutiveCalls(
            $legacy,
            $current,
            $legacy,
            $current
        );
        $db->expects(self::never())->method('delete');
        $db->expects(self::never())->method('update');
        $forwarder = $this->forwarder($db, $sink);
        $forwarder->deliver();
        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);

        $forwarder->verify();
        $forwarder->deliver();

        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);
        self::assertSame(0, $this->state['delivered_sequence']);
        self::assertNull($sink->read($this->directory, self::STREAM, 1, false));
    }

    public static function invalidPendingRows(): iterable
    {
        $payload = [
            'occurred_at_utc' => '2026-12-29 10:00:00',
            'operation' => 'product.updated',
            'outcome' => 'success',
            'channel' => 'admin',
            'parent_event_id' => null,
        ];
        $row = static fn (?string $body): array => [['event_id' => '7', 'body' => $body]];
        $json = static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR);
        yield 'missing projection' => [[], $row(null)];
        yield 'malformed projection' => [[], $row('{')];
        yield 'private field' => [[], $row($json($payload + ['actor_name' => 'Private Name']))];
        yield 'private operation' => [[], $row($json(['operation' => 'product.private'] + $payload))];
        yield 'missing legacy ID' => [$row($json($payload)), []];
        yield 'mismatched legacy ID' => [$row($json(['event_id' => 9] + $payload)), []];
        yield 'private legacy value' => [$row($json(['event_id' => 7, 'prior_sku' => 'Private SKU'] + $payload)), []];
        yield 'duplicate pending event' => [$row($json(['event_id' => 7] + $payload)), $row($json($payload))];
    }

    public function testPublishedReceiptWithoutPendingEvidencePausesDelivery(): void
    {
        $sink = $this->mountedSink();
        $receipt = $sink->write($this->directory, self::STREAM, 1, null, ['event_id' => 7]);
        $db = $this->database();
        $db->expects(self::exactly(4))->method('fetchAll')->willReturnCallback(function (Select $query): array {
            self::assertContains($this->isLegacy($query) ? '(event_id = 7)' : 'AND (event_id = 7)', $query->getPart(Select::WHERE));
            self::assertSame(1, $query->getPart(Select::LIMIT_COUNT));
            return [];
        });
        $db->expects(self::never())->method('delete');
        $db->expects(self::never())->method('update');
        $forwarder = $this->forwarder($db, $sink);
        $forwarder->deliver();
        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);

        $forwarder->verify();
        $forwarder->deliver();

        self::assertSame(SinkException::INTEGRITY_ERROR, $this->state['status']);
        self::assertSame(0, $this->state['delivered_sequence']);
        self::assertSame($receipt, $sink->read($this->directory, self::STREAM, 1, true));
    }

    public function testFailedDirectorySyncAcknowledgesOnlyTheDurablePrefix(): void
    {
        $mounted = $this->mountedSink();
        $sink = $this->getMockBuilder(FileSink::class)
            ->setConstructorArgs([new DirectoryList(dirname(__DIR__, 3))])
            ->onlyMethods(['syncDirectory'])
            ->getMock();
        $syncs = 0;
        $sink->expects(self::exactly(4))->method('syncDirectory')->willReturnCallback(
            static function (string $directory) use ($mounted, &$syncs): void {
                if (++$syncs === 2) {
                    throw new SinkException(SinkException::UNAVAILABLE);
                }
                $mounted->syncDirectory($directory);
            }
        );
        $db = $this->database();
        $db->expects(self::exactly(6))->method('fetchAll')->willReturnOnConsecutiveCalls(
            $this->rows([7, 9, 11]),
            [],
            $this->rows([9]),
            [],
            $this->rows([11]),
            []
        );
        $deleted = [];
        $db->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$deleted): int {
                $ids = $where['event_id IN (?)'];
                $deleted[] = $ids;
                return count($ids);
            }
        );
        $forwarder = $this->forwarder($db, $sink);

        $forwarder->deliver();
        self::assertSame([[7]], $deleted);
        self::assertSame(1, $this->state['delivered_sequence']);
        self::assertSame(SinkException::UNAVAILABLE, $this->state['status']);
        $second = $sink->read($this->directory, self::STREAM, 2, true);
        self::assertNull($sink->read($this->directory, self::STREAM, 3, false));

        $forwarder->verify();
        self::assertSame(1, $this->state['verified_sequence']);
        self::assertSame(SinkException::UNAVAILABLE, $this->state['status']);
        self::assertSame([[7]], $deleted);

        $forwarder->deliver();
        self::assertSame([[7], [9, 11]], $deleted);
        self::assertSame(3, $this->state['delivered_sequence']);
        self::assertSame('ready', $this->state['status']);
        self::assertSame($second, $sink->read($this->directory, self::STREAM, 2, true));
    }

    public function testVerificationResumesPinnedTargetAndYieldsAfterACompletePass(): void
    {
        $sink = $this->createMock(FileSink::class);
        $sink->expects(self::exactly(11))->method('open')->willReturn(['/evidence', self::STREAM]);
        $sink->expects(self::exactly(10013))->method('read')->willReturnCallback(
            static fn (string $directory, string $stream, int $sequence, bool $required): array => [
                'digest' => (string) $sequence,
                'previous_digest' => $sequence === 1 ? null : (string) ($sequence - 1),
            ]
        );
        $db = $this->database();
        $db->expects(self::never())->method('fetchAll');
        $db->expects(self::never())->method('delete');
        $forwarder = $this->forwarder($db, $sink);

        $this->state['delivered_sequence'] = 10002;
        $this->state['delivered_digest'] = '10002';
        $forwarder->verify();
        self::assertSame(10, $this->transactions);
        self::assertSame(10000, $this->state['verified_sequence']);
        self::assertSame(10002, $this->state['verify_target']);

        $this->state['delivered_sequence'] = 10004;
        $this->state['delivered_digest'] = '10004';
        $forwarder->verify();
        self::assertSame(11, $this->transactions);
        self::assertSame(10002, $this->state['verified_sequence']);
        self::assertSame('10002', $this->state['verified_digest']);
        self::assertSame('ready', $this->state['status']);
    }

    private function forwarder(Mysql $db, FileSink $sink): Forwarder
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $policy = $this->createStub(Policy::class);
        $policy->method('forward')->willReturn(true);
        $policy->method('forwardDirectory')->willReturn($this->directory ?? '/evidence');
        $state = $this->createStub(WorkerState::class);
        $state->method('execute')->willReturnCallback(function (string $worker, callable $work) use ($db): void {
            self::assertSame('forwarding', $worker);
            ++$this->transactions;
            $work($db, $this->state);
        });
        $state->method('update')->willReturnCallback(function (Mysql $db, string $worker, array $updates): void {
            self::assertSame('forwarding', $worker);
            $this->state = $updates + $this->state;
        });

        return new Forwarder($resource, $policy, $state, $sink);
    }

    private function database(): Mysql
    {
        $db = $this->createMock(Mysql::class);
        $db->method('select')->willReturnCallback(
            static fn (): Select => new Select($db, new SelectRenderer([]))
        );
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $clause, int|string|array $value): string =>
                str_replace('?', implode(', ', (array) $value), $clause)
        );
        return $db;
    }

    private function mountedSink(): FileSink
    {
        $this->directory = sys_get_temp_dir() . '/activity-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        file_put_contents(
            $this->directory . '/.kramkit-evidence-sink',
            'kramkit-admin-activity-evidence-v1 ' . self::STREAM . "\n"
        );
        return new FileSink(new DirectoryList(dirname(__DIR__, 3)));
    }

    private function isLegacy(Select $query): bool
    {
        return array_key_exists(self::OUTBOX, $query->getPart(Select::FROM));
    }

    private function rows(array $ids, bool $legacy = true): array
    {
        $payload = (new RedactedEvent())->payload([
            'occurred_at' => '2026-12-29 10:00:00',
            'event_type' => 'product.updated',
            'outcome' => 'success',
            'channel' => 'admin',
        ]);
        return array_map(static fn (int $id): array => [
            'event_id' => (string) $id,
            'body' => json_encode($legacy ? ['event_id' => $id] + $payload : $payload, JSON_THROW_ON_ERROR),
        ], $ids);
    }
}
