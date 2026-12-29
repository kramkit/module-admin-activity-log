<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Plugin\Capture\DefaultSourceRead;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Inventory\Model\ResourceModel\SourceItem\Collection;
use PHPUnit\Framework\TestCase;

class DefaultSourceReadTest extends TestCase
{
    public function testChangedCollectionAndAdditionalPluginsKeepNativeReadAndCount(): void
    {
        foreach (['preference', 'getData', 'getSize'] as $mode) {
            $subject = $mode === 'preference' ? $this->createStub(Collection::class)
                : (new \ReflectionClass(Collection::class))->newInstanceWithoutConstructor();
            $plugins = $this->createStub(PluginListInterface::class);
            $plugins->method('getNext')->willReturnCallback(
                static function ($class, $method, $code = null) use ($mode): ?array {
                    if ($code === null) {
                        return [DefinitionInterface::LISTENER_AROUND => 'kramkit_activity_default_source_read'];
                    }
                    return $method === $mode ? [DefinitionInterface::LISTENER_AFTER => ['custom']] : null;
                }
            );
            $inventory = $this->createMock(ProductInventory::class);
            $inventory->method('lookupSku')->willReturn('item-42');
            $inventory->expects(self::never())->method('observed');
            $plugin = new DefaultSourceRead($inventory, $this->createStub(ResourceConnection::class), $plugins);
            self::assertSame(['native'], $plugin->aroundGetData($subject, static fn () => ['native']));
            self::assertSame(3, $plugin->aroundGetSize($subject, static fn () => 3));
        }
    }
}
