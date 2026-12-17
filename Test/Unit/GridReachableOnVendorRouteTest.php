<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A converted screen has to keep the route it replaced.
 *
 * Fifty-six of the estate's fifty-seven grid conversions overrode the vendor layout handle in
 * place, so the vendor route kept working and simply started rendering a Nebula grid. A
 * conversion done the other way — a new Nebula route, the vendor handle left alone — leaves the
 * old screen alive on a URL nobody thinks about again. #106 is what that costs: `Widget\Grid`
 * still rendering on `admin/notification/index` a month after the replacement shipped, with a
 * massaction Submit whose handler Nebula strips, reachable from Nebula's own header bell.
 *
 * The rule is derived rather than declared: every `grid_id` a layout handle serves must also be
 * served from a handle whose route is not one of ours. Nothing here reads `vendor/`, which
 * matters — CI has no Magento tree, so a check that needed one would only ever run on a laptop.
 *
 * What this does NOT prove: that the vendor route's own legacy grid is actually suppressed. That
 * is `admin-legacy-grid-sweep.spec.ts`, which loads the pages and looks.
 */
class GridReachableOnVendorRouteTest extends TestCase
{
    /**
     * Grids that are knowingly served only from a Nebula route, and why.
     *
     * Empty, and that is the state to keep it in. An entry is a promise that someone looked, not
     * a way to make the test quiet: delete it when the vendor handle is overridden, or, for a
     * screen Nebula invented outright, when it is clear there was never a vendor route to keep.
     * `testNothingIsExcludedThatNoLongerNeedsToBe` is what makes deleting it unavoidable.
     *
     * @var array<string, string>
     */
    private const AWAITING = [
        // Not a conversion. Magento has no landing page entity, so there is no vendor screen this
        // replaced and no vendor route to keep alive; `nebula_landing_page_index` is the only route
        // this grid has ever had. Checked against the rest of the estate on 2026-09-05: every other
        // grid here converts a vendor screen and is served from that screen's handle, and
        // `variable_listing` shows the shape a real conversion takes, serving both
        // `adminhtml_system_variable_index` and `nebulasystem_variable_index`.
        'nebula_landing_page_listing' => 'Nebula-invented entity; no vendor screen ever existed.',
        // Same shape: Magento has no product label entity, so `nebula_product_label_index` is the
        // only route this grid has ever had.
        'nebula_product_label_listing' => 'Nebula-invented entity; no vendor screen ever existed.',
    ];

    public function testEveryGridIsReachableOnAVendorRoute(): void
    {
        $ours = $this->ourFrontNames();
        $stranded = [];

        foreach ($this->gridsByHandle() as $gridId => $handles) {
            if (isset(self::AWAITING[$gridId])) {
                continue;
            }
            foreach ($handles as $handle) {
                if (!in_array($this->routeOf($handle), $ours, true)) {
                    continue 2;
                }
            }
            $stranded[] = $gridId . '  served only from ' . implode(', ', $handles);
        }

        $this->assertSame(
            [],
            $stranded,
            "A grid reachable only from a Nebula route means the vendor route it replaced is "
            . "still rendering whatever it rendered before. Override the vendor handle too, the "
            . "way `adminhtml_notification_index` does:\n  " . implode("\n  ", $stranded)
        );
    }

    /**
     * The AWAITING list is a to-do, so an entry that no longer applies has to go.
     *
     * Without this the list is write-only: the day someone overrides the vendor handle, the
     * exclusion keeps the grid out of the check for good and the next regression on that same
     * screen passes silently.
     */
    public function testNothingIsExcludedThatNoLongerNeedsToBe(): void
    {
        $ours = $this->ourFrontNames();
        $grids = $this->gridsByHandle();
        $stale = [];

        foreach (array_keys(self::AWAITING) as $gridId) {
            $handles = $grids[$gridId] ?? [];

            if ($handles === []) {
                $stale[] = $gridId . ' is excluded but no layout serves it at all';
                continue;
            }
            foreach ($handles as $handle) {
                if (!in_array($this->routeOf($handle), $ours, true)) {
                    $stale[] = $gridId . ' is excluded but ' . $handle . ' is a vendor route';
                    continue 2;
                }
            }
        }

        $this->assertSame([], $stale, "Delete these from AWAITING:\n  " . implode("\n  ", $stale));
    }

    /**
     * `nebulasystem_variable_index` is the `nebulasystem` route; `adminhtml_notification_index`
     * is `adminhtml`. Only the first segment is needed, because that is the part that says whose
     * route it is.
     *
     * @param string $handle
     * @return string
     */
    private function routeOf(string $handle): string
    {
        return explode('_', $handle)[0];
    }

    /**
     * The admin front names this estate declares, read from its own `routes.xml` rather than
     * listed here, so a new module's route is covered the day it exists.
     *
     * @return array<int, string>
     */
    private function ourFrontNames(): array
    {
        $names = [];

        foreach ($this->filesUnder('/etc/adminhtml/routes.xml') as $file) {
            preg_match_all('/frontName="([^"]+)"/', (string) file_get_contents($file), $m);
            $names = array_merge($names, $m[1]);
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<string, array<int, string>> handles that serve each grid id
     */
    private function gridsByHandle(): array
    {
        $grids = [];

        foreach ($this->filesUnder('.xml', '/view/adminhtml/layout/') as $file) {
            preg_match_all('/name="grid_id"[^>]*>([^<]+)</', (string) file_get_contents($file), $m);

            foreach ($m[1] as $gridId) {
                $grids[trim($gridId)][] = basename($file, '.xml');
            }
        }

        return $grids;
    }

    /**
     * @param string $suffix
     * @param string $within
     * @return array<int, string>
     */
    private function filesUnder(string $suffix, string $within = ''): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();

            if (
                $item->isFile()
                && !str_contains($path, '/Test/')
                && str_ends_with($path, $suffix)
                && ($within === '' || str_contains($path, $within))
            ) {
                $files[] = $path;
            }
        }

        return $files;
    }
}
