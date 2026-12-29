<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Capture;

use KramKit\AdminActivityLog\Plugin\Capture\EmptyProductLinks;
use KramKit\AdminActivityLog\Plugin\Capture\ProductInventory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Link;
use Magento\Catalog\Model\ProductLink\CollectionProvider\LinkedMapProvider;
use Magento\Catalog\Model\ResourceModel\Product\Link\Product\Collection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Event\ConfigInterface as Events;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmptyProductLinksTest extends TestCase
{
    public static function fallbacks(): iterable
    {
        foreach (['untracked', 'partial', 'multiple', 'different_id', 'preference', 'provider_plugin',
            'collection_plugin', 'observer', 'staging', 'cached'] as $case
        ) {
            yield $case => [$case];
        }
    }

    #[DataProvider('fallbacks')]
    public function testNativeMapAndArgumentsArePreserved(string $case): void
    {
        $reflect = static fn (string $class) => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $provider = $reflect(LinkedMapProvider::class);
        $product = $reflect(Product::class);
        $products = [$product];
        $types = ['related' => 1, 'crosssell' => 5, 'upsell' => 4];
        if ($case === 'partial') {
            unset($types['upsell']);
        } elseif ($case === 'multiple') {
            $products[] = $reflect(Product::class);
        } elseif ($case === 'different_id') {
            $types['related'] = 9;
        } elseif ($case === 'cached') {
            $product->setData('related_products', []);
        }

        $inventory = $this->createStub(ProductInventory::class);
        $inventory->method('tracks')->willReturn($case !== 'untracked');
        $events = $this->createStub(Events::class);
        $events->method('getObservers')->willReturn($case === 'observer' ? ['custom' => []] : []);
        $config = $this->createStub(ConfigInterface::class);
        $config->method('getPreference')->willReturnCallback(
            static fn ($type) => $type === Collection::class && $case === 'preference' ? 'CustomCollection' : $type
        );
        $metadata = $this->createStub(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn($case === 'staging' ? 'row_id' : 'entity_id');
        $pool = $this->createStub(MetadataPool::class);
        $pool->method('getMetadata')->willReturn($metadata);
        $plugins = $this->createStub(PluginListInterface::class);
        $plugins->method('getNext')->willReturnCallback(
            static function ($type, $method, $code = null) use ($case): ?array {
                if ($method === 'fetchMap' && $code === null) {
                    return [DefinitionInterface::LISTENER_AROUND => 'kramkit_activity_empty_links'];
                }
                if (($method === 'fetchMap' && $case === 'provider_plugin')
                    || ($method === 'getItems' && $case === 'collection_plugin')
                ) {
                    return [DefinitionInterface::LISTENER_AFTER => ['custom']];
                }
                return null;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $plugin = new EmptyProductLinks(
            $inventory,
            $resource,
            $pool,
            $config,
            $plugins,
            $events,
            $reflect(Link::class)
        );
        self::assertSame([$products, $types], $plugin->aroundFetchMap(
            $provider,
            static fn (...$args) => $args,
            $products,
            $types
        ));
    }
}
