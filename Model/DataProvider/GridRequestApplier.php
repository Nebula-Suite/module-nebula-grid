<?php

declare(strict_types=1);

namespace Nebula\Grid\Model\DataProvider;

use Magento\Framework\Data\Collection\AbstractDb;

/**
 * The one place a grid request is allowed to touch a collection.
 *
 * Sorting, filtering and paging are all driven by request parameters, so all three are places
 * where a crafted request either reads a column it should not or asks for more rows than the
 * process can hold. Before this class each data provider implemented the same three guarantees
 * itself: seven providers in NebulaTheme carried their own `MAX_PAGE_SIZE = 200`, their own
 * "only sort by a declared column" check, and their own filter loop, alongside the hardened
 * version in {@see CollectionProvider}. Eight implementations of one security boundary is not
 * eight times the safety; it is eight places for one of them to be wrong, and one of them was —
 * see `applyPaging()` below.
 *
 * The guarantees, stated once:
 *
 * 1. **A request can only sort by a column the grid declares.** The sort key is checked against
 *    the declared columns before any DB identifier is derived from it.
 * 2. **A request can only filter on a column the grid declares.** Same check, same reason.
 * 3. **A page is always bounded.** There is no request that produces an unbounded query.
 *
 * This is deliberately a small service over `AbstractDb` rather than a base class: the providers
 * that need it already extend or wrap different Magento collections, and a shared parent would
 * have been a second inheritance chain competing with Magento's.
 */
class GridRequestApplier
{
    /**
     * Upper bound for a request-controlled page size; prevents memory exhaustion via an
     * arbitrarily large `?pageSize`.
     */
    public const MAX_PAGE_SIZE = 200;

    /**
     * Page size used when the request supplies none, or a non-positive one.
     */
    public const DEFAULT_PAGE_SIZE = 20;

    /**
     * Export raises the ceiling so a CSV/XML export returns the whole grid rather than one
     * interactive page. It is still a ceiling.
     */
    public const MAX_EXPORT_PAGE_SIZE = 100000;

    /**
     * Bound the page, always.
     *
     * The bug this fixes, which seven providers each carried a copy of, was writing the clamp as
     *
     *     if ($pageSize > 0) { $collection->setPageSize(min($pageSize, self::MAX_PAGE_SIZE)); }
     *
     * so `?pageSize=0` — or a missing pageSize, or `?pageSize=-1` — skipped the branch entirely
     * and left the collection with no limit at all. The clamp was inside the condition that
     * decided whether to clamp. A grid of any size then loaded in full, which is a denial of
     * service against a request that is shorter than a legitimate one.
     *
     * A non-positive page size therefore means "use the default", never "unbounded".
     *
     * @param array<string, mixed> $params
     */
    public function applyPaging(AbstractDb $collection, array $params): void
    {
        $isExport = !empty($params['export']);
        $ceiling = $isExport ? self::MAX_EXPORT_PAGE_SIZE : self::MAX_PAGE_SIZE;
        $fallback = $isExport ? self::MAX_EXPORT_PAGE_SIZE : self::DEFAULT_PAGE_SIZE;

        $pageSize = (int) ($params['pageSize'] ?? $fallback);
        if ($pageSize < 1) {
            $pageSize = $fallback;
        }

        $collection->setPageSize(min($pageSize, $ceiling));
        $collection->setCurPage(max(1, (int) ($params['page'] ?? 1)));
    }

    /**
     * Sort, but only by something the grid declared.
     *
     * `$sortable` is the allowlist. Callers that key it by column name (the grid's `columns`
     * config) and callers that pass a plain list of names both work, because the check is
     * membership either way — the seven providers were split between the two shapes and
     * converting them all to one would have been churn for its own sake.
     *
     * @param array<string, mixed>|list<string> $sortable
     * @param array<string, mixed> $params
     */
    public function applySorting(AbstractDb $collection, array $params, array $sortable): void
    {
        $sort = (string) ($params['sort'] ?? '');
        if ($sort === '' || !$this->isDeclared($sort, $sortable)) {
            return;
        }

        $direction = strtoupper((string) ($params['sortDir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $collection->setOrder($sort, $direction);
    }

    /**
     * Apply the grid's own column filters, skipping anything the grid does not declare.
     *
     * A `select` filter compares exactly; everything else is a `LIKE` contains-match, which is
     * what the seven providers all did and what the grid UI expects. Empty values are not
     * filters — an empty text box must not become `LIKE '%%'`.
     *
     * @param array<string, mixed> $columns Declared columns, keyed by column name.
     * @param array<string, mixed> $params
     */
    public function applyFilters(AbstractDb $collection, array $params, array $columns): void
    {
        foreach ((array) ($params['filters'] ?? []) as $field => $value) {
            if (!is_scalar($value) || $value === '' || !isset($columns[$field])) {
                continue;
            }

            $filterType = is_array($columns[$field]) ? ($columns[$field]['filter'] ?? 'text') : 'text';

            if ($filterType === 'select') {
                $collection->addFieldToFilter((string) $field, $value);
                continue;
            }

            $collection->addFieldToFilter((string) $field, ['like' => '%' . $value . '%']);
        }
    }

    /**
     * The filters a grid declares, and nothing else.
     *
     * Guarantee 2 for the providers that cannot use {@see applyFilters()}. An EAV provider has to
     * choose between `addAttributeToFilter` and `addFieldToFilter` per field, and one that reads a
     * column no collection can express (the product grid's `category_id`, which lives in
     * `catalog_category_product`) has to take that filter out of the loop entirely. Both keep their
     * own loop, and the loop is where the guard was getting lost: `ProductProvider`,
     * `CustomerGridProvider`, `AttributeSetProvider`, `AgreementGridProvider` and
     * `SalesRuleCouponsGridProvider` each iterate `$params['filters']` directly, and none of them
     * checked the key against the declared columns before deriving a DB identifier from it. The
     * request could filter the product grid on `created_at`, which no column declares, and could
     * provoke SQL errors on names that are not columns at all.
     *
     * So the guard is offered separately from the application: iterate this instead of the raw
     * request, and keep whatever filtering logic the collection needs.
     *
     * Range keys survive as themselves. `price_from` is not a column and never will be; it is the
     * lower bound of the column `price`, and a provider assembling a range condition needs both
     * halves under their own names.
     *
     * @param array<string, mixed> $params The grid request.
     * @param array<string, mixed> $columns Declared columns, keyed by column name.
     * @return array<string, mixed> The subset of `$params['filters']` a column accounts for.
     */
    public function declaredFilters(array $params, array $columns): array
    {
        $declared = [];

        foreach ((array) ($params['filters'] ?? []) as $field => $value) {
            $key = (string) $field;
            $base = (string) preg_replace('/_(from|to)$/', '', $key);

            if (!is_scalar($value)) {
                continue;
            }

            if (isset($columns[$key]) || ($base !== $key && isset($columns[$base]))) {
                $declared[$key] = $value;
            }
        }

        return $declared;
    }

    /**
     * Free-text search across the given fields, as one OR group.
     *
     * The fields are the caller's, never the request's, so this needs no allowlist of its own.
     *
     * @param list<string> $fields
     * @param array<string, mixed> $params
     */
    public function applySearch(AbstractDb $collection, array $params, array $fields): void
    {
        $search = trim((string) ($params['search'] ?? ''));
        if ($search === '' || $fields === []) {
            return;
        }

        $conditions = array_fill(0, count($fields), ['like' => '%' . $search . '%']);
        $collection->addFieldToFilter($fields, $conditions);
    }

    /**
     * Membership test that accepts both allowlist shapes (keyed map or plain list).
     *
     * @param array<string, mixed>|list<string> $sortable
     */
    private function isDeclared(string $key, array $sortable): bool
    {
        return isset($sortable[$key]) || in_array($key, $sortable, true);
    }
}
