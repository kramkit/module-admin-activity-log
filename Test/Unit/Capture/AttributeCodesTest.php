<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Plugin\Capture\AttributeCodes;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Eav\Model\AttributeRepository;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Collection;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ConfigInterface;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use PHPUnit\Framework\TestCase;

class AttributeCodesTest extends TestCase
{
    public function testUnknownExtensionsAndObserversPreserveNativeIterationAndCount(): void
    {
        foreach (['repository', 'count', 'getIterator', 'load', 'observer', 'outside', 'preferences', 'queued'] as $mode) {
            $inventory = $this->createStub(ProductInventory::class);
            $inventory->method('activeAttributeSet')->willReturn($mode === 'outside' ? null : 4);
            $plugins = $this->createStub(PluginListInterface::class);
            $plugins->method('getNext')->willReturnCallback(
                static function ($class, $method, $after = null) use ($mode): ?array {
                    if ($method === $mode || ($method === 'getList' && $mode === 'repository')) {
                        return [DefinitionInterface::LISTENER_AFTER => ['store']];
                    }
                    if ($after !== null || !in_array($method, ['getList', 'getIterator', 'count'], true)) {
                        return null;
                    }
                    return [DefinitionInterface::LISTENER_AROUND => 'kramkit_activity_attribute_codes'];
                }
            );
            $events = $this->createStub(ConfigInterface::class);
            $events->method('getObservers')->willReturn($mode === 'observer' ? ['listener'] : []);
            $config = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
            $plugin = new AttributeCodes(
                $inventory,
                $this->createStub(ResourceConnection::class),
                $config,
                $plugins,
                $events
            );
            $repository = (new \ReflectionClass(AttributeRepository::class))->newInstanceWithoutConstructor();
            $collection = $mode === 'preferences' ? $this->createStub(Collection::class)
                : (new \ReflectionClass(Collection::class))->newInstanceWithoutConstructor();
            if ($mode === 'queued') {
                $collection->addFilter('attribute_id', 97, 'eq');
                self::assertCount(1, $collection->getFilter([]));
            }
            $proceed = static function () use ($plugin, $collection): int {
                self::assertSame(['original'], $plugin->aroundGetIterator($collection, static fn () => ['original']));
                return $plugin->aroundCount($collection, static fn () => 13);
            };
            self::assertSame(13, $plugin->aroundGetList(
                $repository,
                $proceed,
                'catalog_product',
                $this->createStub(SearchCriteriaInterface::class)
            ));
        }
    }
}
