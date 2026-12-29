<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit;

use KramKit\AdminActivityLog\Block\Adminhtml\Health as HealthBlock;
use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\Policy;
use KramKit\AdminActivityLog\Model\Health;
use KramKit\AdminActivityLog\Model\Retention;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\GroupRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\UnionRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use Magento\Framework\Escaper;
use PHPUnit\Framework\TestCase;

class HealthSnapshotTest extends TestCase
{
    public function testSnapshotReadsEachQueueInOneStatementAndTracksSeparateCronJobs(): void
    {
        $now = time();
        $deliveryAt = gmdate('Y-m-d H:i:s', $now - 95);
        $detectionAt = gmdate('Y-m-d H:i:s', $now - 45);
        $db = $this->createMock(Mysql::class);
        $this->enableSelects($db);
        $db->expects(self::exactly(3))->method('fetchRow')->willReturnCallback(
            static function (Select $query) use ($deliveryAt, $detectionAt): array|false {
                $sql = $query->assemble();
                if (str_contains($sql, 'forwarding_pending = 1')) {
                    self::assertStringContainsString('WHERE (forwarding_pending = 1) UNION ALL', $sql);
                    self::assertStringContainsString('`fixture_kramkit_admin_activity_outbox`', $sql);
                    self::assertStringContainsString("JSON_EXTRACT(body, '$.occurred_at_utc')", $sql);
                    return [
                        'pending' => '5', 'timestamped' => '5', 'oldest_at' => $deliveryAt, 'latest_at' => $deliveryAt,
                    ];
                }
                if (str_contains($sql, 'detection_pending = 1')) {
                    self::assertStringContainsString('WHERE (detection_pending = 1) UNION ALL', $sql);
                    self::assertStringContainsString('`fixture_kramkit_admin_activity_signal`', $sql);
                    self::assertStringContainsString('WHERE (evaluated_at IS NULL)', $sql);
                    return [
                        'pending' => '9', 'timestamped' => '9', 'oldest_at' => $detectionAt, 'latest_at' => $detectionAt,
                    ];
                }
                self::assertStringContainsString('`event_id`', $sql);
                return false;
            }
        );
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::never())->method('beginTransaction');
        $db->expects(self::once())->method('fetchPairs')->willReturnCallback(
            static function (Select $query) use ($now): array {
                $sql = $query->assemble();
                self::assertStringContainsString('FROM `fixture_cron_schedule`', $sql);
                self::assertStringContainsString('MAX(finished_at)', $sql);
                self::assertStringContainsString("status = 'success'", $sql);
                self::assertStringContainsString(
                    "'kramkit_activity_detect', 'kramkit_activity_forward', 'kramkit_activity_verify', 'kramkit_activity_email'",
                    $sql
                );
                return [
                    'kramkit_activity_detect' => gmdate('Y-m-d H:i:s', $now - 60),
                    'kramkit_activity_forward' => gmdate('Y-m-d H:i:s', $now - 360),
                    'kramkit_activity_verify' => gmdate('Y-m-d H:i:s', $now + 600),
                ];
            }
        );
        $db->method('fetchAll')->willReturnCallback(static fn (Select $query): array =>
            str_contains($query->assemble(), 'email_notice') ? [
                ['status' => 'pending', 'total' => '3', 'oldest' => $detectionAt],
                ['status' => 'uncertain', 'total' => '1', 'oldest' => $detectionAt],
            ] : []
        );

        $report = $this->health($db, true, true)->snapshot();
        $elapsed = time() - $now;
        self::assertSame(5, $report['pending_delivery']);
        self::assertSame(9, $report['pending_detection']);
        self::assertSame($deliveryAt, $report['oldest_pending_delivery_at']);
        self::assertSame($detectionAt, $report['oldest_pending_detection_at']);
        self::assertContains($report['oldest_pending_delivery_age_seconds'], range(95, 95 + $elapsed));
        self::assertContains($report['oldest_pending_detection_age_seconds'], range(45, 45 + $elapsed));
        self::assertSame('current', $report['worker_heartbeats']['detection']['status']);
        self::assertSame('stalled', $report['worker_heartbeats']['forwarding']['status']);
        self::assertSame('invalid', $report['worker_heartbeats']['verification']['status']);
        self::assertNull($report['worker_heartbeats']['verification']['age_seconds']);
        self::assertSame('disabled', $report['worker_heartbeats']['email']['status']);
        self::assertSame(['pending' => 3, 'uncertain' => 1], $report['finding_email']['counts']);
        self::assertContains($report['finding_email']['oldest_pending_age_seconds'], range(45, 45 + $elapsed));
    }

    public function testUnavailableQueueTimesAndMissingCronAreVisibleWithTheCorrectPolicy(): void
    {
        $db = $this->createMock(Mysql::class);
        $this->enableSelects($db);
        $db->expects(self::exactly(3))->method('fetchRow')->willReturn(
            ['pending' => '2', 'timestamped' => '1', 'oldest_at' => '2025-01-01 08:00:00'],
            [
                'pending' => '2', 'timestamped' => '2', 'oldest_at' => gmdate('Y-m-d H:i:s', time() - 60),
                'latest_at' => gmdate('Y-m-d H:i:s', time() + 600),
            ],
            false
        );
        $db->expects(self::once())->method('fetchPairs')->willReturn([]);
        $db->method('fetchAll')->willReturn([]);

        $report = $this->health($db, true, false)->snapshot();
        self::assertSame(2, $report['pending_delivery']);
        self::assertNull($report['oldest_pending_delivery_at']);
        self::assertNull($report['oldest_pending_delivery_age_seconds']);
        self::assertSame(2, $report['pending_detection']);
        self::assertNull($report['oldest_pending_detection_age_seconds']);
        self::assertSame('missing', $report['worker_heartbeats']['detection']['status']);
        self::assertSame('disabled', $report['worker_heartbeats']['forwarding']['status']);
        self::assertSame('disabled', $report['worker_heartbeats']['verification']['status']);
    }

    public function testAdminTemplateShowsDisabledBacklogAndVerificationHeartbeat(): void
    {
        $block = $this->getMockBuilder(HealthBlock::class)->disableOriginalConstructor()
            ->onlyMethods(['getSnapshot', 'getNavigation'])->getMock();
        $block->expects(self::once())->method('getNavigation')->willReturn([]);
        $block->expects(self::once())->method('getSnapshot')->willReturn([
            'last_event' => false,
            'detection' => false,
            'forwarding' => false,
            'finding_email' => [
                'enabled' => true,
                'counts' => ['handed_off' => 12, 'uncertain' => 1],
                'oldest_pending_at' => null,
                'oldest_pending_age_seconds' => null,
            ],
            'pending_delivery' => 3,
            'oldest_pending_delivery_at' => '2025-01-01 08:00:00',
            'oldest_pending_delivery_age_seconds' => 65,
            'pending_detection' => 2,
            'oldest_pending_detection_at' => null,
            'oldest_pending_detection_age_seconds' => null,
            'deletion_enabled' => false,
            'diagnostics' => [],
            'workers' => [],
            'retention' => [],
            'worker_heartbeats' => [
                'verification' => ['status' => 'disabled', 'last_success_at' => '2025-01-01 08:01:00'],
            ],
        ]);
        $escaper = $this->createStub(Escaper::class);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $escaper->method('escapeHtml')->willReturnCallback($escape);
        $escaper->method('escapeHtmlAttr')->willReturnCallback($escape);
        ob_start();
        try {
            require __DIR__ . '/../../view/adminhtml/templates/health/index.phtml';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('Disabled. 3 pending delivery.', $html);
        self::assertStringContainsString('2025-01-01 08:00:00 UTC (65 seconds ago)', $html);
        self::assertStringContainsString('Age unavailable', $html);
        self::assertStringContainsString('Receipt Verification', $html);
        self::assertStringContainsString('2025-01-01 08:01:00', $html);
        self::assertStringContainsString('Disabled by policy', $html);
        self::assertStringContainsString('Finding Email', $html);
        self::assertStringContainsString('Handoff Uncertain', $html);
    }

    private function health(Mysql $db, bool $detection, bool $forwarding): Health
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'fixture_' . $table);
        $policy = $this->createStub(Policy::class);
        $policy->method('detect')->willReturn($detection);
        $policy->method('forward')->willReturn($forwarding);

        return new Health(
            $resource,
            $this->createStub(EventRecorder::class),
            $this->createStub(Retention::class),
            $policy
        );
    }

    private function enableSelects(Mysql $db): void
    {
        $quote = new Quote();
        $renderer = new SelectRenderer([
            ['part' => Select::COLUMNS, 'sort' => 200, 'renderer' => new ColumnsRenderer($quote)],
            ['part' => Select::UNION, 'sort' => 300, 'renderer' => new UnionRenderer()],
            ['part' => Select::FROM, 'sort' => 400, 'renderer' => new FromRenderer($quote)],
            ['part' => Select::WHERE, 'sort' => 500, 'renderer' => new WhereRenderer()],
            ['part' => Select::GROUP, 'sort' => 600, 'renderer' => new GroupRenderer($quote)],
        ]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $clause, mixed $value): string =>
                str_replace('?', "'" . implode("', '", (array) $value) . "'", $clause)
        );
    }
}
