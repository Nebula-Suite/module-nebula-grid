<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Nebula\Grid\Model\Definition\GridDefinitionNormalizer;

/**
 * Contract test: the three places a grid column type is written down stay in
 * sync — grid.schema.json's `type` enum, NebulaGrid's DI `columnRenderers` map,
 * and GridDefinitionNormalizer's ALLOWED_COLUMN_TYPES.
 *
 * The third was added after `select` drifted out of it: the renderer was
 * registered and the schema listed the type, but the normalizer's allowlist did
 * not, so every grid with a select column logged "unknown column type" on every
 * render. A contract covering two of three lists is not a contract.
 *
 * No Magento bootstrap required — reads files directly from the filesystem.
 */
class ColumnTypeContractTest extends TestCase
{
    private string $codeRoot;
    private string $schemaPath;
    private string $diPath;

    protected function setUp(): void
    {
        // __DIR__ = <src>/module-nebula-grid/Test/Unit/Contract, four levels
        // below the monorepo's src/, which holds every package beside this one.
        // Resolved from the module rather than from an assumed `app/code`, so
        // it works in the monorepo, where the packages live under `src/` and
        // are symlinked into an install.
        $this->codeRoot   = dirname(__DIR__, 4);
        $this->schemaPath = $this->codeRoot . '/module-nebula-component/schemas/grid.schema.json';
        $this->diPath     = $this->codeRoot . '/module-nebula-grid/etc/di.xml';
    }

    /** @return list<string> */
    private function schemaColumnTypes(): array
    {
        $this->assertFileExists($this->schemaPath, 'grid.schema.json must exist');

        $schema = json_decode((string) file_get_contents($this->schemaPath), true);
        $this->assertIsArray($schema, 'grid.schema.json must be valid JSON');

        $enum = $schema['$defs']['column']['properties']['type']['enum'] ?? null;
        $this->assertIsArray($enum, 'Schema must contain $defs.column.properties.type.enum array');

        return array_values($enum);
    }

    /** @return list<string> */
    private function diRegisteredTypes(): array
    {
        $this->assertFileExists($this->diPath, 'NebulaGrid di.xml must exist');

        $xml = simplexml_load_file($this->diPath);
        $this->assertNotFalse($xml, 'di.xml must be parseable XML');

        $items = $xml->xpath('//argument[@name="columnRenderers"]/item');
        $this->assertIsArray($items, 'di.xml must contain argument[@name="columnRenderers"]');
        $this->assertNotEmpty($items, 'columnRenderers argument must have at least one item');

        return array_values(array_map(static fn (\SimpleXMLElement $item): string => (string) $item['name'], $items));
    }

    public function testSchemaTypesAllHaveRegisteredRenderers(): void
    {
        $schemaTypes     = $this->schemaColumnTypes();
        $registeredTypes = $this->diRegisteredTypes();

        $missing = array_values(array_diff($schemaTypes, $registeredTypes));

        $this->assertEmpty(
            $missing,
            sprintf(
                "Schema enum contains types with no DI renderer: [%s]\n" .
                "Schema types:    [%s]\n" .
                "Renderer types:  [%s]",
                implode(', ', $missing),
                implode(', ', $schemaTypes),
                implode(', ', $registeredTypes),
            )
        );
    }

    public function testRegisteredRenderersAllAppearInSchemaEnum(): void
    {
        $schemaTypes     = $this->schemaColumnTypes();
        $registeredTypes = $this->diRegisteredTypes();

        $missing = array_values(array_diff($registeredTypes, $schemaTypes));

        $this->assertEmpty(
            $missing,
            sprintf(
                "DI-registered renderers not present in schema enum: [%s]\n" .
                "Add them to \$defs.column.properties.type.enum in grid.schema.json.\n" .
                "Schema types:    [%s]\n" .
                "Renderer types:  [%s]",
                implode(', ', $missing),
                implode(', ', $schemaTypes),
                implode(', ', $registeredTypes),
            )
        );
    }

    public function testSchemaEnumContainsExpectedBaselineTypes(): void
    {
        $schemaTypes = $this->schemaColumnTypes();

        $baseline = ['text', 'date', 'price', 'thumbnail', 'badge', 'boolean', 'link', 'html', 'actions'];

        foreach ($baseline as $type) {
            $this->assertContains(
                $type,
                $schemaTypes,
                "Expected baseline type '$type' missing from schema enum"
            );
        }
    }

    /**
     * The normalizer's allowlist is the list that decides whether a column type
     * is reported as unknown, so a type missing from it is a warning logged on
     * every render of a grid that is working perfectly well.
     */
    public function testNormalizerAllowlistMatchesTheRegisteredRenderers(): void
    {
        $reflection = new \ReflectionClass(GridDefinitionNormalizer::class);
        /** @var list<string> $allowed */
        $allowed = $reflection->getConstant('ALLOWED_COLUMN_TYPES');

        $registeredTypes = $this->diRegisteredTypes();

        $this->assertSame(
            [],
            array_values(array_diff($registeredTypes, $allowed)),
            'Column types with a registered renderer that GridDefinitionNormalizer still calls unknown. '
            . 'Add them to ALLOWED_COLUMN_TYPES.'
        );
        $this->assertSame(
            [],
            array_values(array_diff($allowed, $registeredTypes)),
            'GridDefinitionNormalizer allows column types that have no registered renderer.'
        );
    }
}
