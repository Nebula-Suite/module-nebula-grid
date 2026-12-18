<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Model\Registry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Grid\Model\Registry\SystemViewRegistry;

/**
 * System views are module-shipped and read-only: a malformed entry must vanish,
 * never break the grid page, and an empty registry must change nothing.
 */
class SystemViewRegistryTest extends TestCase
{
    public function testEmptyRegistryReturnsNothing(): void
    {
        $this->assertSame([], (new SystemViewRegistry())->getForGrid('sales_order_grid'));
    }

    public function testUnknownGridReturnsNothing(): void
    {
        $registry = new SystemViewRegistry(['other_grid' => ['a' => ['label' => 'A', 'filters' => ['x' => '1']]]]);

        $this->assertSame([], $registry->getForGrid('sales_order_grid'));
    }

    public function testReturnsViewsInRegistrationOrderWithNormalisedConfig(): void
    {
        $registry = new SystemViewRegistry(['sales_order_grid' => [
            'unpaid' => [
                'label' => 'Unpaid',
                'filters' => ['status' => 'pending'],
                'sort' => ['field' => 'created_at', 'direction' => 'desc'],
            ],
            'all_new' => ['label' => 'New', 'sort' => ['field' => 'entity_id', 'direction' => 'sideways']],
        ]]);

        $this->assertSame([
            [
                'key' => 'unpaid',
                'label' => 'Unpaid',
                'config' => [
                    'filters' => ['status' => 'pending'],
                    'sort' => ['field' => 'created_at', 'direction' => 'desc'],
                ],
            ],
            [
                'key' => 'all_new',
                'label' => 'New',
                'config' => ['sort' => ['field' => 'entity_id', 'direction' => 'asc']],
            ],
        ], $registry->getForGrid('sales_order_grid'));
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('malformedProvider')]
    public function testSkipsMalformedEntries(array $entry): void
    {
        $registry = new SystemViewRegistry(['g' => ['bad' => $entry, 'good' => ['label' => 'Good', 'filters' => ['a' => 1]]]]);

        $this->assertSame(['good'], array_column($registry->getForGrid('g'), 'key'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedProvider(): array
    {
        return [
            'no label' => [['filters' => ['a' => '1']]],
            'blank label' => [['label' => '  ', 'filters' => ['a' => '1']]],
            'no filters or sort' => [['label' => 'X']],
            'only unusable filters' => [['label' => 'X', 'filters' => [0 => '1', 'a' => ['nested']]]],
            'sort without field' => [['label' => 'X', 'sort' => ['direction' => 'asc']]],
        ];
    }
}
