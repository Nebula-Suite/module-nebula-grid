<?php

declare(strict_types=1);

namespace Nebula\Grid\Block;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Model\Authorization\DefinitionAccessControl;
use Nebula\Component\Model\RendererPool;
use Nebula\Grid\Api\V1\Data\GridViewInterface;
use Nebula\Grid\Api\V1\GridViewRepositoryInterface;
use Nebula\Grid\Api\V1\SystemViewRegistryInterface;
use Nebula\Grid\Model\ColumnLoader;
use Nebula\Grid\Model\Definition\GridDefinitionNormalizer;
use Nebula\Grid\Model\GridDataLoader;
use Nebula\Grid\Model\MassActionLoader;
use Nebula\Grid\Model\PickerLabelResolver;
use Nebula\Grid\Renderer\Column\ColumnDispatcher;

/**
 * Nebula grid block. Owns sort/filter/pagination glue and delegates every
 * cell render to the column-renderer registry via {@see ColumnDispatcher}.
 */
class Grid extends Template
{
    /**
     * URL param marking a grid URL as an explicit client interaction (a
     * filter/sort/pageSize change, a saved-view switch, or any navigation
     * that carries an already-explicit state forward) rather than a fresh
     * menu navigation. Presence (value `1`) tells the default-view-seeding
     * accessors below to skip the default view — see hasExplicitViewState().
     * Namespaced (`nv` prefix) so it can never collide with an arbitrary
     * grid definition's column/filter key.
     */
    public const VIEW_APPLIED_PARAM = 'nvViewApplied';

    /** What a click on a data row does. `settings.rowClick` picks one. */
    public const ROW_CLICK_EDIT = 'edit';
    public const ROW_CLICK_NONE = 'none';
    public const ROW_CLICK_SELECT = 'select';

    /**
     * Controller actions a whole-row click may borrow. A row click has to OPEN
     * something; "GET without a confirmation" does not say that, and while
     * borrowing was opt-in it did not have to. Two grids show why it does now:
     * `backup_listing`'s only action is `backup/index/download`, and
     * `notification_listing`'s first is `nebulasystem/notification/markAsRead`
     * — both plain GETs with no confirmation, one of which hands over a file
     * and the other of which mutates. Neither is destructive, so neither is
     * caught by asking about destructiveness.
     *
     * `detail` is a substring rather than a name because core spells it three
     * ways: `details` on bulk operations and PayPal settlement, `productDetail`
     * on the review report.
     *
     * A grid whose opening action is named something else states `rowUrl`
     * itself. That is the escape hatch, and it is one line.
     */
    private const ROW_CLICK_OPENS = ['edit', 'view', 'new', 'index'];

    /** @var array<string, mixed>|null */
    private ?array $definition = null;

    /** @var array{items: array<int, array<string, mixed>>, totalCount: int, error?: bool}|null */
    private ?array $providerData = null;

    /** @var GridViewInterface[]|null */
    private ?array $userViews = null;

    private bool $defaultViewConfigLoaded = false;

    /** Resolved route template for whole-row navigation; '' when the grid opts out. */
    private ?string $rowUrlTemplate = null;

    /** @var array<string, mixed>|null */
    private ?array $defaultViewConfig = null;

    public function __construct(
        Context $context,
        private readonly DefinitionResolverInterface $definitionResolver,
        private readonly FormKey $formKey,
        private readonly RendererPool $rendererPool,
        private readonly ColumnDispatcher $columnDispatcher,
        private readonly ColumnLoader $columnLoader,
        private readonly MassActionLoader $massActionLoader,
        private readonly GridDataLoader $gridDataLoader,
        private readonly GridDefinitionNormalizer $gridDefinitionNormalizer,
        private readonly DefinitionAccessControl $definitionAccessControl,
        private readonly GridViewRepositoryInterface $gridViewRepository,
        private readonly Session $authSession,
        private readonly AuthorizationInterface $authorization,
        private readonly PickerLabelResolver $pickerLabelResolver,
        private readonly SystemViewRegistryInterface $systemViewRegistry,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setTemplate('Nebula_Grid::grid.phtml');
    }

    public function getDefinition(): array
    {
        if ($this->definition !== null) {
            return $this->definition;
        }

        $inline = $this->getData('inline_definition');
        $raw = is_array($inline) && !empty($inline)
            ? $inline
            : $this->definitionResolver->resolve('grid', $this->getGridId());

        return $this->definition = $this->gridDefinitionNormalizer->normalize($raw);
    }

    public function getGridId(): string
    {
        return (string) $this->getData('grid_id');
    }

    public function toHtml(): string
    {
        // Authorize before Magento can return a cached block fragment.
        return $this->isAllowed() ? parent::toHtml() : '';
    }

    public function isAllowed(): bool
    {
        return $this->definitionAccessControl->isAllowed($this->getDefinition());
    }

    /**
     * Whether the current admin may see the grid's "add" button.
     *
     * Opt-in, unlike the grid-level default-deny in {@see isAllowed()}: the
     * grid ACL has already authorized the page, so a button without its own
     * `settings.addButton.acl` is always shown (keeps every existing grid's
     * add button working). Declaring an `acl` on the button gates it behind
     * that resource — parity with core screens that hide "New" behind a
     * dedicated create ACL (e.g. `Magento_Sales::create`). Returns true when
     * there is no add button; the caller still guards on its presence.
     */
    public function isAddButtonAllowed(): bool
    {
        $addButton = $this->getDefinition()['settings']['addButton'] ?? null;
        if (!is_array($addButton)) {
            return true;
        }

        $acl = (string) ($addButton['acl'] ?? '');

        return $acl === '' || $this->authorization->isAllowed($acl);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getColumns(): array
    {
        return $this->columnLoader->load($this->getDefinition());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getItems(): array
    {
        return $this->getProviderData()['items'];
    }

    public function getTotalCount(): int
    {
        return $this->getProviderData()['totalCount'];
    }

    /**
     * Whether the provider failed to read the rows, as opposed to finding none.
     */
    public function hasLoadError(): bool
    {
        return !empty($this->getProviderData()['error']);
    }

    public function getPage(): int
    {
        return max(1, (int) $this->getRequest()->getParam('page', 1));
    }

    /**
     * Explicit request param wins; else, when the request already carries the
     * explicit-interaction marker (see hasExplicitViewState()), the definition
     * default — the user explicitly left this unset while acting on the grid,
     * and that must stick, not re-seed the default view; else the current
     * default view's pageSize; else the definition default. Mirrors
     * getActiveFilters()'s precedence so the default view seeds the rendered
     * data, not just the filter boxes.
     */
    public function getPageSize(): int
    {
        $default = (int) ($this->getDefinition()['settings']['pageSize'] ?? 20);
        $requestPageSize = $this->getRequest()->getParam('pageSize');

        if ($requestPageSize === null) {
            if ($this->hasExplicitViewState()) {
                $requestPageSize = $default;
            } else {
                $viewPageSize = $this->getDefaultViewConfig()['pageSize'] ?? null;
                $requestPageSize = (is_int($viewPageSize) && $viewPageSize > 0) ? $viewPageSize : $default;
            }
        }

        return (int) $requestPageSize;
    }

    public function getTotalPages(): int
    {
        $pageSize = $this->getPageSize();

        return $pageSize > 0 ? (int) ceil($this->getTotalCount() / $pageSize) : 1;
    }

    /**
     * Explicit request param wins; else, when the request already carries the
     * explicit-interaction marker (see hasExplicitViewState()), the
     * definition default; else the current default view's sort field; else
     * the definition default. Mirrors getActiveFilters()'s precedence so the
     * default view seeds the rendered data, not just the filter boxes.
     */
    public function getSort(): string
    {
        $default = $this->getDefinition()['settings']['defaultSort']['field'] ?? '';
        $requestSort = $this->getRequest()->getParam('sort');

        if ($requestSort === null) {
            if ($this->hasExplicitViewState()) {
                return (string) $default;
            }

            $viewField = $this->getDefaultViewConfig()['sort']['field'] ?? null;
            $requestSort = (is_string($viewField) && $viewField !== '') ? $viewField : $default;
        }

        return (string) $requestSort;
    }

    /**
     * Same precedence as getSort(); keeps the existing asc/desc validation
     * regardless of which source (request, definition default when the
     * marker is present, default view, or definition default) the candidate
     * direction came from.
     */
    public function getSortDir(): string
    {
        $default = $this->getDefinition()['settings']['defaultSort']['direction'] ?? 'asc';
        $requestDir = $this->getRequest()->getParam('dir');

        if ($requestDir === null) {
            if ($this->hasExplicitViewState()) {
                $requestDir = $default;
            } else {
                $viewDir = $this->getDefaultViewConfig()['sort']['direction'] ?? null;
                $requestDir = in_array($viewDir, ['asc', 'desc'], true) ? $viewDir : $default;
            }
        }

        $dir = (string) $requestDir;

        return in_array($dir, ['asc', 'desc'], true) ? $dir : 'asc';
    }

    /**
     * @return array<int, int>
     */
    public function getPageSizes(): array
    {
        return $this->getDefinition()['settings']['pageSizes'] ?? [10, 20, 50];
    }

    public function hasMassActions(): bool
    {
        return !empty($this->getDefinition()['settings']['massActions']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getMassActions(): array
    {
        return $this->massActionLoader->load($this->getDefinition());
    }

    /**
     * Extra toolbar action buttons declared in `settings.buttons` (e.g. the
     * cache-management Flush buttons). Each descriptor carries a `label`, an
     * admin route `url`, an optional `variant` and an optional `confirm`
     * message; the toolbar resolves the route to a key-bearing admin URL.
     * A button declaring `acl` is dropped unless the admin is allowed that
     * resource; one without stays visible, like {@see isAddButtonAllowed()}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getButtons(): array
    {
        $buttons = $this->getDefinition()['settings']['buttons'] ?? [];
        if (!is_array($buttons)) {
            return [];
        }

        return array_values(array_filter($buttons, function ($button): bool {
            $acl = is_array($button) ? (string) ($button['acl'] ?? '') : '';

            return $acl === '' || $this->authorization->isAllowed($acl);
        }));
    }

    /**
     * Row field whose value each mass-action checkbox submits. Defaults to
     * `id`; override with `settings.massActionIdField` when the row's
     * identifier key differs (e.g. `review_id`, `indexer_id`).
     */
    public function getMassActionIdField(): string
    {
        return (string) ($this->getDefinition()['settings']['massActionIdField'] ?? 'id');
    }

    /**
     * The row field behind `data-row-id` and the `nebula:grid-row-select` event.
     * `settings.rowIdField`, else the mass action id field, so a grid with no
     * mass actions still names its rows.
     */
    public function getRowIdField(): string
    {
        $stated = $this->getDefinition()['settings']['rowIdField'] ?? null;

        return is_string($stated) && $stated !== '' ? $stated : $this->getMassActionIdField();
    }

    /**
     * @param array<string, mixed> $item
     */
    public function getRowId(array $item): string
    {
        $value = $item[$this->getRowIdField()] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Columns the user may show/hide from the toolbar column picker: every
     * declared column except the trailing actions column, unless a column opts
     * out with `"hideable": false`. Returns [key => label] in definition order.
     * The picker persists the hidden set per grid in localStorage; a column not
     * listed here can never be hidden.
     *
     * @return array<string, string>
     */
    public function getHideableColumns(): array
    {
        $hideable = [];
        foreach ($this->getColumns() as $key => $column) {
            if (($column['type'] ?? '') === 'actions') {
                continue;
            }
            if (($column['hideable'] ?? true) === false) {
                continue;
            }
            $hideable[(string) $key] = $this->getColumnLabel($column, (string) $key);
        }

        return $hideable;
    }

    /**
     * Columns that start hidden, until the user says otherwise.
     *
     * The counterpart of a ui_component column's `<visible>false</visible>`:
     * the column is fully declared, filterable and present in the column
     * picker, it simply is not on screen when the grid is first opened. A
     * stock listing such as `inventory_source_listing` ships three visible
     * columns and eleven more behind the picker, and without this the
     * conversion has to choose between a fourteen-column table and losing
     * eleven columns outright.
     *
     * Only advisory: `applyColumnVisibility()` in grid.ts uses this as the
     * starting set and the user's own localStorage choice wins from then on,
     * so unhiding a column sticks.
     *
     * @return array<int, string>
     */
    public function getDefaultHiddenColumns(): array
    {
        $hidden = [];
        foreach ($this->getHideableColumns() as $key => $label) {
            if (!empty($this->getColumns()[$key]['hiddenByDefault'])) {
                $hidden[] = (string) $key;
            }
        }

        return $hidden;
    }

    /**
     * Tailwind visibility class for a column's `hideBelow` responsive priority,
     * applied to its header/cell/filter so low-priority columns drop on narrow
     * screens. Returned as literal strings so the Tailwind scanner keeps them.
     *
     * @param array<string, mixed> $column
     * @return string
     */
    public function getColumnResponsiveClass(array $column): string
    {
        return match ($column['hideBelow'] ?? null) {
            'sm' => 'hidden sm:table-cell',
            'md' => 'hidden md:table-cell',
            'lg' => 'hidden lg:table-cell',
            'xl' => 'hidden xl:table-cell',
            default => '',
        };
    }

    /**
     * Display label for a column: the explicit `label`, else a humanized key,
     * else "Actions" for the trailing actions column. Already translated.
     *
     * @param array<string, mixed> $column
     */
    public function getColumnLabel(array $column, string $key): string
    {
        $label = trim((string) ($column['label'] ?? ''));
        if ($label === '') {
            $label = ($column['type'] ?? '') === 'actions'
                ? (string) __('Actions')
                : ucwords(str_replace('_', ' ', $key));
        }

        return $this->translate($label);
    }

    /**
     * Copy for the "no rows" panel. Defaults to the generic pair, and a grid
     * overrides either half with `settings.emptyState`. A grid whose emptiness
     * has a cause the reader cannot guess at should say so here: the default
     * text blames the filters, which is wrong whenever the data itself is
     * conditional.
     *
     * @return array{title: string, description: string}
     */
    public function getEmptyState(): array
    {
        $state = $this->getDefinition()['settings']['emptyState'] ?? [];
        $state = is_array($state) ? $state : [];

        return [
            'title' => $this->translate((string) ($state['title'] ?? 'No records found')),
            'description' => $this->translate(
                (string) ($state['description'] ?? 'Try adjusting your search or filter criteria')
            ),
        ];
    }

    /**
     * Copy for the panel shown in place of the rows when loading them failed.
     *
     * @return array{title: string, description: string, retry: string}
     */
    public function getErrorState(): array
    {
        return [
            'title' => (string) __('The records could not be loaded'),
            'description' => (string) __('Something went wrong while reading this grid. Try again, or check the system log.'),
            'retry' => (string) __('Retry'),
        ];
    }

    /**
     * Breakpoint below which the grid swaps the table for stacked cards.
     * One of sm/md/lg. Defaults to `sm` (640): phones get cards, while tablet
     * and up keep the real table (full width, `hideBelow` trimming columns,
     * horizontal scroll for the rest). Configured via
     * `settings.cardView.breakpoint`.
     */
    public function getCardBreakpoint(): string
    {
        $bp = (string) ($this->getDefinition()['settings']['cardView']['breakpoint'] ?? 'sm');

        return in_array($bp, ['sm', 'md', 'lg'], true) ? $bp : 'sm';
    }

    /**
     * Visibility class for the table wrapper: hidden below the card breakpoint,
     * shown at and above it. Literal strings so the Tailwind scanner keeps them.
     */
    public function getTableVisibilityClass(): string
    {
        return match ($this->getCardBreakpoint()) {
            'sm' => 'hidden sm:block',
            'lg' => 'hidden lg:block',
            default => 'hidden md:block',
        };
    }

    /**
     * Visibility class for the card list: shown below the card breakpoint,
     * hidden at and above it. Literal strings so the Tailwind scanner keeps them.
     */
    public function getCardVisibilityClass(): string
    {
        return match ($this->getCardBreakpoint()) {
            'sm' => 'sm:hidden',
            'lg' => 'lg:hidden',
            default => 'md:hidden',
        };
    }

    /**
     * The trailing actions column (key + definition) if the grid has one, for
     * the card footer. Null when no actions column exists.
     *
     * @return array{key: string, column: array<string, mixed>}|null
     */
    public function getActionsColumn(): ?array
    {
        foreach ($this->getColumns() as $key => $col) {
            if (($col['type'] ?? '') === 'actions') {
                return ['key' => $key, 'column' => $col];
            }
        }

        return null;
    }

    /**
     * Role-based layout for the mobile card view, giving a card real hierarchy
     * (a bold title, muted subtitle lines, a trailing badge, and the rest under
     * "More") instead of a flat label/value dump. Honors an explicit
     * `settings.cardView` map (`primary`, `badge`, `secondary` [], `detail` []);
     * otherwise infers sensible roles:
     *   - primary   the record's identifying label (first non-id text column),
     *   - badge     the first badge column (Type / Status), shown top-right,
     *   - secondary up to two more text columns (subject, sender, …) as subtitles,
     *   - detail    every remaining column, revealed by "More".
     * The actions column is handled separately (see getActionsColumn).
     *
     * @return array{
     *   primary: array{key: string, col: array<string, mixed>}|null,
     *   badge: array{key: string, col: array<string, mixed>}|null,
     *   secondary: list<array{key: string, col: array<string, mixed>}>,
     *   detail: list<array{key: string, col: array<string, mixed>}>
     * }
     */
    public function getCardConfig(): array
    {
        $cardView = $this->getDefinition()['settings']['cardView'] ?? [];

        $cols = [];
        foreach ($this->getColumns() as $key => $col) {
            if (($col['type'] ?? '') !== 'actions') {
                $cols[(string) $key] = $col;
            }
        }

        // Internal id columns: never a title or subtitle (they belong under
        // "More"). increment_id is intentionally excluded — it is the
        // human-facing order number, a good title.
        $idLike = ['id', 'entity_id', 'review_id', 'customer_id', 'template_id', 'queue_id'];
        $used = [];
        $take = static function (?string $key) use ($cols, &$used): ?array {
            if ($key === null || !isset($cols[$key]) || in_array($key, $used, true)) {
                return null;
            }
            $used[] = $key;

            return ['key' => $key, 'col' => $cols[$key]];
        };

        $primary = $take($cardView['primary'] ?? null);
        if ($primary === null) {
            foreach ($cols as $key => $col) {
                if (($col['type'] ?? 'text') === 'text' && !in_array($key, $idLike, true)) {
                    $primary = $take((string) $key);
                    break;
                }
            }
        }
        if ($primary === null) {
            $primary = $take((string) array_key_first($cols));
        }

        $badge = $take($cardView['badge'] ?? null);
        if ($badge === null) {
            foreach ($cols as $key => $col) {
                if (($col['type'] ?? '') === 'badge' && !in_array((string) $key, $used, true)) {
                    $badge = $take((string) $key);
                    break;
                }
            }
        }

        $secondary = [];
        if (!empty($cardView['secondary']) && is_array($cardView['secondary'])) {
            foreach ($cardView['secondary'] as $key) {
                $entry = $take((string) $key);
                if ($entry !== null) {
                    $secondary[] = $entry;
                }
            }
        } else {
            foreach ($cols as $key => $col) {
                if (count($secondary) >= 2) {
                    break;
                }
                if (
                    ($col['type'] ?? 'text') === 'text'
                    && !in_array((string) $key, $idLike, true)
                    && !in_array((string) $key, $used, true)
                ) {
                    $secondary[] = $take((string) $key);
                }
            }
        }

        $detail = [];
        foreach ($cols as $key => $col) {
            if (!in_array((string) $key, $used, true)) {
                $detail[] = ['key' => (string) $key, 'col' => $col];
            }
        }

        return ['primary' => $primary, 'badge' => $badge, 'secondary' => $secondary, 'detail' => $detail];
    }

    public function getDataUrl(): string
    {
        return $this->getUrl('nebula/grid/data');
    }

    public function getExportUrl(): string
    {
        return $this->getUrl('nebula/grid/export');
    }

    /**
     * Endpoint a `filter: "picker"` column searches against. One generic route
     * for every source; the column names the source, the controller checks that
     * source's own ACL.
     */
    public function getSelectionSearchUrl(): string
    {
        return $this->getUrl('nebula/selection/search');
    }

    /**
     * What a picker filter should show for the value it is already filtering on.
     *
     * Empty when the column is not a picker, when nothing is filtered, or when
     * the stored id no longer resolves. The last case is the interesting one and
     * the template says so out loud.
     *
     * @param array<string, mixed> $column
     * @param string $value
     * @return string
     */
    public function getPickerLabel(array $column, string $value): string
    {
        return $this->pickerLabelResolver->label((string) ($column['filterSource'] ?? ''), $value);
    }

    public function getSaveViewUrl(): string
    {
        return $this->getUrl('nebula/gridView/save');
    }

    public function getDeleteViewUrl(): string
    {
        return $this->getUrl('nebula/gridView/delete');
    }

    public function getSetDefaultViewUrl(): string
    {
        return $this->getUrl('nebula/gridView/setDefault');
    }

    public function renderColumnValue(array $column, string $key, array $item): string
    {
        return $this->columnDispatcher->render($column, $key, $item);
    }

    /**
     * Whole-row navigation target for a data row, or '' when the grid opts out.
     * Enabled by `settings.rowUrl`, a route path with `{{field}}` placeholders
     * interpolated from the row (same placeholder syntax as action URLs), e.g.
     * `"rowUrl": "sales/order_create/index/customer_id/{{entity_id}}"`. The
     * template renders it on the <tr> so a click anywhere on the row navigates
     * (matching stock admin grids); interactive cells still win (see
     * navigateRow in grid.ts).
     *
     * @param array<string, mixed> $item
     */
    public function getRowUrl(array $item): string
    {
        $template = $this->getRowUrlTemplate();
        if ($template === '') {
            return '';
        }
        $path = (string) preg_replace_callback(
            '/\{\{(\w+)\}\}/',
            static fn (array $m): string => (string) ($item[$m[1]] ?? ''),
            $template
        );

        return $this->getUrl($path);
    }

    /**
     * The route template behind getRowUrl(), resolved once per render.
     *
     * `settings.rowUrl` is either the path itself, or `true` — "use the row's
     * own edit action". Most grids that want a clickable row already declare
     * that route in their actions column, and repeating it is one more place
     * for the two to drift apart.
     *
     * A grid that states neither derives the same way, which is what makes a
     * clickable row the default rather than an opt-in. It was an opt-in until
     * #98: `rowUrl` unset produced no template, `getRowClickMode()` then
     * degraded `edit` to `none`, and 65 of 84 definitions had an inert row
     * while declaring the Edit action a click could have used. Opting in from
     * every definition is the same statement made 84 times, and a merchant who
     * wants a row inert says so once with `rowClick: "none"`.
     */
    private function getRowUrlTemplate(): string
    {
        if ($this->rowUrlTemplate !== null) {
            return $this->rowUrlTemplate;
        }

        $settings = $this->getDefinition()['settings'] ?? [];
        $setting = $settings['rowUrl'] ?? '';

        if (is_string($setting) && $setting !== '') {
            return $this->rowUrlTemplate = $setting;
        }

        // `true`, `rowClick: "edit"`, or nothing at all. A grid that asks for
        // the row to open the edit page and does not say where has already said
        // where, in its Edit action, and repeating it is one more place for the
        // two to drift apart. Read from the raw setting rather than from
        // getRowClickMode(), which asks this method the same question.
        if ($setting !== false && ($settings['rowClick'] ?? '') !== self::ROW_CLICK_NONE) {
            return $this->rowUrlTemplate = $this->deriveRowUrlFromActions();
        }

        return $this->rowUrlTemplate = '';
    }

    /**
     * What a click on a data row does: open the edit page, select the row, or
     * nothing. Set per grid with `settings.rowClick`. `select` leaves the row on
     * the page and tells listeners which record it is (see getRowId()).
     *
     * Unset opens the record. `edit` on a grid with no safe
     * action URL to borrow is a definition mistake, and a dead handler on every
     * row is a worse way to report it than the click doing nothing.
     * `bin/magento nebula:lint` reads the schema and names it properly.
     *
     * Named one by one rather than as `self::ROW_CLICK_*`, because the wildcard also matches
     * `ROW_CLICK_OPENS`, which is an array of action names and not a mode. That widened the
     * documented return to `array<int, string>|string` against a native `string`.
     *
     * @return self::ROW_CLICK_EDIT|self::ROW_CLICK_NONE|self::ROW_CLICK_SELECT
     */
    public function getRowClickMode(): string
    {
        $stated = $this->getDefinition()['settings']['rowClick'] ?? null;
        $default = self::ROW_CLICK_EDIT;

        $mode = in_array($stated, [self::ROW_CLICK_EDIT, self::ROW_CLICK_NONE, self::ROW_CLICK_SELECT], true)
            ? $stated
            : $default;

        if ($mode === self::ROW_CLICK_EDIT && $this->getRowUrlTemplate() === '') {
            $mode = self::ROW_CLICK_NONE;
        }

        return $mode;
    }

    /**
     * The first action URL safe to borrow for a whole-row click: a GET, without
     * a confirmation or a `when` condition (it would link rows that never show the
     * action), whose controller action opens a record rather than acting on one. A POST action or one that asks "are you sure?" is destructive by
     * construction, and a stray row click must never be able to fire it.
     * Returns '' when the grid has nothing safe to offer — including an actions
     * column whose URLs Magento computes in PHP (`_magentoColumnClass`, see
     * ActionsRenderer), which has no template to lift. Those grids state
     * `rowUrl` explicitly or go without.
     */
    private function deriveRowUrlFromActions(): string
    {
        foreach ($this->getColumns() as $column) {
            if (($column['type'] ?? '') !== 'actions') {
                continue;
            }

            foreach ($column['actions'] ?? [] as $action) {
                if (!is_array($action) || isset($action['when'])) {
                    continue;
                }
                $url = (string) ($action['url'] ?? '');
                $isGet = strtolower((string) ($action['method'] ?? 'get')) === 'get';
                if ($url === '' || !$isGet || !empty($action['confirm'])) {
                    continue;
                }
                if (!$this->opensARecord($url)) {
                    continue;
                }

                return $url;
            }
        }

        return '';
    }

    /**
     * An admin route path is `route/controller/action/...`, so the third
     * segment is what the click would run. A path with fewer than three
     * segments falls back to the area's `index`, which opens a listing.
     */
    private function opensARecord(string $url): bool
    {
        $segments = explode('/', trim($url, '/'));
        $action = strtolower($segments[2] ?? 'index');

        return in_array($action, self::ROW_CLICK_OPENS, true) || str_contains($action, 'detail');
    }

    /**
     * Filters currently applied to the grid: the request's `filters` param when
     * it carries anything usable; else, when the request already carries the
     * explicit-interaction marker (see hasExplicitViewState()), the empty
     * array — the user explicitly cleared every filter or switched to a
     * filter-less saved view, and that must stick; else the current user's
     * default view's filters (so a genuinely fresh grid load opens
     * pre-filtered), else none. An explicit request filter always wins over
     * both the marker and the default view.
     *
     * @return array<string, string>
     */
    public function getActiveFilters(): array
    {
        $filters = $this->getRequest()->getParam('filters', []);
        $requestFilters = is_array($filters)
            ? array_filter($filters, static fn ($v): bool => is_scalar($v) && $v !== '')
            : [];

        // Only a key this grid actually declares counts as a filter. The data
        // side already skips undeclared keys (GridRequestApplier::applyFilters
        // and ::declaredFilters), so without the same check here the grid
        // BELIEVES it is filtered while displaying unfiltered rows.
        //
        // That is reachable, not theoretical: every namespaced mass action
        // posts `filters[placeholder]=true` (#311), and a refused bulk save
        // redirects with `_current=true`, so the admin lands back on the
        // listing carrying a placeholder that matches no column. The page then
        // offers to clear a filter that does nothing, suppresses the default
        // view's real filters, and hides the whole-collection select button —
        // precisely while they are retrying the save that failed.
        $requestFilters = $this->onlyDeclaredFilters($requestFilters);

        if ($requestFilters !== []) {
            return $requestFilters;
        }

        if ($this->hasExplicitViewState()) {
            return [];
        }

        return $this->getDefaultViewFilters() ?? [];
    }

    /**
     * Keep only the filter keys this grid declares as columns, matching
     * {@see \Nebula\Grid\Model\DataProvider\GridRequestApplier::declaredFilters()}
     * — including its `_from` / `_to` range suffixes, so half a range filter is
     * not dropped while the other half survives.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function onlyDeclaredFilters(array $filters): array
    {
        if ($filters === []) {
            return [];
        }

        $columns = $this->getColumns();

        // With no columns to judge against, judge nothing. Dropping filters
        // here would show MORE rows than the admin asked for — the same
        // over-application direction this guard exists to prevent, and worse,
        // because a real filter would go silently missing rather than a
        // placeholder staying. A grid that cannot describe its own columns has
        // a bigger problem than a stale filter key.
        if ($columns === []) {
            return $filters;
        }

        $declared = [];

        foreach ($filters as $field => $value) {
            $key = (string) $field;
            $base = (string) preg_replace('/_(from|to)$/', '', $key);

            if (isset($columns[$key]) || ($base !== $key && isset($columns[$base]))) {
                $declared[$key] = $value;
            }
        }

        return $declared;
    }

    public function translate(string $text): string
    {
        return (string) __($text);
    }

    public function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    public function getColumnRendererComponent(string $type): string
    {
        return $this->rendererPool->getColumnComponent($type);
    }

    public function getFiltersJson(): string
    {
        return (string) json_encode($this->getActiveFilters());
    }

    /**
     * The current user's saved views for this grid, each shaped as
     * `{view_id, name, is_default, config}` — the same shape the Save/Delete/
     * SetDefault controllers return, so the client can splice a refreshed view
     * list from either source without reshaping it.
     */
    public function getSavedViewsJson(): string
    {
        return (string) json_encode(array_map(
            static fn (GridViewInterface $view): array => [
                'view_id' => (int) $view->getViewId(),
                'name' => $view->getName(),
                'is_default' => $view->getIsDefault(),
                'config' => $view->getConfig(),
            ],
            $this->getUserViews()
        ));
    }

    /**
     * Module-shipped read-only views for this grid, shaped like the saved views
     * the client already applies (`name`, `config` JSON string) plus the stable
     * `key`. They carry no view id, so no save, rename, delete or default call
     * can ever address one.
     */
    public function getSystemViewsJson(): string
    {
        return (string) json_encode(array_map(
            static fn (array $view): array => [
                'key' => $view['key'],
                'name' => $view['label'],
                'config' => (string) json_encode($view['config']),
            ],
            $this->systemViewRegistry->getForGrid($this->getGridId())
        ));
    }

    /**
     * The current user's default view id for this grid, or null when they
     * have no default set (or no saved views at all).
     */
    public function getDefaultViewId(): ?int
    {
        return $this->getDefaultView()?->getViewId();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    /**
     * This grid's URL with NO state on it: the route, plus any scope params, and nothing else.
     *
     * `getGridUrl()` bakes sort/dir/page/pageSize into the ROUTE PATH, which is right for a link
     * that carries the current state forward and wrong for anything that means to replace it.
     * Magento reads a path param in preference to a query one, so a client that kept the current
     * path and appended `?dir=desc` was overruled by the `/dir/asc/` already in it — which is
     * exactly what applying a saved view used to do.
     *
     * Reconstructing this on the client is not safe: `page` is both a state key and, on
     * `cms/page/index`, a route segment, so stripping pairs by name eats the route. The server
     * knows which segments are the route; the client does not.
     */
    public function getGridBaseUrl(): string
    {
        return $this->getUrl('*/*/*', $this->getScopeParams());
    }

    public function getGridUrl(array $overrides = []): string
    {
        // A 'filters' override wins (e.g. Clear-filters passes null to wipe them);
        // otherwise carry the current active filters forward so server-rendered
        // navigation (pagination, sort headers, pageSize) preserves them.
        if (array_key_exists('filters', $overrides)) {
            $filters = is_array($overrides['filters']) ? $overrides['filters'] : [];
            unset($overrides['filters']);
        } else {
            $filters = $this->getActiveFilters();
        }

        $params = [
            'sort' => $this->getSort(),
            'dir' => $this->getSortDir(),
            'page' => $this->getPage(),
            'pageSize' => $this->getPageSize(),
        ];

        // Carry the explicit-interaction marker forward on every server-built
        // link (pagination, sort headers, ...) once the current request is
        // already in explicit mode, so following one of these links can't
        // look like a fresh navigation and re-seed the default view.
        if ($this->hasExplicitViewState()) {
            $params[self::VIEW_APPLIED_PARAM] = 1;
        }

        // A record-scoped grid (dataSource.config.scope) lives at a URL that
        // carries the parent's id — reviews for product 644. Every
        // server-rendered link here is built from `*/*/*`, which keeps the
        // route and drops everything else, so without this the first sort or
        // page click lands on the same action with no id and the provider's
        // guard renders an empty grid. Carried by declared name only, never by
        // sweeping the request.
        $params = array_merge($params, $this->getScopeParams(), $overrides);

        // Nested arrays can't survive Magento's path-style direct params, so
        // filters ride the _query param instead — the same bracket-notation
        // (`filters[field]=value`) shape the client already emits and
        // getActiveFilters() already reads back via getParam('filters').
        if ($filters !== []) {
            $params['_query'] = ['filters' => $filters];
        }

        return $this->getUrl('*/*/*', $params);
    }

    /**
     * The scope param this grid is bound to, as `[name => value]`, or empty
     * when the definition declares no scope or the request carries no value.
     *
     * @return array<string, string>
     */
    public function getScopeParams(): array
    {
        $scope = $this->getDefinition()['dataSource']['config']['scope'] ?? null;

        if (!is_array($scope) || empty($scope['param'])) {
            return [];
        }

        $name = (string) $scope['param'];
        $value = $this->getRequest()->getParam($name);

        return ($value === null || $value === '') ? [] : [$name => (string) $value];
    }

    /**
     * URL for the "clear filters" affordance. Clearing every filter is itself
     * an explicit interaction, so this link must carry the marker even on a
     * fresh, default-seeded load — otherwise following it would look like a
     * fresh navigation and the default view would immediately re-seed its
     * filters, leaving the user no way to reach an unfiltered grid.
     */
    public function getClearFiltersUrl(): string
    {
        return $this->getGridUrl(['filters' => null, self::VIEW_APPLIED_PARAM => 1]);
    }

    /**
     * True when the current request already carries the explicit-interaction
     * marker (see VIEW_APPLIED_PARAM) — i.e. this is a client-initiated
     * navigation (or a server-rendered link that carried the marker forward),
     * not a fresh menu navigation. getActiveFilters()/getSort()/getSortDir()/
     * getPageSize() must skip their "consult the default view" branch
     * whenever this is true: otherwise a user who explicitly clears every
     * filter (or switches to a filter-less saved view) could never see an
     * unfiltered grid, because the resulting empty/absent params would look
     * identical to a fresh load and the default view would keep re-seeding
     * itself.
     */
    private function hasExplicitViewState(): bool
    {
        return $this->getRequest()->getParam(self::VIEW_APPLIED_PARAM) !== null;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, totalCount: int, error?: bool}
     */
    private function getProviderData(): array
    {
        if (!$this->isAllowed()) {
            return ['items' => [], 'totalCount' => 0];
        }

        if ($this->providerData !== null) {
            return $this->providerData;
        }

        return $this->providerData = $this->gridDataLoader->load(
            $this->getDefinition(),
            $this->getRequest(),
            $this->getPage(),
            $this->getPageSize(),
            $this->getSort(),
            $this->getSortDir(),
            $this->getActiveFilters()
        );
    }

    /**
     * The current admin user's saved views for this grid, memoized per render.
     * Render-time lookup: returns an empty array — never throws — when there
     * is no admin user in the session, mirroring NebulaMenu's PinnedItems
     * guard.
     *
     * @return GridViewInterface[]
     */
    private function getUserViews(): array
    {
        if ($this->userViews !== null) {
            return $this->userViews;
        }

        $userId = (int) ($this->authSession->getUser()?->getId() ?? 0);
        if ($userId === 0) {
            return $this->userViews = [];
        }

        return $this->userViews = $this->gridViewRepository->getListForUser($userId, $this->getGridId());
    }

    /**
     * The current user's default view for this grid, or null when none of
     * their saved views is marked default (or they have none at all).
     */
    private function getDefaultView(): ?GridViewInterface
    {
        foreach ($this->getUserViews() as $view) {
            if ($view->getIsDefault()) {
                return $view;
            }
        }

        return null;
    }

    /**
     * The default view's `filters` map (config.filters), each value cast to
     * string, or null when there is no default view, or its config has no
     * non-empty filters map. Malformed config JSON decodes to null and is
     * treated the same as "no filters" — it never crashes the render.
     *
     * @return array<string, string>|null
     */
    private function getDefaultViewFilters(): ?array
    {
        $filters = $this->getDefaultViewConfig()['filters'] ?? null;

        if (!is_array($filters) || $filters === []) {
            return null;
        }

        return array_map(static fn (mixed $v): string => (string) $v, $filters);
    }

    /**
     * The current user's default view's config, json-decoded once and
     * memoized (getSort/getSortDir/getPageSize/getActiveFilters each consult
     * it, so it must not be re-parsed per accessor). Null when there is no
     * default view, or its config JSON isn't a valid array — never crashes
     * the render.
     *
     * @return array<string, mixed>|null
     */
    private function getDefaultViewConfig(): ?array
    {
        if ($this->defaultViewConfigLoaded) {
            return $this->defaultViewConfig;
        }

        $decoded = json_decode((string) $this->getDefaultView()?->getConfig(), true);
        $this->defaultViewConfigLoaded = true;

        return $this->defaultViewConfig = is_array($decoded) ? $decoded : null;
    }
}
