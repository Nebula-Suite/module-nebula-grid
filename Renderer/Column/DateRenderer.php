<?php

declare(strict_types=1);

namespace Nebula\Grid\Renderer\Column;

use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\LayoutInterface;
use Nebula\Component\Model\PhtmlRenderer;

class DateRenderer extends AbstractColumnRenderer
{
    public function __construct(
        Escaper $escaper,
        UrlInterface $urlBuilder,
        LayoutInterface $layout,
        PhtmlRenderer $phtmlRenderer,
        private readonly TimezoneInterface $timezone
    ) {
        parent::__construct($escaper, $urlBuilder, $layout, $phtmlRenderer);
    }

    public function getComponentName(): string
    {
        return 'nebulaColumn_date';
    }

    public function getTemplate(): string
    {
        return 'Nebula_Grid::column/date.phtml';
    }

    protected function toViewData(array $column, string $key, array $item): array
    {
        $raw = $item[$key] ?? null;
        $format = (string) ($column['format'] ?? 'M j, Y');
        $formatted = '';
        $parseFailed = false;

        if ($raw) {
            try {
                $formatted = $this->toDate($raw, $column)->format($format);
            } catch (\Exception) {
                $parseFailed = true;
                $formatted = (string) $raw;
            }
        }

        return [
            'column' => $column,
            'key' => $key,
            'item' => $item,
            'value' => $raw,
            'formatted' => $formatted,
            'parse_failed' => $parseFailed,
        ];
    }

    /**
     * Read the stored value and render it in the store's timezone.
     *
     * Magento stores datetimes in UTC and every admin grid displays them in
     * `general/locale/timezone`, so a grid that formats the stored value as it
     * stands is showing the wrong time to anyone not on UTC. That is what this
     * used to do — on a store set to America/Los_Angeles, a row written at
     * 11:17 UTC read as 11:17 rather than 4:17.
     *
     * Two kinds of value never get converted, because converting them is what
     * would be wrong:
     *
     * - **A value with no time of day.** A `date` column (`catalogrule.from_date`,
     *   `design_change.date_from`, `paypal_settlement_report.report_date`) holds
     *   a calendar date, not an instant. Shifting it by a timezone offset moves
     *   it to the previous day for any store behind UTC, which is a visible
     *   off-by-one on a field the merchant typed themselves. Detected from the
     *   value, so no column has to declare it.
     * - **A column that opts out** with `"timezone": false`. For the awkward
     *   middle case: stored as a datetime, meant as a date.
     *   `salesrule_coupon.expiration_date` is the one in this codebase — it
     *   holds midnight, so converting it would show the day before. Core has
     *   the same escape hatch on its own date column for the same reason.
     *
     * A bare unix timestamp is always an instant, so it always converts. The
     * digit rule is narrow on purpose: five or more, so a four-digit bare year
     * does not jump to 1970.
     *
     * @param array<string, mixed> $column
     * @throws \Exception when the value is neither a timestamp nor a parseable date
     */
    private function toDate(mixed $raw, array $column): \DateTimeImmutable
    {
        $value = (string) $raw;
        $isTimestamp = preg_match('/^\d{5,}$/', $value) === 1;

        // PHP reads a bare "2026" as the time 20:26 today.
        $date = preg_match('/^\d{4}$/', $value) === 1 ? $value . '-01-01' : $value;

        // Parsed as UTC because that is how Magento stores it; a timestamp is
        // already an absolute instant.
        $instant = $isTimestamp
            ? new \DateTimeImmutable('@' . $value)
            : new \DateTimeImmutable($date, new \DateTimeZone('UTC'));

        if (($column['timezone'] ?? true) === false) {
            return $instant;
        }

        if (!$isTimestamp && !$this->carriesTimeOfDay($value)) {
            return $instant;
        }

        return $instant->setTimezone(new \DateTimeZone($this->timezone->getConfigTimezone()));
    }

    /**
     * Whether the stored value says anything about the time of day. `2026-07-29`
     * does not; `2026-07-29 11:17:32` and `2026-07-29T11:17:32Z` do.
     */
    private function carriesTimeOfDay(string $value): bool
    {
        return preg_match('/\d{1,2}:\d{2}/', $value) === 1;
    }
}
