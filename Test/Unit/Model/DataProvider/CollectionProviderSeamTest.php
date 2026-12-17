<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Model\DataProvider;

use Magento\Framework\Data\Collection;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Grid\Api\V1\CollectionRegistryInterface;
use Nebula\Grid\Model\DataProvider\CollectionProvider;

/**
 * Pins F4: the `prepareCollection()` override seam.
 *
 * A custom provider extends CollectionProvider and overrides prepareCollection
 * to add joins / store scope / group() that the generic field
 * filter/sort/search cannot express, then delegates request-driven
 * filter/sort/pagination to the parent. This test proves:
 *   - a subclass hook runs exactly once, on the resolved collection;
 *   - after the hook, the parent still applies request filter/sort on declared
 *     columns (so subclasses never reimplement that);
 *   - the base prepareCollection honors the `method` config.
 */
class CollectionProviderSeamTest extends TestCase
{
    /**
     * @return array{0: AbstractCollection&\PHPUnit\Framework\MockObject\MockObject, 1: ObjectManagerInterface, 2: CollectionRegistryInterface, 3: LoggerInterface, 4: RequestInterface}
     */
    private function collaborators(): array
    {
        $collection = $this->createMock(AbstractCollection::class);
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);

        $registry = $this->createMock(CollectionRegistryInterface::class);
        $registry->method('resolve')->willReturn('Some\\Collection\\Class');

        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($collection);

        $logger = $this->createMock(LoggerInterface::class);

        return [$collection, $objectManager, $registry, $logger, $this->createStub(RequestInterface::class)];
    }

    public function testSubclassHookRunsAndParentStillFiltersAndSorts(): void
    {
        [$collection, $objectManager, $registry, $logger, $request] = $this->collaborators();

        // The custom provider's prep runs once and, after it, the parent still
        // applies the request filter and sort on declared columns.
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('name', ['like' => '%abc%']);
        $collection->expects($this->once())
            ->method('setOrder')
            ->with('name', 'ASC');

        $provider = new class ($objectManager, $logger, $registry, $request, $this->makeTimezone()) extends CollectionProvider {
            public int $prepareCalls = 0;
            public ?Collection $seenCollection = null;

            protected function prepareCollection(
                Collection $collection,
                array $config,
                array $params
            ): Collection {
                $this->prepareCalls++;
                $this->seenCollection = $collection;

                // Delegate to keep the base `method` config working.
                return parent::prepareCollection($collection, $config, $params);
            }
        };

        $provider->getData(
            ['collection' => 'x.alias', 'columns' => ['name' => ['filter' => 'text']]],
            ['filters' => ['name' => 'abc'], 'sort' => 'name', 'sortDir' => 'asc']
        );

        $this->assertSame(1, $provider->prepareCalls, 'prepareCollection must run exactly once');
        $this->assertSame($collection, $provider->seenCollection, 'hook receives the resolved collection');
    }

    public function testSubclassCanReplaceTheCollectionAndReturnIsUsed(): void
    {
        [$collection, $objectManager, $registry, $logger, $request] = $this->collaborators();

        // A subclass may return a different (e.g. pre-scoped) collection; the
        // provider must fetch from the returned instance, not the original.
        $prepared = $this->createStub(AbstractCollection::class);
        $prepared->method('getItems')->willReturn([new \Magento\Framework\DataObject(['id' => 7])]);
        $prepared->method('getSize')->willReturn(1);
        // The original must never be queried once the hook swaps it out.
        $collection->expects($this->never())->method('getSize');

        $provider = new class ($objectManager, $logger, $registry, $request, $this->makeTimezone(), $prepared) extends CollectionProvider {
            public function __construct(
                ObjectManagerInterface $objectManager,
                LoggerInterface $logger,
                CollectionRegistryInterface $registry,
                RequestInterface $request,
                TimezoneInterface $timezone,
                private readonly Collection $replacement
            ) {
                parent::__construct($objectManager, $logger, $registry, $request, $timezone);
            }

            protected function prepareCollection(
                Collection $collection,
                array $config,
                array $params
            ): Collection {
                return $this->replacement;
            }
        };

        $result = $provider->getData(['collection' => 'x.alias', 'columns' => []], []);

        $this->assertSame([['id' => 7]], $result['items']);
        $this->assertSame(1, $result['totalCount']);
    }

    public function testBasePrepareCollectionHonorsMethodConfig(): void
    {
        [$collection, $objectManager, $registry, $logger, $request] = $this->collaborators();

        // `clear` exists on AbstractCollection; the base invokes the configured
        // argument-less method after creation.
        $collection->expects($this->once())->method('clear');

        $provider = new CollectionProvider($objectManager, $logger, $registry, $this->createStub(RequestInterface::class), $this->makeTimezone());

        $provider->getData(['collection' => 'x.alias', 'method' => 'clear', 'columns' => []], []);
    }

    public function testBaseIgnoresMethodThatDoesNotExist(): void
    {
        [$collection, $objectManager, $registry, $logger, $request] = $this->collaborators();

        // A misconfigured `method` must not fatally call an undefined method.
        // No assertion beyond "getData returns without throwing" is needed;
        // method_exists guards the call.
        $provider = new CollectionProvider($objectManager, $logger, $registry, $this->createStub(RequestInterface::class), $this->makeTimezone());

        $result = $provider->getData(
            ['collection' => 'x.alias', 'method' => 'nonexistentPrepMethod', 'columns' => []],
            []
        );

        $this->assertSame(['items' => [], 'totalCount' => 0], $result);
    }

    public function testAcceptsEavCollection(): void
    {
        // EAV collections (catalog product, review product) extend the shared
        // Collection base but NOT the plain Db AbstractCollection. The provider
        // must accept them so EAV-backed grids work through the generic
        // pipeline rather than being rejected as "non-collection class".
        $eav = $this->createStub(\Magento\Eav\Model\Entity\Collection\AbstractCollection::class);
        $eav->method('getItems')->willReturn([new \Magento\Framework\DataObject(['id' => 42])]);
        $eav->method('getSize')->willReturn(1);

        $registry = $this->createStub(CollectionRegistryInterface::class);
        $registry->method('resolve')->willReturn('Some\\Eav\\Collection');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($eav);

        $logger = $this->createMock(LoggerInterface::class);
        // Must not be rejected as a non-collection.
        $logger->expects($this->never())->method('warning');

        $provider = new CollectionProvider($objectManager, $logger, $registry, $this->createStub(RequestInterface::class), $this->makeTimezone());
        $result = $provider->getData(['collection' => 'eav.alias', 'columns' => []], []);

        $this->assertSame([['id' => 42]], $result['items']);
        $this->assertSame(1, $result['totalCount']);
    }

    public function testAcceptsBaseDataCollection(): void
    {
        // In-memory list collections (Cache Management, Index Management) extend
        // Data\Collection directly, not AbstractDb. The provider must accept
        // them so service-list grids work through the generic pipeline.
        $list = $this->createStub(Collection::class);
        $list->method('getItems')->willReturn([new \Magento\Framework\DataObject(['id' => 'config'])]);
        $list->method('getSize')->willReturn(1);

        $registry = $this->createStub(CollectionRegistryInterface::class);
        $registry->method('resolve')->willReturn('Some\\Data\\Collection');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($list);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $provider = new CollectionProvider($objectManager, $logger, $registry, $this->createStub(RequestInterface::class), $this->makeTimezone());
        $result = $provider->getData(['collection' => 'list.alias', 'columns' => []], []);

        $this->assertSame([['id' => 'config']], $result['items']);
        $this->assertSame(1, $result['totalCount']);
    }

    public function testFailingCollectionIsLoggedAndFlaggedAsAnError(): void
    {
        [$collection, $objectManager, $registry, $logger, $request] = $this->collaborators();
        $failing = $this->createStub(AbstractCollection::class);
        $failing->method('getItems')->willThrowException(new \RuntimeException('Item 1 already exists'));
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($failing);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Item 1 already exists'));

        $provider = new CollectionProvider($objectManager, $logger, $registry, $request, $this->makeTimezone());

        $result = $provider->getData(['collection' => 'x.alias', 'columns' => []], []);

        $this->assertSame([], $result['items']);
        $this->assertSame(0, $result['totalCount']);
        $this->assertTrue($result['error']);
    }

    public function testSuccessfulFetchCarriesNoErrorFlag(): void
    {
        [, $objectManager, $registry, $logger, $request] = $this->collaborators();
        $provider = new CollectionProvider($objectManager, $logger, $registry, $request, $this->makeTimezone());

        $result = $provider->getData(['collection' => 'x.alias', 'columns' => []], []);

        $this->assertArrayNotHasKey('error', $result);
    }

    private function makeTimezone(string $storeTimezone = 'UTC'): TimezoneInterface
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return $timezone;
    }
}
