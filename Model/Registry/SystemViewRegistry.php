<?php

declare(strict_types=1);

namespace Nebula\Grid\Model\Registry;

use Nebula\Grid\Api\V1\SystemViewRegistryInterface;

/**
 * di-fed registry of system views, keyed by grid id, then by a stable view key.
 *
 * Entries that are malformed (no label, no usable filter or sort) are skipped
 * instead of throwing, so one bad module entry cannot break the grid page.
 */
class SystemViewRegistry implements SystemViewRegistryInterface
{
    /**
     * @param array<string, mixed> $views, keyed by grid id; each value a map of view key to entry
     */
    public function __construct(private readonly array $views = [])
    {
    }

    /**
     * @inheritDoc
     */
    public function getForGrid(string $gridId): array
    {
        $result = [];
        $gridViews = $this->views[$gridId] ?? [];
        foreach (is_array($gridViews) ? $gridViews : [] as $key => $view) {
            if (!is_array($view)) {
                continue;
            }

            $label = $view['label'] ?? null;
            if (!is_string($label) || trim($label) === '') {
                continue;
            }

            $config = $this->buildConfig($view);
            if ($config === []) {
                continue;
            }

            $result[] = ['key' => (string) $key, 'label' => (string) __($label), 'config' => $config];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $view
     * @return array{filters?: array<string, scalar>, sort?: array{field: string, direction: string}}
     */
    private function buildConfig(array $view): array
    {
        $config = [];

        $filters = [];
        foreach (is_array($view['filters'] ?? null) ? $view['filters'] : [] as $field => $value) {
            if (is_string($field) && $field !== '' && is_scalar($value)) {
                $filters[$field] = $value;
            }
        }
        if ($filters !== []) {
            $config['filters'] = $filters;
        }

        $sort = $view['sort'] ?? null;
        if (is_array($sort) && is_string($sort['field'] ?? null) && $sort['field'] !== '') {
            $config['sort'] = [
                'field' => $sort['field'],
                'direction' => ($sort['direction'] ?? null) === 'desc' ? 'desc' : 'asc',
            ];
        }

        return $config;
    }
}
