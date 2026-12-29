<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\EventRecorder;
use KramKit\AdminActivityLog\Model\Evidence\CaseExport;
use KramKit\AdminActivityLog\Model\Evidence\Cases;
use KramKit\AdminActivityLog\Model\Evidence\Csv;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class CaseExportTest extends TestCase
{
    public function testExportUsesOnlyAuthorizedColumnsAndTheRequestedScope(): void
    {
        $cases = $this->createMock(Cases::class);
        $recorder = $this->createMock(EventRecorder::class);
        $fields = ['event_id', 'product_sku'];
        $cases->expects(self::once())->method('find')->with(8)->willReturn(['finding_id' => 8]);
        $cases->expects(self::once())->method('events')->with(8, $fields, 'stores/4')
            ->willReturn([['event_id' => 42, 'product_sku' => '=1+1']]);
        $recorder->expects(self::once())->method('record')->with(
            'evidence.case_export', 'success', 12, 'Reviewer', 'evidence_case', '8'
        )->willReturn(99);
        $csv = (new CaseExport($cases, new Csv(), $recorder, $this->authorization()))
            ->generate(8, $fields, 'stores/4', 12, 'Reviewer');
        self::assertSame("event_id,product_sku\r\n42,'=1+1\r\n", $csv);
    }

    public function testForgedPersonalFieldIsDeniedAndAuditedAsAFailedExport(): void
    {
        $cases = $this->createMock(Cases::class);
        $recorder = $this->createMock(EventRecorder::class);
        $cases->expects(self::once())->method('find')->with(8)->willReturn(['finding_id' => 8]);
        $cases->expects(self::never())->method('events');
        $recorder->expects(self::once())->method('record')->with(
            'evidence.case_export', 'failure', 12, 'Reviewer', 'evidence_case', '8'
        )->willReturn(100);

        $this->expectException(LocalizedException::class);
        (new CaseExport($cases, new Csv(), $recorder, $this->authorization()))
            ->generate(8, ['actor_name'], 'any', 12, 'Reviewer');
    }

    public function testMissingExportGrantCannotReadCases(): void
    {
        $cases = $this->createMock(Cases::class);
        $recorder = $this->createMock(EventRecorder::class);
        $cases->expects(self::never())->method('find');
        $recorder->expects(self::never())->method('record');

        $this->expectException(LocalizedException::class);
        (new CaseExport($cases, new Csv(), $recorder, $this->authorization(false)))
            ->generate(8, ['event_id'], 'any', 12, 'Reviewer');
    }

    public function testMissingSuccessAuditBlocksTheDownload(): void
    {
        $cases = $this->createMock(Cases::class);
        $recorder = $this->createMock(EventRecorder::class);
        $cases->expects(self::once())->method('find')->willReturn(['finding_id' => 8]);
        $cases->expects(self::once())->method('events')->willReturn([['event_id' => 42]]);
        $recorder->expects(self::once())->method('record')->willReturn(null);

        $this->expectException(LocalizedException::class);
        (new CaseExport($cases, new Csv(), $recorder, $this->authorization()))
            ->generate(8, ['event_id'], 'any', 12, 'Reviewer');
    }

    private function authorization(bool $export = true): AuthorizationInterface
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => match ($resource) {
                'KramKit_AdminActivityLog::view', 'KramKit_AdminActivityLog::findings' => true,
                'KramKit_AdminActivityLog::export' => $export,
                default => false,
            }
        );
        return $authorization;
    }
}
