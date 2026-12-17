<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Model\DataProvider;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Grid\Api\V1\CollectionRegistryInterface;
use Nebula\Grid\Model\DataProvider\CollectionProvider;

/**
 * Pins F3: the generic provider filters/searches/sorts on a column's declared
 * DB expression (`filter_index`/`index`/`sortIndex`) rather than its JSON key,
 * so legacy grids whose column key differs from the DB field produce correct
 * SQL. Resolution happens only after the security guard confirms the key is
 * declared — undeclared keys are still ignored.
 *
 * Preference order:
 *   filter (single/range/search): filter_index ?? index ?? key
 *   sort:                          sortIndex   ?? index ?? key
 */
class CollectionProviderIndexTest extends TestCase
{
    /**
     * Build a provider whose registry resolves a single alias to a mock
     * collection, returning [$provider, $collection] so the test can set
     * per-method expectations on the collection.
     *
     * @return array{0: CollectionProvider, 1: AbstractCollection&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function makeProvider(): array
    {
        $collection = $this->createMock(AbstractCollection::class);
        $collection->method('getItems')->willReturn([]);
        $collection->method('getSize')->willReturn(0);

        $registry = $this->createMock(CollectionRegistryInterface::class);
        $registry->method('resolve')->willReturn('Some\\Collection\\Class');

        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($collection);

        $logger = $this->createMock(LoggerInterface::class);

        return [new CollectionProvider($objectManager, $logger, $registry, $this->createStub(RequestInterface::class), $this->makeTimezone()), $collection];
    }

    /**
     * A DB collection gets `['eq' => v]`, not a bare `v`. The two mean the same
     * thing to AbstractDb, but a collection that *rewrites* a filter has to
     * recognise the shape first — Now Online's turns a `visitor_type` filter
     * into a `customer_id` one only when the condition is an array with `eq`,
     * and a bare value fell through as `customer_id = 'c'` and matched nothing.
     */
    public function testSelectFilterOnADbCollectionUsesTheEqArrayForm(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('visitor_type', ['eq' => 'c']);

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => ['visitor_type' => ['filter' => 'select']],
            ],
            ['filters' => ['visitor_type' => 'c']]
        );
    }

    public function testFilterUsesFilterIndexWhenPresent(): void
    {
        [$provider, $collection] = $this->makeProvider();

        // filter_index wins over index and the key.
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('rt.status_id', ['like' => '%pending%']);

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => [
                    'status' => ['filter' => 'text', 'index' => 'status_id', 'filter_index' => 'rt.status_id'],
                ],
            ],
            ['filters' => ['status' => 'pending']]
        );
    }

    public function testFilterFallsBackToIndexWhenNoFilterIndex(): void
    {
        [$provider, $collection] = $this->makeProvider();

        // `['eq' => v]` on a DB collection — see
        // testSelectFilterOnADbCollectionUsesTheEqArrayForm for why.
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('status_id', ['eq' => 'approved']);

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => ['status' => ['filter' => 'select', 'index' => 'status_id']],
            ],
            ['filters' => ['status' => 'approved']]
        );
    }

    public function testFilterFallsBackToKeyWhenNoIndex(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('name', ['like' => '%abc%']);

        $provider->getData(
            ['collection' => 'x.alias', 'columns' => ['name' => ['filter' => 'text']]],
            ['filters' => ['name' => 'abc']]
        );
    }

    public function testUndeclaredFilterIsStillIgnoredWithIndexResolution(): void
    {
        [$provider, $collection] = $this->makeProvider();

        // Security guard intact: an undeclared key never reaches the collection,
        // and index resolution is never given the chance to expose a column.
        $collection->expects($this->never())->method('addFieldToFilter');

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => ['status' => ['filter' => 'text', 'filter_index' => 'rt.status_id']],
            ],
            ['filters' => ['secret_token' => 'x']]
        );
    }

    public function testRangeFilterHonorsResolvedIndex(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('main_table.created_at', $this->callback(function ($condition): bool {
                return isset($condition['from'], $condition['to'], $condition['date'])
                    && $condition['from'] === '2026-01-01 00:00:00'
                    && $condition['to'] === '2026-01-31 23:59:59'
                    && $condition['date'] === true;
            }));

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => [
                    'created' => ['filter' => 'date', 'filter_index' => 'main_table.created_at'],
                ],
            ],
            ['filters' => ['created_from' => '2026-01-01', 'created_to' => '2026-01-31']]
        );
    }

    public function testSearchHonorsResolvedIndexPerColumn(): void
    {
        [$provider, $collection] = $this->makeProvider();

        // Both searchable columns resolve to their DB expressions; the
        // non-searchable one is omitted entirely.
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with(
                ['rt.title', 'nickname'],
                [['like' => '%foo%'], ['like' => '%foo%']]
            );

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => [
                    'title' => ['filter' => 'text', 'searchable' => true, 'filter_index' => 'rt.title'],
                    'nickname' => ['filter' => 'text', 'searchable' => true, 'index' => 'nickname'],
                    'status' => ['filter' => 'select'],
                ],
            ],
            ['search' => 'foo']
        );
    }

    public function testSortUsesSortIndexWhenPresent(): void
    {
        [$provider, $collection] = $this->makeProvider();

        // sortIndex wins over index and the key.
        $collection->expects($this->once())
            ->method('setOrder')
            ->with('rt.created_at', 'DESC');

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => [
                    'created' => ['filter' => 'date', 'index' => 'created_at', 'sortIndex' => 'rt.created_at'],
                ],
            ],
            ['sort' => 'created', 'sortDir' => 'desc']
        );
    }

    public function testSortFallsBackToIndexWhenNoSortIndex(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->once())
            ->method('setOrder')
            ->with('status_id', 'ASC');

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => ['status' => ['filter' => 'select', 'index' => 'status_id']],
            ],
            ['sort' => 'status', 'sortDir' => 'asc']
        );
    }

    public function testSortFallsBackToKeyWhenNoIndex(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->once())
            ->method('setOrder')
            ->with('name', 'ASC');

        $provider->getData(
            ['collection' => 'x.alias', 'columns' => ['name' => ['filter' => 'text']]],
            ['sort' => 'name', 'sortDir' => 'asc']
        );
    }

    public function testUndeclaredSortIsStillIgnoredWithIndexResolution(): void
    {
        [$provider, $collection] = $this->makeProvider();

        $collection->expects($this->never())->method('setOrder');

        $provider->getData(
            [
                'collection' => 'x.alias',
                'columns' => ['status' => ['filter' => 'text', 'sortIndex' => 'rt.status_id']],
            ],
            ['sort' => 'password_hash', 'sortDir' => 'desc']
        );
    }

    private function makeTimezone(string $storeTimezone = 'UTC'): TimezoneInterface
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return $timezone;
    }
}
