<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Integration;

use KramKit\AdminActivityLog\Model\Evidence\Notices;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Evidence\WorkerState;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class RecipientQuotaTest extends TestCase
{
    public function testSharedFindingIdsDoNotConsumeAnotherRecipientsAllowance(): void
    {
        if (getenv('KRAMKIT_ACTIVITY_INTEGRATION') !== '1') {
            self::markTestSkipped('Use a disposable Magento integration database.');
        }
        $base = ObjectManager::getInstance()->get(ResourceConnection::class);
        $db = $base->getConnection();
        $tables = [];
        try {
            foreach (['notice', 'evidence_state'] as $suffix) {
                $name = 'kramkit_admin_activity_' . $suffix;
                $table = 'delivery_' . bin2hex(random_bytes(8));
                $source = $db->quoteIdentifier($base->getTableName($name));
                $db->query('CREATE TEMPORARY TABLE ' . $db->quoteIdentifier($table) . ' LIKE ' . $source);
                $tables[$name] = $table;
            }
            $resource = $this->createStub(ResourceConnection::class);
            $resource->method('getConnection')->willReturn($db);
            $resource->method('getTableName')->willReturnCallback(static fn (string $name) => $tables[$name]);
            $policy = $this->createStub(Policy::class);
            $policy->method('recipientIds')->willReturn(range(1, 32));
            $policy->method('alertLimit')->willReturn(2);
            $worker = new Notices($resource, $policy, new WorkerState($resource));
            $notices = $tables['kramkit_admin_activity_notice'];
            $recent = gmdate('Y-m-d H:i:s', time() - 180);
            $expired = gmdate('Y-m-d H:i:s', time() - 7200);
            $rows = [];
            foreach (range(1, 33) as $recipient) {
                foreach (range(1, 5) as $id) {
                    $rows[] = [
                        'recipient_id' => $recipient,
                        'finding_id' => $id,
                        'created_at' => $expired,
                        'delivered_at' => $id === 1 ? $expired : ($id <= 1 + $recipient % 3 ? $recent : null),
                    ];
                }
            }
            $db->insertMultiple($notices, $rows);
            $query = $db->select()->from($notices, ['recipient_id', 'finding_id', 'delivered_at'])
                ->where('delivered_at > ?', $expired)->order(['recipient_id', 'finding_id']);
            $worker->deliver();
            $delivered = $db->fetchAll($query);
            $worker->deliver();
            self::assertSame($delivered, $db->fetchAll($query));
            $byRecipient = [];
            foreach ($delivered as $row) {
                $byRecipient[(int) $row['recipient_id']][] = (int) $row['finding_id'];
            }
            self::assertSame(array_fill(1, 32, [2, 3]), $byRecipient);
        } finally {
            foreach ($tables as $table) {
                $db->dropTemporaryTable($table);
            }
        }
    }
}
