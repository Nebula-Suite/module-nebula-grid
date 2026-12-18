<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Block;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as UnitObjectManagerHelper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Model\Authorization\DefinitionAccessControl;
use Nebula\Component\Model\OptionSourceResolver;
use Nebula\Component\Model\RendererPool;
use Nebula\Grid\Api\V1\Data\GridViewInterface;
use Nebula\Grid\Api\V1\GridViewRepositoryInterface;
use Nebula\Grid\Api\V1\SystemViewRegistryInterface;
use Nebula\Grid\Block\Grid;
use Nebula\Grid\Model\ColumnLoader;
use Nebula\Grid\Model\Definition\GridDefinitionNormalizer;
use Nebula\Grid\Model\GridDataLoader;
use Nebula\Grid\Model\MassActionLoader;
use Nebula\Grid\Renderer\Column\ColumnDispatcher;
use Nebula\Component\Test\Unit\Double\AdminAuthSession;

/**
 * Task 6: Block\Grid wiring for saved views — exposes the current admin
 * user's views to the client and seeds getActiveFilters() from their
 * default view whenever the request itself carries no usable filters.
 */
class GridSavedViewsTest extends TestCase
{
    private const GRID_ID = 'product_listing';

    /** @var \Nebula\Grid\Api\V1\GridViewRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $gridViewRepository;

    /** @var \Magento\Backend\Model\Auth\Session&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $authSession;

    /** @var \Nebula\Grid\Api\V1\SystemViewRegistryInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $systemViewRegistry;

    /** @var \Magento\Framework\App\RequestInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $request;

    /** @var \Magento\Framework\UrlInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $urlBuilder;

    protected function setUp(): void
    {
        $this->gridViewRepository = $this->createMock(GridViewRepositoryInterface::class);

        // Session::getUser() is resolved via Magento\Framework\Session\SessionManager's
        // __call() magic — there is no declared getUser() anywhere in the hierarchy, only
        // an @method tag. AdminAuthSession declares it so a mock can be built against a
        // real signature; mirrors GridViewManagerTest::makeManager()'s session mock.
        $this->authSession = $this->createMock(AdminAuthSession::class);

        $this->systemViewRegistry = $this->createMock(SystemViewRegistryInterface::class);

        $this->request = $this->createMock(RequestInterface::class);
        $this->urlBuilder = $this->createMock(UrlInterface::class);
    }

    // =========================================================================
    // getActiveFilters() — default-view seeding
    // =========================================================================

    public function testGetActiveFiltersSeedsFromDefaultViewWhenRequestHasNone(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}')]);
        $this->givenRequestFilters(null);

        $block = $this->buildBlock();

        $this->assertSame(['is_active' => '1'], $block->getActiveFilters());
    }

    public function testGetActiveFiltersPrefersExplicitRequestFilterOverDefault(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}')]);
        $this->givenRequestFilters(['sku' => 'ABC']);

        $block = $this->buildBlock();

        $this->assertSame(['sku' => 'ABC'], $block->getActiveFilters());
    }

    /**
     * The undeclared-key guard judges filters against the grid's columns. This harness
     * resolves an EMPTY definition, so there are no columns to judge against — and the
     * guard must then keep the filters rather than drop them. Dropping would show more
     * rows than the admin asked for, which is worse than the stale key the guard removes.
     * Three tests below depend on this branch; this one names it so it cannot be lost.
     */
    public function testFiltersSurviveWhenTheGridDeclaresNoColumnsToJudgeThemAgainst(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenRequestFilters(['sku' => 'ABC']);

        $block = $this->buildBlock();

        $this->assertSame(['sku' => 'ABC'], $block->getActiveFilters());
    }

    public function testGetActiveFiltersDoesNotCrashWithNoSessionUser(): void
    {
        $this->givenNoLoggedInUser();
        $this->givenRequestFilters(null);

        $block = $this->buildBlock();

        $this->assertSame([], $block->getActiveFilters());
    }

    public function testGetActiveFiltersFallsBackWhenDefaultViewConfigIsMalformed(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Broken', true, 'not valid json{{{')]);
        $this->givenRequestFilters(null);

        $block = $this->buildBlock();

        $this->assertSame([], $block->getActiveFilters());
    }

    // =========================================================================
    // getSort() / getSortDir() / getPageSize() — default-view seeding
    //
    // FIX 1: the default view must seed the RENDERED DATA (sort/pageSize/
    // filters), not just the filter boxes. Precedence mirrors
    // getActiveFilters(): explicit request param wins, else the default
    // view's value, else the definition default.
    // =========================================================================

    public function testDefaultViewSeedsSortSortDirAndPageSizeWhenRequestHasNoExplicitValues(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"filters":{"is_active":"1"},"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams([]);

        $block = $this->buildBlock();

        $this->assertSame('created_at', $block->getSort());
        $this->assertSame('desc', $block->getSortDir());
        $this->assertSame(50, $block->getPageSize());
    }

    public function testExplicitRequestParamsOverrideTheDefaultViewsSortSortDirAndPageSize(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams(['sort' => 'name', 'dir' => 'asc', 'pageSize' => 10]);

        $block = $this->buildBlock();

        $this->assertSame('name', $block->getSort());
        $this->assertSame('asc', $block->getSortDir());
        $this->assertSame(10, $block->getPageSize());
    }

    // =========================================================================
    // Explicit-interaction marker — the "sticky default" escape hatch (Fix A).
    // A user who explicitly clears every filter (or switches to a filter-less
    // saved view) must be able to see an unfiltered grid: the client stamps
    // Grid::VIEW_APPLIED_PARAM on every URL it builds, and its presence tells
    // these accessors to stop consulting the default view.
    // =========================================================================

    public function testMarkerPresentReturnsEmptyFiltersInsteadOfSeedingTheDefaultView(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}')]);
        $this->givenRequestParams([Grid::VIEW_APPLIED_PARAM => '1']);

        $block = $this->buildBlock();

        $this->assertSame([], $block->getActiveFilters());
    }

    public function testMarkerPresentUsesDefinitionDefaultsForSortSortDirAndPageSizeInsteadOfTheDefaultView(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"filters":{"is_active":"1"},"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams([Grid::VIEW_APPLIED_PARAM => '1']);

        $block = $this->buildBlock();

        // No inline_definition/resolver stub means getDefinition() resolves
        // to [] (PHPUnit's type-appropriate default for the mocked array
        // returns), so the definition defaults here are '' / 'asc' / 20 —
        // deliberately different from the default view's created_at/desc/50
        // so this test fails loudly if the marker stops short-circuiting.
        $this->assertSame('', $block->getSort());
        $this->assertSame('asc', $block->getSortDir());
        $this->assertSame(20, $block->getPageSize());
    }

    public function testMarkerAbsentStillSeedsTheDefaultViewsFiltersSortAndPageSize(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"filters":{"is_active":"1"},"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams([]);

        $block = $this->buildBlock();

        $this->assertSame(['is_active' => '1'], $block->getActiveFilters());
        $this->assertSame('created_at', $block->getSort());
        $this->assertSame('desc', $block->getSortDir());
        $this->assertSame(50, $block->getPageSize());
    }

    public function testExplicitRequestParamsWinOverTheDefaultViewEvenWithTheMarkerPresent(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"filters":{"is_active":"1"},"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams([
            Grid::VIEW_APPLIED_PARAM => '1',
            'filters' => ['sku' => 'ABC'],
            'sort' => 'name',
            'dir' => 'asc',
            'pageSize' => 10,
        ]);

        $block = $this->buildBlock();

        $this->assertSame(['sku' => 'ABC'], $block->getActiveFilters());
        $this->assertSame('name', $block->getSort());
        $this->assertSame('asc', $block->getSortDir());
        $this->assertSame(10, $block->getPageSize());
    }

    // =========================================================================
    // getGridUrl() — marker propagation (Fix A): once a request is in explicit
    // mode, every server-rendered link (pagination, sort headers, ...) must
    // carry the marker forward so the user stays in explicit mode.
    // =========================================================================

    public function testGetGridUrlIncludesTheMarkerWhenTheRequestCarriesIt(): void
    {
        $this->givenNoLoggedInUser();
        $this->givenRequestParams([Grid::VIEW_APPLIED_PARAM => '1']);

        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('*/*/*', $this->callback(
                static fn (array $params): bool => ($params[Grid::VIEW_APPLIED_PARAM] ?? null) === 1
            ))
            ->willReturn('http://example.test/admin/grid?nvViewApplied=1');

        $block = $this->buildBlock();

        $this->assertSame('http://example.test/admin/grid?nvViewApplied=1', $block->getGridUrl());
    }

    public function testGetGridUrlOmitsTheMarkerOnAFreshRequest(): void
    {
        $this->givenNoLoggedInUser();
        $this->givenRequestParams([]);

        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('*/*/*', $this->callback(
                static fn (array $params): bool => !array_key_exists(Grid::VIEW_APPLIED_PARAM, $params)
            ))
            ->willReturn('http://example.test/admin/grid');

        $block = $this->buildBlock();

        $this->assertSame('http://example.test/admin/grid', $block->getGridUrl());
    }

    public function testGetClearFiltersUrlForcesTheMarkerEvenOnAFreshRequest(): void
    {
        $this->givenNoLoggedInUser();
        $this->givenRequestParams([]);

        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('*/*/*', $this->callback(
                static fn (array $params): bool =>
                    ($params[Grid::VIEW_APPLIED_PARAM] ?? null) === 1
                    && !isset($params['_query'])
            ))
            ->willReturn('http://example.test/admin/grid?nvViewApplied=1');

        $block = $this->buildBlock();

        $this->assertSame(
            'http://example.test/admin/grid?nvViewApplied=1',
            $block->getClearFiltersUrl()
        );
    }

    // =========================================================================
    // getGridUrl() — active-filter propagation (this fix): every server-built
    // link must carry the resolved active filters forward via `_query`, so
    // pagination/sort/pageSize navigation never silently drops the user's
    // filters. A 'filters' override (e.g. Clear-filters) still wins — see
    // testGetClearFiltersUrlForcesTheMarkerEvenOnAFreshRequest above.
    // =========================================================================

    public function testGetGridUrlCarriesActiveFiltersForwardOnPagination(): void
    {
        $this->givenNoLoggedInUser();
        $this->givenRequestParams([
            Grid::VIEW_APPLIED_PARAM => '1',
            'filters' => ['status' => 'processing'],
        ]);

        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('*/*/*', $this->callback(
                static fn (array $params): bool =>
                    ($params['_query']['filters'] ?? null) === ['status' => 'processing']
                    && ($params['page'] ?? null) === 2
                    && ($params[Grid::VIEW_APPLIED_PARAM] ?? null) === 1
            ))
            ->willReturn('http://example.test/admin/grid?page=2&filters%5Bstatus%5D=processing');

        $block = $this->buildBlock();

        $this->assertSame(
            'http://example.test/admin/grid?page=2&filters%5Bstatus%5D=processing',
            $block->getGridUrl(['page' => 2])
        );
    }

    public function testGetGridUrlCarriesTheDefaultViewsFiltersForwardOnAFreshLoad(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}')]);
        $this->givenRequestParams([]);

        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('*/*/*', $this->callback(
                static fn (array $params): bool => ($params['_query']['filters'] ?? null) === ['is_active' => '1']
            ))
            ->willReturn('http://example.test/admin/grid?filters%5Bis_active%5D=1');

        $block = $this->buildBlock();

        $this->assertSame(
            'http://example.test/admin/grid?filters%5Bis_active%5D=1',
            $block->getGridUrl()
        );
    }

    // =========================================================================
    // getProviderData() (via getItems()) — the default view must filter the
    // RENDERED DATA, not just the filter boxes: the loader must receive the
    // seeded getActiveFilters(), not the raw (unseeded) request.
    // =========================================================================

    public function testGetItemsPassesActiveFiltersToTheLoaderAsTheExplicitFiltersArgument(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(
            5,
            'Custom',
            true,
            '{"filters":{"is_active":"1"},"sort":{"field":"created_at","direction":"desc"},"pageSize":50}'
        )]);
        $this->givenRequestParams([]);

        $gridDataLoader = $this->createMock(GridDataLoader::class);
        $gridDataLoader->expects($this->once())
            ->method('load')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                50,
                'created_at',
                'desc',
                ['is_active' => '1']
            )
            ->willReturn(['items' => [], 'totalCount' => 0]);

        $block = $this->buildBlock(['gridDataLoader' => $gridDataLoader]);

        $this->assertSame([], $block->getItems());
    }

    // =========================================================================
    // getSavedViewsJson()
    // =========================================================================

    public function testGetSavedViewsJsonReturnsEncodedList(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}')]);
        $this->givenRequestFilters(null);

        $block = $this->buildBlock();

        $this->assertSame(
            [[
                'view_id' => 5,
                'name' => 'Active only',
                'is_default' => true,
                'config' => '{"filters":{"is_active":"1"}}',
            ]],
            json_decode($block->getSavedViewsJson(), true)
        );
    }

    public function testGetSystemViewsJsonIsEmptyWithEmptyRegistry(): void
    {
        $this->systemViewRegistry->method('getForGrid')->willReturn([]);

        $this->assertSame([], json_decode($this->buildBlock()->getSystemViewsJson(), true));
    }

    public function testGetSystemViewsJsonShapesViewsForTheClientWithoutAViewId(): void
    {
        $this->systemViewRegistry->method('getForGrid')->with(self::GRID_ID)->willReturn([
            ['key' => 'unpaid', 'label' => 'Unpaid', 'config' => ['filters' => ['status' => 'pending']]],
        ]);

        $this->assertSame(
            [['key' => 'unpaid', 'name' => 'Unpaid', 'config' => '{"filters":{"status":"pending"}}']],
            json_decode($this->buildBlock()->getSystemViewsJson(), true)
        );
    }

    public function testSystemViewsNeverBecomeSavedViewsOrTheDefault(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([]);
        $this->givenRequestFilters(null);
        $this->systemViewRegistry->method('getForGrid')->willReturn([
            ['key' => 'unpaid', 'label' => 'Unpaid', 'config' => ['filters' => ['status' => 'pending']]],
        ]);

        $block = $this->buildBlock();

        $this->assertSame([], json_decode($block->getSavedViewsJson(), true));
        $this->assertNull($block->getDefaultViewId());
        $this->assertSame([], $block->getActiveFilters());
    }

    public function testGetSavedViewsJsonIsEmptyArrayWithNoSessionUser(): void
    {
        $this->givenNoLoggedInUser();

        $block = $this->buildBlock();

        $this->assertSame('[]', $block->getSavedViewsJson());
    }

    // =========================================================================
    // getDefaultViewId()
    // =========================================================================

    public function testGetDefaultViewIdReturnsTheDefaultViewsId(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([
            $this->makeView(4, 'Not default', false, '{}'),
            $this->makeView(5, 'Active only', true, '{"filters":{"is_active":"1"}}'),
        ]);

        $block = $this->buildBlock();

        $this->assertSame(5, $block->getDefaultViewId());
    }

    public function testGetDefaultViewIdIsNullWhenNoViewIsDefault(): void
    {
        $this->givenLoggedInUser(1);
        $this->givenUserViews([$this->makeView(4, 'Not default', false, '{}')]);

        $block = $this->buildBlock();

        $this->assertNull($block->getDefaultViewId());
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function givenLoggedInUser(int $userId): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($userId);
        $this->authSession->method('getUser')->willReturn($user);
    }

    private function givenNoLoggedInUser(): void
    {
        $this->authSession->method('getUser')->willReturn(null);
        $this->gridViewRepository->expects($this->never())->method('getListForUser');
    }

    /**
     * @param GridViewInterface[] $views
     */
    private function givenUserViews(array $views): void
    {
        $this->gridViewRepository->method('getListForUser')
            ->with(1, self::GRID_ID)
            ->willReturn($views);
    }

    /**
     * @param array<string, mixed>|null $filters null simulates an absent request param.
     */
    private function givenRequestFilters(?array $filters): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'filters' ? ($filters ?? $default) : $default
        );
    }

    /**
     * @param array<string, mixed> $params Explicit request param values, keyed by
     *      param name. Any key not present here simulates an absent param — the
     *      mock returns the caller's own $default, mirroring a real Request.
     */
    private function givenRequestParams(array $params): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => array_key_exists($key, $params) ? $params[$key] : $default
        );
    }

    private function makeView(int $viewId, string $name, bool $isDefault, string $config): GridViewInterface&MockObject
    {
        $view = $this->createMock(GridViewInterface::class);
        $view->method('getViewId')->willReturn($viewId);
        $view->method('getName')->willReturn($name);
        $view->method('getIsDefault')->willReturn($isDefault);
        $view->method('getConfig')->willReturn($config);

        return $view;
    }

    /**
     * @param array<string, mixed> $overrides Constructor args that replace the
     *      defaults below (e.g. a pre-configured gridDataLoader mock).
     */
    private function buildBlock(array $overrides = []): Grid
    {
        $definitionResolver = $this->createStub(DefinitionResolverInterface::class);
        $optionSourceResolver = $this->createStub(OptionSourceResolver::class);
        $gridDataLoader = $this->createStub(GridDataLoader::class);
        $columnDispatcher = $this->createStub(ColumnDispatcher::class);
        $formKey = $this->createStub(FormKey::class);
        $appState = $this->createStub(State::class);
        $appState->method('getMode')->willReturn(State::MODE_DEVELOPER);
        $gridDefinitionNormalizer = $this->createStub(GridDefinitionNormalizer::class);
        $definitionAccessControl = $this->createStub(DefinitionAccessControl::class);
        $definitionAccessControl->method('isAllowed')->willReturn(true);

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        $escaper->method('escapeUrl')->willReturnArgument(0);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getUrlBuilder')->willReturn($this->urlBuilder);
        $context->method('getEscaper')->willReturn($escaper);

        $helper = new UnitObjectManagerHelper($this);

        return $helper->getObject(Grid::class, array_merge([
            'context' => $context,
            'definitionResolver' => $definitionResolver,
            'formKey' => $formKey,
            'rendererPool' => new RendererPool([], []),
            'columnDispatcher' => $columnDispatcher,
            'columnLoader' => new ColumnLoader($optionSourceResolver),
            'massActionLoader' => new MassActionLoader($optionSourceResolver, $appState),
            'gridDataLoader' => $gridDataLoader,
            'gridDefinitionNormalizer' => $gridDefinitionNormalizer,
            'definitionAccessControl' => $definitionAccessControl,
            'gridViewRepository' => $this->gridViewRepository,
            'authSession' => $this->authSession,
            'systemViewRegistry' => $this->systemViewRegistry,
            'data' => ['grid_id' => self::GRID_ID],
        ], $overrides));
    }
}
