<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Model\DataProvider;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Grid\Api\V1\CollectionRegistryInterface;
use Nebula\Grid\Model\DataProvider\CollectionProvider;

/**
 * Pins `dataSource.config.scope`: a grid bound to one parent record.
 *
 * The important half is the guard. A scoped grid whose request carries no id
 * must render empty, never the whole table — "reviews for product 42" turning
 * into "every review in the store" the moment the id goes missing is the wrong
 * failure direction for a page that is always reached with one.
 */
class CollectionProviderScopeTest extends TestCase
{
    /**
     * @param class-string<AbstractCollection> $collectionClass
     * @return array{0: CollectionProvider, 1: AbstractCollection&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function makeProvider(?string $paramValue, string $collectionClass = AbstractCollection::class): array
    {
        $collection = $this->createMock($collectionClass);
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);

        $registry = $this->createMock(CollectionRegistryInterface::class);
        $registry->method('resolve')->willReturn('Some\\Collection\\Class');

        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($collection);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturn($paramValue);

        return [
            new CollectionProvider(
                $objectManager,
                $this->createStub(LoggerInterface::class),
                $registry,
                $request,
                $this->makeTimezone()
            ),
            $collection,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scopedConfig(): array
    {
        return [
            'collection' => 'x.alias',
            'columns' => [],
            'scope' => ['field' => 'entity_pk_value', 'param' => 'id'],
        ];
    }

    public function testTheScopeFieldIsFilteredByTheRequestParam(): void
    {
        [$provider, $collection] = $this->makeProvider('644');

        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('entity_pk_value', ['eq' => '644']);

        $provider->getData($this->scopedConfig(), []);
    }

    public function testAScopedGridWithNoIdReturnsNothingRatherThanEverything(): void
    {
        [$provider, $collection] = $this->makeProvider(null);

        $collection->expects($this->never())->method('addFieldToFilter');
        $collection->expects($this->never())->method('getItems');

        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($this->scopedConfig(), []));
    }

    public function testAnEmptyStringIdIsTreatedAsMissing(): void
    {
        [$provider, $collection] = $this->makeProvider('');

        $collection->expects($this->never())->method('addFieldToFilter');

        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($this->scopedConfig(), []));
    }

    public function testAnUnscopedGridIsUntouched(): void
    {
        [$provider, $collection] = $this->makeProvider('644');

        // No scope declared: the request param is irrelevant and nothing extra
        // is filtered, so every existing grid keeps behaving as before.
        $collection->expects($this->never())->method('addFieldToFilter');

        $provider->getData(['collection' => 'x.alias', 'columns' => []], []);
    }

    public function testAHalfDeclaredScopeIsIgnoredRatherThanGuessed(): void
    {
        [$provider, $collection] = $this->makeProvider('644');

        $collection->expects($this->never())->method('addFieldToFilter');

        $provider->getData(
            ['collection' => 'x.alias', 'columns' => [], 'scope' => ['param' => 'id']],
            []
        );
    }

    public function testAScopeMethodIsCalledWithTheRequestParam(): void
    {
        [$provider, $collection] = $this->makeProvider('7', CustomerScopedCollection::class);

        $collection->expects($this->once())->method('addCustomerFilter')->with('7');
        $collection->expects($this->never())->method('addFieldToFilter');

        $provider->getData($this->methodScopedConfig(), []);
    }

    public function testAScopeMethodWithNoIdReturnsNothingAndIsNotCalled(): void
    {
        [$provider, $collection] = $this->makeProvider(null, CustomerScopedCollection::class);

        $collection->expects($this->never())->method('addCustomerFilter');
        $collection->expects($this->never())->method('getItems');

        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($this->methodScopedConfig(), []));
    }

    public function testAScopeMethodTheCollectionLacksReturnsNothingRatherThanEverything(): void
    {
        [$provider, $collection] = $this->makeProvider('7');

        $collection->expects($this->never())->method('getItems');

        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($this->methodScopedConfig(), []));
    }

    /**
     * MySQL compares `customer_id = '62abc'` as 62, so a field scope that declares its param
     * numeric renders empty for anything but digits.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonDigitIds')]
    public function testANumericFieldScopeRejectsANonDigitId(string $id): void
    {
        [$provider, $collection] = $this->makeProvider($id);

        $collection->expects($this->never())->method('addFieldToFilter');
        $collection->expects($this->never())->method('getItems');

        $config = $this->scopedConfig();
        $config['scope']['numeric'] = true;
        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($config, []));
    }

    public function testANumericFieldScopeStillFiltersADigitId(): void
    {
        [$provider, $collection] = $this->makeProvider('62');

        $collection->expects($this->once())->method('addFieldToFilter')->with('entity_pk_value', ['eq' => '62']);

        $config = $this->scopedConfig();
        $config['scope']['numeric'] = true;
        $provider->getData($config, []);
    }

    public function testAFieldScopeWithoutTheFlagTakesAnyValue(): void
    {
        [$provider, $collection] = $this->makeProvider('default-store');

        $collection->expects($this->once())->method('addFieldToFilter')->with('entity_pk_value', ['eq' => 'default-store']);

        $provider->getData($this->scopedConfig(), []);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonDigitIds(): array
    {
        return [
            'trailing letters' => ['1abc'],
            'negative' => ['-1'],
            'decimal' => ['1.5'],
            'padded' => [' 1'],
            'list' => ['1,2'],
        ];
    }

    /**
     * A scope method receives the raw request value, and core's filters quote it as a number
     * ("1abc" becomes customer 1). Anything but digits renders empty instead.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonDigitIds')]
    public function testAScopeMethodRejectsANonDigitId(string $id): void
    {
        [$provider, $collection] = $this->makeProvider($id, CustomerScopedCollection::class);

        $collection->expects($this->never())->method('addCustomerFilter');
        $collection->expects($this->never())->method('getItems');

        $this->assertSame(['items' => [], 'totalCount' => 0], $provider->getData($this->methodScopedConfig(), []));
    }

    /**
     * @return array<string, mixed>
     */
    private function methodScopedConfig(): array
    {
        return [
            'collection' => 'x.alias',
            'columns' => [],
            'scope' => ['method' => 'addCustomerFilter', 'param' => 'customer_id'],
        ];
    }

    private function makeTimezone(string $storeTimezone = 'UTC'): TimezoneInterface
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return $timezone;
    }
}

/**
 * A collection that scopes by a method, as core's review and wishlist collections do.
 */
abstract class CustomerScopedCollection extends AbstractCollection
{
    /**
     * @param mixed $customerId
     * @return $this
     */
    public function addCustomerFilter($customerId)
    {
        return $this;
    }
}
