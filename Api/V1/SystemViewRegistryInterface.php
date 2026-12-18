<?php

declare(strict_types=1);

namespace Nebula\Grid\Api\V1;

/**
 * Read-only default views that a module ships for a grid.
 *
 * Every admin sees these in the view switcher, ahead of their own saved views.
 * They have no database row: an admin cannot rename, delete or default them,
 * and the Save/Delete/SetDefault controllers never see their keys.
 *
 * Modules contribute views through di.xml, see {@see \Nebula\Grid\Model\Registry\SystemViewRegistry}.
 *
 * @api
 */
interface SystemViewRegistryInterface
{
    /**
     * Views registered for a grid, in registration order.
     *
     * @return list<array{key: string, label: string, config: array<string, mixed>}>
     */
    public function getForGrid(string $gridId): array;
}
