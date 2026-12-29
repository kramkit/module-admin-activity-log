<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Api\CaptureAdapterInterface;
use KramKit\AdminActivityLog\Model\Capture\AdapterJournal;
use KramKit\AdminActivityLog\Model\Capture\ChangeWriter;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\EventRecorder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class AdapterJournalTest extends TestCase
{
    public function testTypedFieldRecordedWithPhysicalScope(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::once())->method('write')->with('ext_demo', '21', [
            'stores/2' => ['enabled' => '0'],
        ], [
            'stores/2' => ['enabled' => '1'],
        ]);

        $this->journal($writer, $this->createStub(EventRecorder::class))->record(
            $this->adapter(),
            21,
            ['stores/2' => ['enabled' => false]],
            ['stores/2' => ['enabled' => true]]
        );
    }

    public function testArbitraryValueIsExcluded(): void
    {
        $writer = $this->createMock(ChangeWriter::class);
        $writer->expects(self::never())->method('write');
        $recorder = $this->createMock(EventRecorder::class);
        $recorder->expects(self::once())->method('reportFailure')->with(
            self::callback(static fn (\Throwable $error) => !str_contains($error->getMessage(), 'PRIVATE_CANARY'))
        );
        $this->journal($writer, $recorder)->record($this->adapter(), 21, [], ['default/0' => ['enabled' => 'PRIVATE_CANARY']]);
    }

    private function journal(ChangeWriter $writer, EventRecorder $recorder): AdapterJournal
    {
        $context = $this->createStub(Context::class);
        $context->method('canCapture')->willReturn(true);
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('getTransactionLevel')->willReturn(1);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        return new AdapterJournal($context, $resource, $writer, $recorder);
    }

    private function adapter(): CaptureAdapterInterface
    {
        $adapter = $this->createStub(CaptureAdapterInterface::class);
        $adapter->method('entityType')->willReturn('ext_demo');
        $adapter->method('fields')->willReturn(['enabled' => 'boolean']);
        return $adapter;
    }
}
