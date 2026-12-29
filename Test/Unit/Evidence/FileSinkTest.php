<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\FileSink;
use KramKit\AdminActivityLog\Model\Evidence\SinkException;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;

class FileSinkTest extends TestCase
{
    private const STREAM = 'abcdef01020304050607080910111213';

    private string $temporary;
    private string $magento;
    private string $sinkPath;

    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir() . '/activity-test-' . bin2hex(random_bytes(8));
        mkdir($this->temporary, 0700);
        $this->magento = $this->temporary . '/magento';
        $this->sinkPath = $this->temporary . '/evidence';
        mkdir($this->magento, 0700);
        mkdir($this->sinkPath, 0700);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->sinkPath), ['.', '..']) as $name) {
            unlink($this->sinkPath . '/' . $name);
        }
        rmdir($this->sinkPath);
        rmdir($this->magento);
        rmdir($this->temporary);
    }

    public function testOfflineRecoveryAndReceiptOrderIndependentOfEventIds(): void
    {
        $sink = new FileSink(new DirectoryList($this->magento));
        try {
            $sink->open($this->sinkPath);
            self::fail('A directory without the mounted sink marker must fail.');
        } catch (SinkException $error) {
            self::assertSame(SinkException::UNAVAILABLE, $error->getMessage());
        }
        $this->mount();
        [$directory, $streamId] = $sink->open($this->sinkPath);
        self::assertSame(self::STREAM, $streamId);
        $first = $sink->write($directory, $streamId, 1, null, ['event_id' => 1002]);
        $second = $sink->write($directory, $streamId, 2, $first['digest'], ['event_id' => 1001]);
        $sink->syncDirectory($directory);
        self::assertSame($first, $sink->read($directory, $streamId, 1, true));
        self::assertSame($second, $sink->read($directory, $streamId, 2, true));

        $firstPath = $this->pathFor(1);
        $secondPath = $this->pathFor(2);
        file_put_contents($firstPath, file_get_contents($secondPath));
        $this->expectExceptionMessage(SinkException::INTEGRITY_ERROR);
        $sink->read($directory, $streamId, 1, true);
    }

    public function testDetectsDeletionOfAnAcknowledgedReceipt(): void
    {
        $this->mount();
        $sink = new FileSink(new DirectoryList($this->magento));
        [$directory, $streamId] = $sink->open($this->sinkPath);
        $sink->write($directory, $streamId, 1, null, ['event_id' => 1]);
        unlink($this->pathFor(1));

        $this->expectExceptionMessage(SinkException::INTEGRITY_ERROR);
        $sink->read($directory, $streamId, 1, true);
    }

    public function testDoesNotReplaceAnExistingReceipt(): void
    {
        $this->mount();
        $sink = new FileSink(new DirectoryList($this->magento));
        [$directory, $streamId] = $sink->open($this->sinkPath);
        $receipt = $sink->write($directory, $streamId, 1, null, ['event_id' => 1]);
        try {
            $sink->write($directory, $streamId, 1, null, ['event_id' => 2]);
            self::fail('An existing receipt must not be replaced.');
        } catch (SinkException $error) {
            self::assertSame(SinkException::UNAVAILABLE, $error->getMessage());
        }
        self::assertSame($receipt, $sink->read($directory, $streamId, 1, true));
        self::assertCount(3, array_diff(scandir($directory), ['.']));
    }

    private function mount(): void
    {
        file_put_contents($this->sinkPath . '/.kramkit-evidence-sink', 'kramkit-admin-activity-evidence-v1 ' . self::STREAM . "\n");
    }

    private function pathFor(int $sequence): string
    {
        return $this->sinkPath . '/' . sprintf('%020d.json', $sequence);
    }
}
