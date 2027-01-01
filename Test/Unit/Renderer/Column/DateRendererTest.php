<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Renderer\Column;

use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Model\PhtmlRenderer;
use Nebula\Grid\Renderer\Column\DateRenderer;

class DateRendererTest extends TestCase
{
    public function testGetComponentName(): void
    {
        $renderer = $this->makeRenderer();

        $this->assertSame('nebulaColumn_date', $renderer->getComponentName());
    }

    public function testToViewDataFormatsIsoDate(): void
    {
        $renderer = $this->makeRenderer();
        $result = $this->invokeToViewData($renderer, [], 'created_at', ['created_at' => '2025-06-15']);

        $this->assertSame('Jun 15, 2025', $result['formatted']);
        $this->assertFalse($result['parse_failed']);
    }

    public function testToViewDataHonorsCustomFormat(): void
    {
        $renderer = $this->makeRenderer();
        $result = $this->invokeToViewData(
            $renderer,
            ['format' => 'Y-m'],
            'created_at',
            ['created_at' => '2025-06-15']
        );

        $this->assertSame('2025-06', $result['formatted']);
    }

    public function testToViewDataFlagsUnparseableValue(): void
    {
        $renderer = $this->makeRenderer();
        $result = $this->invokeToViewData($renderer, [], 'created_at', ['created_at' => 'garbage']);

        $this->assertTrue($result['parse_failed']);
        $this->assertSame('garbage', $result['formatted']);
    }

    /**
     * A DB column hands over a datetime string, but a filesystem-backed
     * collection hands over a unix timestamp — `Backup\Model\Fs\Collection` is
     * the first of those. `DateTimeImmutable('1750000000')` throws, so without
     * this the Backups grid showed a raw integer in its Time column.
     */
    public function testToViewDataReadsAUnixTimestamp(): void
    {
        $renderer = $this->makeRenderer('UTC');
        $expected = (new \DateTimeImmutable('@1750000000'))->format('M j, Y');

        $result = $this->invokeToViewData($renderer, [], 'time', ['time' => 1750000000]);

        $this->assertSame($expected, $result['formatted']);
        $this->assertFalse($result['parse_failed']);
    }

    public function testToViewDataReadsATimestampGivenAsAString(): void
    {
        $renderer = $this->makeRenderer('UTC');
        $expected = (new \DateTimeImmutable('@1750000000'))->format('M j, Y');

        $result = $this->invokeToViewData($renderer, [], 'time', ['time' => '1750000000']);

        $this->assertSame($expected, $result['formatted']);
    }

    /**
     * `DateTimeImmutable('2026')` is 20:26 today, not the year 2026, and reading
     * it as a timestamp would move it to January 1970.
     */
    #[DataProvider('bareYears')]
    public function testToViewDataTreatsAFourDigitValueAsAYear(string $year, string $storeTimezone): void
    {
        $renderer = $this->makeRenderer($storeTimezone);

        $result = $this->invokeToViewData($renderer, ['format' => 'Y-m-d'], 'created_at', ['created_at' => $year]);

        $this->assertSame($year . '-01-01', $result['formatted']);
        $this->assertFalse($result['parse_failed']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bareYears(): iterable
    {
        foreach (['1975', '1999', '2026', '2031'] as $year) {
            foreach (['UTC', 'America/Los_Angeles', 'Pacific/Kiritimati'] as $zone) {
                yield $year . ' in ' . $zone => [$year, $zone];
            }
        }
    }

    /**
     * Magento stores datetimes in UTC and every core grid shows them in
     * `general/locale/timezone`. A store 7 hours behind UTC must see the local
     * clock time, not the stored one.
     */
    public function testToViewDataShowsADatetimeInTheStoreTimezone(): void
    {
        $renderer = $this->makeRenderer('America/Los_Angeles');

        $result = $this->invokeToViewData(
            $renderer,
            ['format' => 'M j, Y H:i:s'],
            'created_at',
            ['created_at' => '2026-07-31 11:17:32']
        );

        $this->assertSame('Jul 31, 2026 04:17:32', $result['formatted']);
    }

    public function testToViewDataConvertsATimestampToo(): void
    {
        $renderer = $this->makeRenderer('America/Los_Angeles');
        $expected = (new \DateTimeImmutable('@1750000000'))
            ->setTimezone(new \DateTimeZone('America/Los_Angeles'))
            ->format('M j, Y H:i');

        $result = $this->invokeToViewData($renderer, ['format' => 'M j, Y H:i'], 'time', ['time' => 1750000000]);

        $this->assertSame($expected, $result['formatted']);
    }

    /**
     * The off-by-one this guards against: a `date` column holds a calendar date
     * the merchant typed, not an instant. Converting it would move it to the
     * previous day for any store behind UTC — visibly wrong on a sales rule's
     * From date.
     */
    public function testToViewDataNeverShiftsAValueThatHasNoTimeOfDay(): void
    {
        $renderer = $this->makeRenderer('America/Los_Angeles');

        $result = $this->invokeToViewData($renderer, [], 'from_date', ['from_date' => '2026-07-31']);

        $this->assertSame('Jul 31, 2026', $result['formatted']);
    }

    /**
     * The awkward middle case: stored as a datetime, meant as a date. A coupon
     * expiry sits at midnight, so converting it would show the day before.
     */
    public function testToViewDataHonoursTheTimezoneOptOut(): void
    {
        $renderer = $this->makeRenderer('America/Los_Angeles');

        $result = $this->invokeToViewData(
            $renderer,
            ['timezone' => false],
            'expiration_date',
            ['expiration_date' => '2026-12-31 00:00:00']
        );

        $this->assertSame('Dec 31, 2026', $result['formatted']);
    }

    public function testToViewDataLeavesFormattedEmptyWhenValueMissing(): void
    {
        $renderer = $this->makeRenderer();
        $result = $this->invokeToViewData($renderer, [], 'created_at', []);

        $this->assertSame('', $result['formatted']);
        $this->assertNull($result['value']);
    }

    private function makeRenderer(string $storeTimezone = 'UTC'): DateRenderer
    {
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return new DateRenderer(
            $this->createStub(Escaper::class),
            $this->createStub(UrlInterface::class),
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $timezone
        );
    }

    /**
     * @param array<string, mixed> $column
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function invokeToViewData(DateRenderer $renderer, array $column, string $key, array $item): array
    {
        $reflection = new \ReflectionMethod($renderer, 'toViewData');

        /** @var array<string, mixed> $data */
        $data = $reflection->invoke($renderer, $column, $key, $item);

        return $data;
    }
}
