<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Model\DataProvider;

use Magento\Framework\Data\Collection\AbstractDb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Grid\Model\DataProvider\GridRequestApplier;

/**
 * The security clamp, in the one place it now lives.
 *
 * These assertions used to be un-writable: the same three guarantees were spread over eight
 * implementations, so a test could only ever pin the one it was pointed at. The point of the
 * consolidation is that this file is now the whole boundary.
 *
 * The paging cases are the ones that matter most. Seven providers wrote the clamp inside
 * `if ($pageSize > 0)`, so every non-positive page size skipped it and left the collection
 * unbounded — a smaller request than a legitimate one, returning the entire table.
 */
class GridRequestApplierTest extends TestCase
{
    private GridRequestApplier $applier;

    protected function setUp(): void
    {
        $this->applier = new GridRequestApplier();
    }

    /** @return AbstractDb&\PHPUnit\Framework\MockObject\MockObject */
    private function collection()
    {
        return $this->createMock(AbstractDb::class);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function pagingProvider(): array
    {
        return [
            'no pageSize at all'   => [[], GridRequestApplier::DEFAULT_PAGE_SIZE],
            'pageSize zero'        => [['pageSize' => 0], GridRequestApplier::DEFAULT_PAGE_SIZE],
            'pageSize negative'    => [['pageSize' => -1], GridRequestApplier::DEFAULT_PAGE_SIZE],
            'pageSize empty'       => [['pageSize' => ''], GridRequestApplier::DEFAULT_PAGE_SIZE],
            'pageSize non-numeric' => [['pageSize' => 'all'], GridRequestApplier::DEFAULT_PAGE_SIZE],
            'pageSize in range'    => [['pageSize' => 50], 50],
            'pageSize at ceiling'  => [['pageSize' => 200], GridRequestApplier::MAX_PAGE_SIZE],
            'pageSize over'        => [['pageSize' => 10000], GridRequestApplier::MAX_PAGE_SIZE],
            'pageSize absurd'      => [['pageSize' => PHP_INT_MAX], GridRequestApplier::MAX_PAGE_SIZE],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('pagingProvider')]
    public function testEveryRequestIsBounded(array $params, int $expected): void
    {
        $collection = $this->collection();
        $collection->expects($this->once())->method('setPageSize')->with($expected);
        $collection->expects($this->once())->method('setCurPage');

        $this->applier->applyPaging($collection, $params);
    }

    public function testExportRaisesTheCeilingButKeepsOne(): void
    {
        $collection = $this->collection();
        $collection->expects($this->once())
            ->method('setPageSize')
            ->with(GridRequestApplier::MAX_EXPORT_PAGE_SIZE);

        $this->applier->applyPaging($collection, ['export' => 1, 'pageSize' => PHP_INT_MAX]);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function pageNumberProvider(): array
    {
        return [
            'missing'  => [null, 1],
            'zero'     => [0, 1],
            'negative' => [-5, 1],
            'normal'   => [3, 3],
        ];
    }

    #[DataProvider('pageNumberProvider')]
    public function testPageNumberIsNeverBelowOne(mixed $page, int $expected): void
    {
        $collection = $this->collection();
        $collection->expects($this->once())->method('setCurPage')->with($expected);

        $this->applier->applyPaging($collection, $page === null ? [] : ['page' => $page]);
    }

    public function testSortOnlyEverUsesADeclaredColumn(): void
    {
        $collection = $this->collection();
        $collection->expects($this->never())->method('setOrder');

        $this->applier->applySorting(
            $collection,
            ['sort' => 'password_hash', 'sortDir' => 'DESC'],
            ['rating_id', 'rating_code']
        );
    }

    public function testSortAcceptsBothAllowlistShapes(): void
    {
        foreach ([['rating_code'], ['rating_code' => ['label' => 'Code']]] as $sortable) {
            $collection = $this->collection();
            $collection->expects($this->once())->method('setOrder')->with('rating_code', 'DESC');

            $this->applier->applySorting($collection, ['sort' => 'rating_code', 'sortDir' => 'desc'], $sortable);
        }
    }

    public function testSortDirectionIsAnEnumNotAPassthrough(): void
    {
        $collection = $this->collection();
        $collection->expects($this->once())->method('setOrder')->with('id', 'ASC');

        $this->applier->applySorting($collection, ['sort' => 'id', 'sortDir' => 'ASC; DROP TABLE'], ['id']);
    }

    public function testFilterOnlyEverUsesADeclaredColumn(): void
    {
        $collection = $this->collection();
        $collection->expects($this->never())->method('addFieldToFilter');

        $this->applier->applyFilters(
            $collection,
            ['filters' => ['password_hash' => 'x', 'is_active' => '']],
            ['rating_code' => ['filter' => 'text']]
        );
    }

    public function testArrayFilterValuesAreSkipped(): void
    {
        $collection = $this->collection();
        $collection->expects($this->never())->method('addFieldToFilter');

        $this->applier->applyFilters(
            $collection,
            ['filters' => ['rating_code' => ['qual'], 'is_active' => ['1']]],
            ['is_active' => ['filter' => 'select'], 'rating_code' => ['filter' => 'text']]
        );

        self::assertSame(
            [],
            $this->applier->declaredFilters(
                ['filters' => ['rating_code' => ['qual']]],
                ['rating_code' => ['filter' => 'text']]
            )
        );
    }

    public function testSelectFiltersCompareExactlyAndTextFiltersContain(): void
    {
        $collection = $this->collection();
        $collection->expects($this->exactly(2))
            ->method('addFieldToFilter')
            ->willReturnCallback(function (string $field, mixed $condition) use (&$seen) {
                $seen[$field] = $condition;
                return null;
            });

        $this->applier->applyFilters(
            $collection,
            ['filters' => ['is_active' => '1', 'rating_code' => 'qual']],
            ['is_active' => ['filter' => 'select'], 'rating_code' => ['filter' => 'text']]
        );

        $this->assertSame('1', $seen['is_active']);
        $this->assertSame(['like' => '%qual%'], $seen['rating_code']);
    }

    public function testAnEmptySearchIsNotASearch(): void
    {
        $collection = $this->collection();
        $collection->expects($this->never())->method('addFieldToFilter');

        $this->applier->applySearch($collection, ['search' => '   '], ['rating_code']);
    }

    public function testSearchIsOneOrGroupAcrossTheGivenFields(): void
    {
        $collection = $this->collection();
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with(
                ['rating_code', 'entity_id'],
                [['like' => '%qual%'], ['like' => '%qual%']]
            );

        $this->applier->applySearch($collection, ['search' => ' qual '], ['rating_code', 'entity_id']);
    }

    /**
     * Guarantee 2 for a provider that keeps its own loop.
     *
     * The EAV providers cannot use `applyFilters()`: they choose between
     * `addAttributeToFilter` and `addFieldToFilter` per field. So they iterate the request
     * themselves, and five of them were iterating it raw. This offers the guard on its own.
     */
    public function testOnlyDeclaredFiltersSurvive(): void
    {
        $declared = $this->applier->declaredFilters(
            ['filters' => ['name' => 'shirt', 'created_at' => '2026-01-01', 'sku' => 'MH01']],
            ['name' => ['filter' => 'text'], 'sku' => ['filter' => 'text']]
        );

        self::assertSame(['name' => 'shirt', 'sku' => 'MH01'], $declared);
    }

    /**
     * A range filter arrives as two keys that are not columns and never will be. Dropping them
     * for not matching a column would silently disable every range filter in the estate.
     */
    public function testRangeBoundsSurviveUnderTheirOwnNames(): void
    {
        $declared = $this->applier->declaredFilters(
            ['filters' => ['price_from' => '10', 'price_to' => '20', 'qty_from' => '5']],
            ['price' => ['filter' => 'range']]
        );

        self::assertSame(['price_from' => '10', 'price_to' => '20'], $declared);
    }

    /**
     * A column key that merely ends in `_from` is a column, not a bound.
     */
    public function testAColumnNamedLikeABoundIsStillAColumn(): void
    {
        $declared = $this->applier->declaredFilters(
            ['filters' => ['valid_from' => '2026-01-01']],
            ['valid_from' => ['filter' => 'date']]
        );

        self::assertSame(['valid_from' => '2026-01-01'], $declared);
    }

    public function testNoFiltersIsNotAnError(): void
    {
        self::assertSame([], $this->applier->declaredFilters([], ['name' => []]));
        self::assertSame([], $this->applier->declaredFilters(['filters' => 'nonsense'], ['name' => []]));
    }
}
