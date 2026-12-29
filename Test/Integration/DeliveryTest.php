<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Correction\Revision;
use KramKit\AdminActivityLog\Model\Diagnostics;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\FileSink;
use KramKit\AdminActivityLog\Model\Evidence\Forwarder;
use KramKit\AdminActivityLog\Model\Evidence\Intake;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\RedactedEvent;
use KramKit\AdminActivityLog\Model\Evidence\Rules;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use KramKit\AdminActivityLog\Model\Health;
use KramKit\AdminActivityLog\Model\Network;
use KramKit\AdminActivityLog\Model\Retention;
use KramKit\AdminActivityLog\Model\ScopeSnapshot;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class DeliveryTest extends TestCase
{
    private const PREFIX = 'kramkit_admin_activity_';

    public function testRollbackAndMixedQueueRecoveryPreserveRedactedReceiptsAndRetention(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use an isolated Magento integration database.');
        }
        $source = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $source->getConnection();
        self::assertSame(0, $db->getTransactionLevel());
        $suffix = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir() . '/activity-' . $suffix;
        $stream = bin2hex(random_bytes(16));
        $tables = [];
        try {
            self::assertTrue(mkdir($directory, 0700));
            file_put_contents($directory . '/.kramkit-evidence-sink', 'kramkit-admin-activity-evidence-v1 ' . $stream . "\n");
            foreach (['event', 'outbox', 'evidence_state', 'signal', 'health'] as $name) {
                $table = 'activity_' . $suffix . '_' . $name;
                $db->createTemporaryTableLike($table, $source->getTableName(self::PREFIX . $name));
                $tables[$name] = $table;
            }
            $this->exerciseDelivery($db, $source, $tables, $directory, $stream);
        } finally {
            while ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            foreach ($tables as $table) {
                $db->dropTemporaryTable($table);
            }
            if (is_dir($directory)) {
                foreach (array_diff(scandir($directory), ['.', '..']) as $file) {
                    unlink($directory . '/' . $file);
                }
                rmdir($directory);
            }
        }
    }

    private function exerciseDelivery(
        AdapterInterface $db,
        ResourceConnection $source,
        array $tables,
        string $directory,
        string $stream
    ): void {
        $events = $tables['event'];
        $outbox = $tables['outbox'];
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static function (string $name) use ($tables, $source): string {
            return $tables[substr($name, strlen(self::PREFIX))] ?? $source->getTableName($name);
        });
        $forward = true;
        $policy = $this->createStub(Policy::class);
        $policy->method('forward')->willReturnCallback(static function () use (&$forward): bool {
            return $forward;
        });
        $policy->method('forwardDirectory')->willReturn($directory);
        $redaction = new RedactedEvent();
        $context = $this->createStub(Context::class);
        $context->method('channel')->willReturn('queue');
        $context->method('correlationId')->willReturn(bin2hex(random_bytes(16)));
        $recorder = new EventRecorder(
            $resource,
            new NullLogger(),
            $context,
            new Intake($policy, $this->createStub(Rules::class), $redaction),
            $this->createStub(Revision::class),
            $this->createStub(Network::class),
            new Diagnostics($resource),
            $this->createStub(ScopeSnapshot::class)
        );
        $record = static fn (): ?int => $recorder->record(
            'product.updated', 'success', 42, 'Private Admin', 'product', 'Private Entity',
            ['price' => ['before' => 'Private Value', 'after' => '19.30']], productSku: 'Private SKU'
        );
        $journal = static fn (int $id): array|false => $db->fetchRow($db->select()->from($events)->where('event_id = ?', $id));

        $state = new class ($resource) extends WorkerState {
            private bool $interrupt = true;

            public function update(AdapterInterface $db, string $worker, array $values): void
            {
                parent::update($db, $worker, $values);
                if ($worker === 'forwarding' && $this->interrupt) {
                    $this->interrupt = false;
                    throw new \RuntimeException('Interrupted acknowledgement');
                }
            }
        };
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('1');
        $health = new Health($resource, $recorder, new Retention($resource, $config, $state, $recorder), $policy);
        $sink = new FileSink(new DirectoryList(BP));
        $worker = new Forwarder($resource, $policy, $state, $sink);

        $db->insert($events, [
            'event_id' => random_int(1_000_000_000, 2_000_000_000),
            'occurred_at' => gmdate('Y-m-d H:i:s'),
            'event_type' => 'operation.started',
            'outcome' => 'observed',
            'correlation_id' => bin2hex(random_bytes(16)),
        ]);
        $db->beginTransaction();
        $lateId = $record();
        self::assertIsInt($lateId);
        $late = $journal($lateId);
        self::assertIsArray($late);
        self::assertSame(1, (int) $late['forwarding_pending']);
        self::assertSame(1, $health->snapshot()['pending_delivery']);
        $db->rollBack();
        self::assertFalse($journal($lateId));
        self::assertSame(0, $health->snapshot()['pending_delivery']);

        $forward = false;
        $legacyId = $record();
        self::assertIsInt($legacyId);
        $legacy = $journal($legacyId);
        self::assertSame(0, (int) $legacy['forwarding_pending']);
        self::assertNull($legacy['pending_evidence']);
        $db->insert($outbox, [
            'event_id' => $legacyId,
            'body' => json_encode($redaction->project($legacyId, $legacy), JSON_THROW_ON_ERROR),
        ]);
        $forward = true;
        $currentId = $record();
        self::assertIsInt($currentId);
        $projection = $journal($currentId)['pending_evidence'];
        self::assertStringNotContainsString('Private', $projection);
        self::assertArrayNotHasKey('event_id', json_decode($projection, true, flags: JSON_THROW_ON_ERROR));

        $db->update($events, ['occurred_at' => '2000-01-01 00:00:00'], ['event_id IN (?)' => [$legacyId, $currentId]]);
        $pending = $health->snapshot();
        self::assertSame(2, $pending['pending_delivery']);
        self::assertSame(0, $pending['retention']['catalog']['eligible']);
        try {
            $worker->deliver();
            self::fail('The first acknowledgement must be interrupted.');
        } catch (\RuntimeException $error) {
            self::assertSame('Interrupted acknowledgement', $error->getMessage());
        }
        $interrupted = $health->snapshot();
        self::assertSame(2, $interrupted['pending_delivery']);
        self::assertSame(0, (int) $interrupted['workers'][0]['delivered_sequence']);
        $before = [$sink->read($directory, $stream, 1, true), $sink->read($directory, $stream, 2, true)];
        self::assertSame([$legacyId, $currentId], array_column(array_column($before, 'event'), 'event_id'));

        // Make a previously invisible lower event ID eligible after both files have been published.
        $db->insert($events, $late);
        $secondPath = $directory . '/00000000000000000002.json';
        $secondReceipt = file_get_contents($secondPath);
        self::assertIsString($secondReceipt);
        self::assertSame(1, file_put_contents($secondPath, '{'));
        $worker->deliver();
        $worker->verify();
        $paused = $health->snapshot();
        self::assertSame('integrity_error', $paused['workers'][0]['status']);
        self::assertSame(1, (int) $paused['workers'][0]['delivered_sequence']);
        self::assertSame(2, $paused['pending_delivery']);
        self::assertSame('{', file_get_contents($secondPath));

        self::assertSame(strlen($secondReceipt), file_put_contents($secondPath, $secondReceipt));
        $worker->verify();
        $recovered = $health->snapshot();
        self::assertSame('ready', $recovered['workers'][0]['status']);
        self::assertSame(1, (int) $recovered['workers'][0]['delivered_sequence']);
        self::assertSame(2, $recovered['pending_delivery']);

        $worker->deliver();
        $delivered = $health->snapshot();
        self::assertSame(0, $delivered['pending_delivery']);
        self::assertSame(2, $delivered['retention']['catalog']['eligible']);
        self::assertSame(3, (int) $delivered['workers'][0]['delivered_sequence']);
        self::assertSame(0, (int) $journal($currentId)['forwarding_pending']);
        self::assertNull($journal($currentId)['pending_evidence']);
        self::assertSame($before[0], $sink->read($directory, $stream, 1, true));
        self::assertSame($before[1], $sink->read($directory, $stream, 2, true));
        self::assertSame(RedactedEvent::restore($currentId, $projection, false), $before[1]['event']);
        $third = $sink->read($directory, $stream, 3, true);
        self::assertSame($lateId, $third['event']['event_id']);
        self::assertSame($before[1]['digest'], $third['previous_digest']);
        self::assertNull($sink->read($directory, $stream, 4, false));

        $last = $record();
        $forward = false;
        $worker->deliver();
        self::assertSame(1, $health->snapshot()['pending_delivery']);
        $worker->drain();
        $worker->drain();
        self::assertSame(0, $health->snapshot()['pending_delivery']);
        self::assertSame($last, $sink->read($directory, $stream, 4, true)['event']['event_id']);
        self::assertSame(4, (int) $health->snapshot()['workers'][0]['verified_sequence']);
        self::assertNull($sink->read($directory, $stream, 5, false));
    }
}
