<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Investigation;

use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\Csv;
use KramKit\AdminActivityLog\Model\Investigation\JournalExport;
use KramKit\AdminActivityLog\Model\Investigation\JournalExportQuery;
use KramKit\AdminActivityLog\Ui\Component\Listing\EventCollection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class JournalExportTest extends TestCase
{
    public function testAuthorizedProjectionAndSuccessReceipt(): void
    {
        $query = $this->createMock(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $columns = EventCollection::fieldsFor(false);
        $payload = '{"filters":{"product_sku":"=1+1"}}';
        $query->expects(self::once())->method('read')->with($payload, $columns, JournalExport::MAX_ROWS + 1)
            ->willReturn([['product_sku'], [[
                'event_id' => '42',
                'product_sku' => '=1+1',
                'actor_name' => 'Private Username',
                'initiator' => 'Private Initiator',
                'changes' => 'Private Field Value',
                'network_address' => '192.0.2.24',
            ]]]);
        $recorder->expects(self::once())->method('record')->with(
            'evidence.journal_export',
            'success',
            12,
            'Reviewer',
            'journal',
            null,
            self::callback(static fn (array $changes): bool => array_map(
                static fn (array $change): string => $change['after'],
                $changes
            ) === ['filter_fields' => 'product_sku', 'row_count' => '1', 'includes_personal_columns' => '0'])
        )->willReturn(98);
        $csv = (new JournalExport($query, new Csv(), $recorder, $this->authorization()))
            ->generate($payload, 12, 'Reviewer');

        self::assertStringStartsWith(implode(',', $columns) . "\r\n42,", $csv);
        self::assertStringContainsString("'=1+1", $csv);
        self::assertStringNotContainsString('Private', $csv);
        self::assertStringNotContainsString('192.0.2.24', $csv);
    }

    public function testPersonalColumnsAndExactlyTheLimitArePermitted(): void
    {
        $query = $this->createMock(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $columns = EventCollection::fieldsFor(true);
        $query->expects(self::once())->method('read')->with('{}', $columns, JournalExport::MAX_ROWS + 1)->willReturn([
            ['entity_type'],
            array_fill(0, JournalExport::MAX_ROWS, ['actor_name' => 'Reviewer', 'initiator' => 'Reviewed task']),
        ]);
        $recorder->expects(self::once())->method('record')->willReturn(98);
        $csv = (new JournalExport($query, new Csv(), $recorder, $this->authorization(personal: true)))
            ->generate('{}', 12, 'Reviewer');

        self::assertStringStartsWith(implode(',', $columns) . "\r\n", $csv);
        self::assertSame(JournalExport::MAX_ROWS, substr_count($csv, 'Reviewed task'));
    }

    public function testExportWithoutJournalGrantCannotRead(): void
    {
        $query = $this->createMock(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $query->expects(self::never())->method('read');
        $recorder->expects(self::never())->method('record');
        $this->expectException(LocalizedException::class);
        (new JournalExport($query, new Csv(), $recorder, $this->authorization(view: false)))
            ->generate('{}', 12, 'Reviewer');
    }

    public function testJournalWithoutExportGrantCannotRead(): void
    {
        $query = $this->createMock(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $query->expects(self::never())->method('read');
        $recorder->expects(self::never())->method('record');
        $this->expectException(LocalizedException::class);
        (new JournalExport($query, new Csv(), $recorder, $this->authorization(export: false)))
            ->generate('{}', 12, 'Reviewer');
    }

    public function testOversizeDownloadIsRejectedWithoutRecordingSuccess(): void
    {
        $query = $this->createStub(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $query->method('read')->willReturn([['entity_type'], array_fill(0, JournalExport::MAX_ROWS + 1, [])]);
        $recorder->expects(self::never())->method('record');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Refine the journal filters');
        (new JournalExport($query, new Csv(), $recorder, $this->authorization()))
            ->generate('{}', 12, 'Reviewer');
    }

    public function testEmptyResultIsRejectedWithoutRecordingSuccess(): void
    {
        $query = $this->createStub(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $query->method('read')->willReturn([['entity_type'], []]);
        $recorder->expects(self::never())->method('record');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('No journal entries match');
        (new JournalExport($query, new Csv(), $recorder, $this->authorization()))
            ->generate('{}', 12, 'Reviewer');
    }

    public function testMissingAuditReceiptBlocksTheDownload(): void
    {
        $query = $this->createStub(JournalExportQuery::class);
        $recorder = $this->createMock(EventRecorder::class);
        $query->method('read')->willReturn([['entity_type'], [['event_id' => 42]]]);
        $recorder->expects(self::once())->method('record')->willReturn(null);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('could not be journaled');
        (new JournalExport($query, new Csv(), $recorder, $this->authorization()))
            ->generate('{}', 12, 'Reviewer');
    }

    private function authorization(bool $view = true, bool $export = true, bool $personal = false): AuthorizationInterface
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => match ($resource) {
                'KramKit_AdminActivityLog::view' => $view,
                JournalExport::RESOURCE => $export,
                'KramKit_AdminActivityLog::personal' => $personal,
                default => false,
            }
        );
        return $authorization;
    }
}
