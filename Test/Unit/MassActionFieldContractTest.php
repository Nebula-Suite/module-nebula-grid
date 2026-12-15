<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every mass action posts the field name its own controller reads.
 *
 * `grid/toolbar.phtml` falls back to `ids` when a definition declares no `field`, and the
 * definition is the only place the two ends meet: the grid builds `<field>[]` inputs, the
 * controller asks for one `getParam()`. Disagree and the POST still succeeds, the controller
 * finds nothing, and the admin is told to select something they did select. Nothing throws and
 * no gate can see it — Notifications shipped that way and it took a captured payload to find
 * (#106).
 *
 * Only controllers this estate owns are checked. A definition pointing at a core controller
 * (`review/product/massDelete` wants `reviews`, `adminhtml/cache/massEnable` wants `types`) is
 * declaring a foreign contract, which is exactly what `field` is for and not ours to hold.
 */
class MassActionFieldContractTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function ownedMassActions(): array
    {
        $root = dirname(__DIR__, 4);
        $cases = [];

        foreach (self::jsonFiles($root . '/src') as $file) {
            $definition = json_decode((string) file_get_contents($file), true);
            if (!is_array($definition)) {
                continue;
            }

            $settings = $definition['settings'] ?? null;
            $massActions = is_array($settings) ? ($settings['massActions'] ?? []) : [];
            if (!is_array($massActions)) {
                continue;
            }

            foreach ($massActions as $action) {
                $url = (string) ($action['url'] ?? '');
                $class = self::resolveOwnedController($root, $url);
                if ($class === null) {
                    continue;
                }
                $cases[$url] = [$url, (string) ($action['field'] ?? 'ids'), $class];
            }
        }

        return $cases;
    }

    /**
     * @param string $url
     * @param string $field
     * @param string $controllerFile
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ownedMassActions')]
    public function testTheControllerReadsTheFieldTheGridPosts(
        string $url,
        string $field,
        string $controllerFile
    ): void {
        $source = self::sourceWithAncestors($controllerFile);

        $this->assertMatchesRegularExpression(
            "/getParam\\(\\s*'" . preg_quote($field, '/') . "'/",
            $source,
            $url . ' posts ' . $field . '[] and ' . basename($controllerFile)
                . ' does not read it, so the mass action is inert.'
        );
    }

    /**
     * A controller's own source plus every ancestor of it this estate owns.
     *
     * Reading the leaf alone answered the wrong question. A family of mass actions that share one
     * abstract parent — enable, disable, duplicate, delete, each a subclass whose whole body is
     * "what to do to one row" — reads the request exactly once, in the parent. Grepping only the
     * subclass reported four inert controllers that were all correct, which is the failure mode
     * this test exists to prevent, pointed the other way.
     *
     * Ancestors are resolved by file name, next to the child first. That is the same resolution
     * the URL half of this test already uses, and it does not need a class map or an autoloader.
     *
     * @param string $file
     * @return string
     */
    private static function sourceWithAncestors(string $file): string
    {
        $source = '';
        $seen = [];

        while ($file !== '' && !isset($seen[$file]) && is_file($file)) {
            $seen[$file] = true;
            $own = (string) file_get_contents($file);
            $source .= $own;

            if (preg_match('/\\bclass\\s+\\w+\\s+extends\\s+\\\\?([\\w\\\\]+)/', $own, $m) !== 1) {
                break;
            }

            $parts = explode('\\', $m[1]);
            $parent = end($parts) . '.php';
            $sibling = dirname($file) . '/' . $parent;

            if (is_file($sibling)) {
                $file = $sibling;
                continue;
            }

            $file = '';
            foreach (self::controllerFiles(dirname(__DIR__, 4) . '/src') as $candidate) {
                if (basename($candidate) === $parent) {
                    $file = $candidate;
                    break;
                }
            }
        }

        return $source;
    }

    /**
     * The controller file behind a `front/controller/action` path, when this estate owns it.
     *
     * Resolved by file name rather than through the router: several modules share the `nebula`
     * front name, so the front name does not pick one out, and the pair that has to agree is the
     * definition and the file.
     *
     * @param string $root
     * @param string $url
     * @return string|null
     */
    private static function resolveOwnedController(string $root, string $url): ?string
    {
        $parts = explode('/', trim($url, '/'));
        if (count($parts) < 3) {
            return null;
        }

        // Magento's router matches the path segments case-insensitively, and the file name
        // carries the real casing: `cmsblock` is `CmsBlock.php` on disk.
        $suffix = '/' . $parts[1] . '/' . $parts[2] . '.php';

        foreach (self::controllerFiles($root . '/src') as $file) {
            if (str_ends_with(strtolower($file), strtolower($suffix))) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param string $dir
     * @return array<int, string>
     */
    private static function jsonFiles(string $dir): array
    {
        return self::filesUnder($dir, static fn (string $path): bool =>
            str_ends_with($path, '.json') && str_contains($path, '/view/adminhtml/'));
    }

    /**
     * @param string $dir
     * @return array<int, string>
     */
    private static function controllerFiles(string $dir): array
    {
        static $cache = null;

        $cache ??= self::filesUnder($dir, static fn (string $path): bool =>
            str_contains($path, '/Controller/Adminhtml/') && str_ends_with($path, '.php'));

        return $cache;
    }

    /**
     * @param string $dir
     * @param callable(string): bool $keep
     * @return array<int, string>
     */
    private static function filesUnder(string $dir, callable $keep): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();
            if ($item->isFile() && !str_contains($path, '/Test/') && $keep($path)) {
                $found[] = $path;
            }
        }

        return $found;
    }
}
