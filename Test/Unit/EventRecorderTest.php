<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Observer\Authentication\RecordCredentialsRejected;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class EventRecorderTest extends TestCase
{
    public function testRejectedAttemptDiscardsAllSuppliedIdentityAndDiagnosticData(): void
    {
        $rows = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(3))->method('insert')
            ->willReturnCallback(static function (string $table, array $row) use (&$rows): int {
                $rows[] = $row;
                return 1;
            });
        $recorder = $this->recorder($db, new NullLogger());
        $rejected = new RecordCredentialsRejected($recorder);
        $event = new Event(['user_name' => 'private-input', 'exception' => new \Exception('private-exception')]);
        $rejected->execute(new Observer(['event' => $event]));
        $recorder->record('auth.credentials_accepted', 'success', 8, 'Operator');
        $recorder->_resetState();
        $recorder->record('auth.logout', 'success', 8, 'Operator', parentEventId: 0);

        self::assertSame('auth.credentials_rejected', $rows[0]['event_type']);
        self::assertSame('failure', $rows[0]['outcome']);
        self::assertArrayNotHasKey('actor_id', $rows[0]);
        self::assertArrayNotHasKey('actor_name', $rows[0]);
        self::assertArrayNotHasKey('changes', $rows[0]);
        self::assertSame(8, $rows[1]['actor_id']);
        self::assertSame(0, $rows[2]['parent_event_id']);
        self::assertStringNotContainsString('private-', json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertSame($rows[0]['correlation_id'], $rows[1]['correlation_id']);
        self::assertNotSame($rows[0]['correlation_id'], $rows[2]['correlation_id']);
    }

    public function testOnlyNullColumnsAreOmittedFromAStoredChange(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $row = [];
        $db->expects(self::once())->method('insert')
            ->willReturnCallback(static function (string $table, array $data) use (&$row): int {
                $row = $data;
                return 1;
            });
        $changes = ['price' => ['before' => null, 'after' => '0', 'before_exists' => false, 'after_exists' => true]];
        $this->recorder($db, new NullLogger())->record(
            'product.updated', 'success', 8, '', 'product', '17', $changes, 'default/0', '0', 0
        );
        self::assertSame('', $row['actor_name']);
        self::assertSame('0', $row['product_sku']);
        self::assertSame(0, $row['parent_event_id']);
        self::assertArrayNotHasKey('prior_sku', $row);
        self::assertSame($changes, json_decode($row['changes'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testStorageFailureReportsOnlyExceptionTypeAndPreservesCaller(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('insert')->willThrowException(new \RuntimeException('private SQL'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Admin Activity Log could not capture an event.', ['type' => \RuntimeException::class])
            ->willThrowException(new \LogicException('unavailable logger'));

        ($this->recorder($db, $logger))->record('auth.credentials_rejected', 'failure');
    }

    public function testBusinessWriteDeadlockReachesTheMagentoTransactionOwner(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('insert')->willThrowException(new DeadlockException());
        $recorder = $this->recorder($db, new NullLogger());

        $this->expectException(DeadlockException::class);
        $recorder->record('product.updated', 'success', 8, 'Operator', 'product', '42');
    }

    private function recorder(AdapterInterface $db, LoggerInterface $logger): EventRecorder
    {
        $context = new \KramKit\AdminActivityLog\Model\Capture\Context(
            $this->createStub(\Magento\Framework\App\State::class),
            $this->createStub(\Magento\Backend\Model\Auth::class),
            $this->createStub(\Magento\Authorization\Model\UserContextInterface::class)
        );
        return new EventRecorder(
            $this->resource($db),
            $logger,
            $context,
            $this->createStub(\KramKit\AdminActivityLog\Model\Evidence\Intake::class),
            $this->createStub(\KramKit\AdminActivityLog\Model\Correction\Revision::class),
            $this->createStub(\KramKit\AdminActivityLog\Model\Network::class),
            $this->createStub(\KramKit\AdminActivityLog\Model\Diagnostics::class),
            $this->createStub(\KramKit\AdminActivityLog\Model\ScopeSnapshot::class)
        );
    }

    private function resource(AdapterInterface $db): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('store_kramkit_admin_activity_event');
        return $resource;
    }
}
