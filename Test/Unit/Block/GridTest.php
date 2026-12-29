<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Block;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Escaper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as UnitObjectManagerHelper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Model\Authorization\DefinitionAccessControl;
use Nebula\Component\Model\OptionSourceResolver;
use Nebula\Component\Model\RendererPool;
use Nebula\Grid\Block\Grid;
use Nebula\Grid\Model\ColumnLoader;
use Nebula\Grid\Model\Definition\GridDefinitionNormalizer;
use Nebula\Grid\Model\GridDataLoader;
use Nebula\Grid\Model\MassActionLoader;
use Nebula\Grid\Renderer\Column\ColumnDispatcher;

class GridTest extends TestCase
{
    /** @var \Nebula\Component\Api\V1\DefinitionResolverInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $definitionResolver;

    /** @var \Nebula\Component\Model\OptionSourceResolver&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $optionSourceResolver;

    /** @var \Nebula\Grid\Model\GridDataLoader&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $gridDataLoader;

    /** @var \Nebula\Grid\Renderer\Column\ColumnDispatcher&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $columnDispatcher;

    /** @var \Nebula\Grid\Model\Definition\GridDefinitionNormalizer&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $gridDefinitionNormalizer;

    /** @var \Nebula\Component\Model\Authorization\DefinitionAccessControl&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $definitionAccessControl;

    /** @var \Magento\Framework\Data\Form\FormKey&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $formKey;

    /** @var \Magento\Framework\App\RequestInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $request;

    /** @var \Magento\Framework\UrlInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $urlBuilder;

    /** @var \Magento\Framework\App\State&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $appState;

    /** @var \Magento\Framework\AuthorizationInterface&\PHPUnit\Framework\MockObject\MockObject */
    private MockObject $authorization;

    private Grid $block;

    /** @var array<string, mixed> */
    private array $fixture;

    private bool $allowed = true;

    protected function setUp(): void
    {
        $this->fixture = $this->loadFixture('product_listing.json');

        $this->definitionResolver = $this->createMock(DefinitionResolverInterface::class);
        $this->optionSourceResolver = $this->createMock(OptionSourceResolver::class);
        $this->gridDataLoader = $this->createMock(GridDataLoader::class);
        $this->columnDispatcher = $this->createMock(ColumnDispatcher::class);
        $this->formKey = $this->createMock(FormKey::class);
        $this->request = $this->createMock(RequestInterface::class);
        $this->urlBuilder = $this->createMock(UrlInterface::class);
        $this->appState = $this->createMock(State::class);
        $this->appState->method('getMode')->willReturn(State::MODE_DEVELOPER);
        $this->gridDefinitionNormalizer = $this->createMock(GridDefinitionNormalizer::class);
        $this->gridDefinitionNormalizer->method('normalize')->willReturnArgument(0);
        $this->definitionAccessControl = $this->createMock(DefinitionAccessControl::class);
        $this->definitionAccessControl->method('isAllowed')->willReturnCallback(fn (): bool => $this->allowed);
        $this->authorization = $this->createMock(AuthorizationInterface::class);

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        $escaper->method('escapeUrl')->willReturnArgument(0);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getUrlBuilder')->willReturn($this->urlBuilder);
        $context->method('getEscaper')->willReturn($escaper);

        $rendererPool = new RendererPool([], []);

        $columnLoader = new ColumnLoader($this->optionSourceResolver);

        $helper = new UnitObjectManagerHelper($this);
        $this->block = $helper->getObject(Grid::class, [
            'context' => $context,
            'definitionResolver' => $this->definitionResolver,
            'formKey' => $this->formKey,
            'rendererPool' => $rendererPool,
            'columnDispatcher' => $this->columnDispatcher,
            'columnLoader' => $columnLoader,
            'massActionLoader' => new MassActionLoader($this->optionSourceResolver, $this->appState),
            'gridDataLoader' => $this->gridDataLoader,
            'gridDefinitionNormalizer' => $this->gridDefinitionNormalizer,
            'definitionAccessControl' => $this->definitionAccessControl,
            'authorization' => $this->authorization,
            'data' => ['grid_id' => 'product_listing'],
        ]);

        $this->definitionResolver->method('resolve')
            ->with('grid', 'product_listing')
            ->willReturn($this->fixture);
    }

    public function testDeniedComponentDoesNotRenderOrLoadItsProvider(): void
    {
        $this->allowed = false;
        $block = $this->block;
        $this->gridDataLoader->expects($this->never())->method('load');
        self::assertSame([], $block->getItems());
        self::assertSame(0, $block->getTotalCount());
        self::assertSame('', $block->toHtml());
    }

    // =========================================================================
    // Identity & definition
    // =========================================================================

    public function testGetGridIdReturnsConfiguredId(): void
    {
        $this->assertSame('product_listing', $this->block->getGridId());
    }

    public function testGetDefinitionDelegatesToResolver(): void
    {
        $this->assertSame($this->fixture, $this->block->getDefinition());
    }

    public function testGetDefinitionIsCachedAcrossCalls(): void
    {
        $this->definitionResolver->expects($this->once())
            ->method('resolve')
            ->willReturn($this->fixture);

        $this->block->getDefinition();
        $this->block->getDefinition();
        $this->block->getDefinition();
    }

    // =========================================================================
    // Columns — count, order, filter resolution
    // =========================================================================

    public function testGetColumnsReturnsAllDefinedColumns(): void
    {
        $columns = $this->block->getColumns();

        $this->assertCount(6, $columns);
        $this->assertArrayHasKey('entity_id', $columns);
        $this->assertArrayHasKey('name', $columns);
        $this->assertArrayHasKey('actions', $columns);
    }

    public function testGetColumnsSortsByPositionAscending(): void
    {
        $columns = $this->block->getColumns();
        $keys = array_keys($columns);

        $this->assertSame(
            ['entity_id', 'name', 'sku', 'price', 'status', 'actions'],
            $keys,
            'Columns must come back ordered by the "position" key ascending'
        );
    }

    public function testGetColumnsSkipsFilterOptionsSourceWhenEmpty(): void
    {
        // No column in the fixture declares filterOptionsSource, so the
        // option-source resolver must not be invoked.
        $this->optionSourceResolver->expects($this->never())->method('toLabelMap');

        $this->block->getColumns();
    }

    // =========================================================================
    // Settings — page sizes, sort, mass actions
    // =========================================================================

    public function testGetPageSizeDefaultsToDefinition(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );

        $this->assertSame(25, $this->block->getPageSize());
    }

    public function testGetPageSizeHonorsRequestOverride(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'pageSize' ? 50 : $default
        );

        $this->assertSame(50, $this->block->getPageSize());
    }

    public function testGetPageSizesReturnsConfiguredSizes(): void
    {
        $this->assertSame([10, 25, 50, 100], $this->block->getPageSizes());
    }

    public function testGetPageIsAtLeastOne(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'page' ? 0 : $default
        );

        $this->assertSame(1, $this->block->getPage());
    }

    public function testGetSortUsesDefinitionDefault(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );

        $this->assertSame('entity_id', $this->block->getSort());
        $this->assertSame('desc', $this->block->getSortDir());
    }

    public function testGetSortDirFallsBackToAscForInvalidValue(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'dir' ? 'sideways' : $default
        );

        $this->assertSame('asc', $this->block->getSortDir());
    }

    public function testHasMassActionsIsTrueWhenConfigured(): void
    {
        $this->assertTrue($this->block->hasMassActions());
        $this->assertCount(1, $this->block->getMassActions());
    }

    public function testGetButtonsReturnsEmptyWhenNoneConfigured(): void
    {
        // The product_listing fixture declares no settings.buttons.
        $this->assertSame([], $this->block->getButtons());
    }

    public function testGetButtonsReturnsConfiguredButtons(): void
    {
        $buttons = [
            ['label' => 'Flush Magento Cache', 'url' => 'adminhtml/cache/flushSystem', 'variant' => 'secondary'],
            ['label' => 'Flush Cache Storage', 'url' => 'adminhtml/cache/flushAll', 'variant' => 'danger', 'confirm' => 'Sure?'],
        ];

        $resolver = $this->createMock(DefinitionResolverInterface::class);
        $resolver->method('resolve')
            ->with('grid', 'cache_management')
            ->willReturn(['settings' => ['buttons' => $buttons]]);

        $helper = new UnitObjectManagerHelper($this);
        $block = $helper->getObject(Grid::class, [
            'context' => $this->createConfiguredContext(),
            'definitionResolver' => $resolver,
            'formKey' => $this->formKey,
            'rendererPool' => new RendererPool([], []),
            'columnDispatcher' => $this->columnDispatcher,
            'columnLoader' => new ColumnLoader($this->optionSourceResolver),
            'massActionLoader' => new MassActionLoader($this->optionSourceResolver, $this->appState),
            'gridDataLoader' => $this->gridDataLoader,
            'gridDefinitionNormalizer' => $this->gridDefinitionNormalizer,
            'definitionAccessControl' => $this->definitionAccessControl,
            'data' => ['grid_id' => 'cache_management'],
        ]);

        $this->assertSame($buttons, $block->getButtons());
    }

    public function testGetButtonsReturnsEmptyArrayWhenNotArray(): void
    {
        $resolver = $this->createMock(DefinitionResolverInterface::class);
        $resolver->method('resolve')
            ->with('grid', 'cache_management')
            ->willReturn(['settings' => ['buttons' => 'garbage']]);

        $helper = new UnitObjectManagerHelper($this);
        $block = $helper->getObject(Grid::class, [
            'context' => $this->createConfiguredContext(),
            'definitionResolver' => $resolver,
            'formKey' => $this->formKey,
            'rendererPool' => new RendererPool([], []),
            'columnDispatcher' => $this->columnDispatcher,
            'columnLoader' => new ColumnLoader($this->optionSourceResolver),
            'massActionLoader' => new MassActionLoader($this->optionSourceResolver, $this->appState),
            'gridDataLoader' => $this->gridDataLoader,
            'gridDefinitionNormalizer' => $this->gridDefinitionNormalizer,
            'definitionAccessControl' => $this->definitionAccessControl,
            'data' => ['grid_id' => 'cache_management'],
        ]);

        $this->assertSame([], $block->getButtons());
    }

    public function testHasLoadErrorFollowsTheProviderFlag(): void
    {
        $this->setProviderData(['items' => [], 'totalCount' => 0]);
        $this->assertFalse($this->block->hasLoadError());

        $this->setProviderData(['items' => [], 'totalCount' => 0, 'error' => true]);
        $this->assertTrue($this->block->hasLoadError());
    }

    public function testGetErrorStateHasTitleDescriptionAndRetry(): void
    {
        $state = $this->block->getErrorState();

        $this->assertSame(['title', 'description', 'retry'], array_keys($state));
        $this->assertNotSame('', $state['retry']);
    }

    public function testGetEmptyStateFallsBackToTheGenericCopy(): void
    {
        // The product_listing fixture declares no settings.emptyState.
        $this->assertSame(
            [
                'title' => 'No records found',
                'description' => 'Try adjusting your search or filter criteria',
            ],
            $this->block->getEmptyState()
        );
    }

    public function testGetEmptyStateUsesTheDeclaredCopy(): void
    {
        $resolver = $this->createMock(DefinitionResolverInterface::class);
        $resolver->method('resolve')
            ->with('grid', 'cache_management')
            ->willReturn([
                'settings' => [
                    'emptyState' => ['title' => 'Nobody is online', 'description' => 'Page views are not recorded.'],
                ],
            ]);

        $helper = new UnitObjectManagerHelper($this);
        $block = $helper->getObject(Grid::class, [
            'context' => $this->createConfiguredContext(),
            'definitionResolver' => $resolver,
            'formKey' => $this->formKey,
            'rendererPool' => new RendererPool([], []),
            'columnDispatcher' => $this->columnDispatcher,
            'columnLoader' => new ColumnLoader($this->optionSourceResolver),
            'massActionLoader' => new MassActionLoader($this->optionSourceResolver, $this->appState),
            'gridDataLoader' => $this->gridDataLoader,
            'gridDefinitionNormalizer' => $this->gridDefinitionNormalizer,
            'definitionAccessControl' => $this->definitionAccessControl,
            'data' => ['grid_id' => 'cache_management'],
        ]);

        $this->assertSame(
            ['title' => 'Nobody is online', 'description' => 'Page views are not recorded.'],
            $block->getEmptyState()
        );
    }

    // =========================================================================
    // Pagination
    // =========================================================================

    public function testGetTotalPagesCeilsCorrectly(): void
    {
        // Put a non-empty provider result on the block via reflection, so we can
        // cover getTotalCount/getTotalPages without calling out to a real provider.
        $this->setProviderData(['items' => [], 'totalCount' => 73]);

        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );

        $this->assertSame(73, $this->block->getTotalCount());
        $this->assertSame(3, $this->block->getTotalPages()); // ceil(73/25) = 3
    }

    public function testGetTotalPagesIsOneWhenPageSizeZero(): void
    {
        $this->setProviderData(['items' => [], 'totalCount' => 10]);
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'pageSize' ? 0 : $default
        );

        $this->assertSame(1, $this->block->getTotalPages());
    }

    public function testGetItemsReturnsProviderItems(): void
    {
        $items = [
            ['entity_id' => 1, 'name' => 'Foo'],
            ['entity_id' => 2, 'name' => 'Bar'],
        ];
        $this->setProviderData(['items' => $items, 'totalCount' => 2]);

        $this->assertSame($items, $this->block->getItems());
    }

    // =========================================================================
    // URLs and keys
    // =========================================================================

    public function testGetDataUrlUsesNebulaRoute(): void
    {
        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('nebula/grid/data', $this->anything())
            ->willReturn('/admin/nebula/grid/data');

        $this->assertSame('/admin/nebula/grid/data', $this->block->getDataUrl());
    }

    public function testGetExportUrlUsesNebulaRoute(): void
    {
        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('nebula/grid/export', $this->anything())
            ->willReturn('/admin/nebula/grid/export');

        $this->assertSame('/admin/nebula/grid/export', $this->block->getExportUrl());
    }

    public function testGetSaveViewUrlUsesNebulaRoute(): void
    {
        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('nebula/gridView/save', $this->anything())
            ->willReturn('/admin/nebula/gridView/save');

        $this->assertSame('/admin/nebula/gridView/save', $this->block->getSaveViewUrl());
    }

    public function testGetDeleteViewUrlUsesNebulaRoute(): void
    {
        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('nebula/gridView/delete', $this->anything())
            ->willReturn('/admin/nebula/gridView/delete');

        $this->assertSame('/admin/nebula/gridView/delete', $this->block->getDeleteViewUrl());
    }

    public function testGetSetDefaultViewUrlUsesNebulaRoute(): void
    {
        $this->urlBuilder->expects($this->once())
            ->method('getUrl')
            ->with('nebula/gridView/setDefault', $this->anything())
            ->willReturn('/admin/nebula/gridView/setDefault');

        $this->assertSame('/admin/nebula/gridView/setDefault', $this->block->getSetDefaultViewUrl());
    }

    // =========================================================================
    // Whole-row navigation (settings.rowUrl)
    // =========================================================================

    /**
     * The default since #98. A grid that states nothing and declares an Edit
     * action has already said where a row click goes, and 65 of 84 definitions
     * were declaring one while rendering an inert row.
     */
    public function testGetRowUrlBorrowsTheEditActionWithoutAnySetting(): void
    {
        $this->urlBuilder->method('getUrl')
            ->with('catalog/product/edit/id/7')
            ->willReturn('/admin/catalog/product/edit/id/7');

        $this->assertSame('/admin/catalog/product/edit/id/7', $this->block->getRowUrl(['entity_id' => '7']));
    }

    public function testGetRowUrlIsEmptyWithNoActionsColumnToBorrowFrom(): void
    {
        $this->setDefinition(['columns' => ['name' => ['label' => 'Name', 'type' => 'text']]]);
        $this->urlBuilder->expects($this->never())->method('getUrl');

        $this->assertSame('', $this->block->getRowUrl(['entity_id' => '7']));
    }

    public function testGetRowUrlFalseOptsOutOfBorrowing(): void
    {
        $this->setDefinition([
            'settings' => ['rowUrl' => false],
            'columns' => $this->fixture['columns'],
        ]);
        $this->urlBuilder->expects($this->never())->method('getUrl');

        $this->assertSame('', $this->block->getRowUrl(['entity_id' => '7']));
    }

    /**
     * A row click has to OPEN something. `download` hands over a file and
     * `markAsRead` mutates, and neither is a POST or asks for confirmation, so
     * asking only about destructiveness lets both through — which is what the
     * backup and notification grids would have done once borrowing became the
     * default.
     */
    public function testGetRowUrlSkipsAnActionThatActsRatherThanOpens(): void
    {
        $this->setDefinition([
            'columns' => [
                'actions' => [
                    'label' => '',
                    'type' => 'actions',
                    'actions' => [
                        ['label' => 'Download', 'url' => 'backup/index/download/time/{{time}}'],
                        ['label' => 'Mark as Read', 'url' => 'nebulasystem/notification/markAsRead/id/{{id}}'],
                    ],
                ],
            ],
        ]);
        $this->urlBuilder->expects($this->never())->method('getUrl');

        $this->assertSame('', $this->block->getRowUrl(['id' => '4', 'time' => '1']));
    }

    /**
     * Core spells the same idea three ways, so `detail` is matched as a
     * substring: `details` on bulk operations, `productDetail` on the review
     * report.
     */
    public function testGetRowUrlBorrowsADetailAction(): void
    {
        $this->setDefinition([
            'columns' => [
                'actions' => [
                    'label' => '',
                    'type' => 'actions',
                    'actions' => [
                        ['label' => 'Show Reviews', 'url' => 'reports/report_review/productDetail/id/{{id}}'],
                    ],
                ],
            ],
        ]);
        $this->urlBuilder->method('getUrl')
            ->with('reports/report_review/productDetail/id/4')
            ->willReturn('/admin/reports/report_review/productDetail/id/4');

        $this->assertSame(
            '/admin/reports/report_review/productDetail/id/4',
            $this->block->getRowUrl(['id' => '4'])
        );
    }

    public function testGetRowUrlInterpolatesAnExplicitTemplate(): void
    {
        $this->setDefinition(['settings' => ['rowUrl' => 'catalog/product/edit/id/{{entity_id}}']]);
        $this->urlBuilder->method('getUrl')
            ->with('catalog/product/edit/id/7')
            ->willReturn('/admin/catalog/product/edit/id/7');

        $this->assertSame('/admin/catalog/product/edit/id/7', $this->block->getRowUrl(['entity_id' => '7']));
    }

    /**
     * `rowUrl: true` means "the row's own edit action", so a grid states the
     * route once instead of keeping two copies in step.
     */
    public function testGetRowUrlTrueBorrowsTheFirstActionUrl(): void
    {
        $this->setDefinition([
            'settings' => ['rowUrl' => true],
            'columns' => $this->fixture['columns'],
        ]);
        $this->urlBuilder->method('getUrl')
            ->with('catalog/product/edit/id/7')
            ->willReturn('/admin/catalog/product/edit/id/7');

        $this->assertSame('/admin/catalog/product/edit/id/7', $this->block->getRowUrl(['entity_id' => '7']));
    }

    /**
     * A row click is accidental often enough that it must never be able to fire
     * a delete — the derivation skips POSTs and anything that asks for
     * confirmation, and takes the next safe action instead.
     */
    public function testGetRowUrlTrueSkipsDestructiveActions(): void
    {
        $this->setDefinition([
            'settings' => ['rowUrl' => true],
            'columns' => [
                'actions' => [
                    'label' => '',
                    'type' => 'actions',
                    'actions' => [
                        ['label' => 'Delete', 'url' => 'cms/block/delete/id/{{id}}', 'method' => 'post'],
                        ['label' => 'Unassign', 'url' => 'cms/block/unassign/id/{{id}}', 'confirm' => 'Sure?'],
                        ['label' => 'Edit', 'url' => 'cms/block/edit/id/{{id}}'],
                    ],
                ],
            ],
        ]);
        $this->urlBuilder->method('getUrl')
            ->with('cms/block/edit/id/4')
            ->willReturn('/admin/cms/block/edit/id/4');

        $this->assertSame('/admin/cms/block/edit/id/4', $this->block->getRowUrl(['id' => '4']));
    }

    /**
     * Nothing safe to borrow means no row link, rather than a link to '#' or to
     * whatever the first action happened to be.
     */
    public function testGetRowUrlTrueWithoutASafeActionOptsOut(): void
    {
        $this->setDefinition([
            'settings' => ['rowUrl' => true],
            'columns' => [
                'actions' => [
                    'label' => '',
                    'type' => 'actions',
                    'actions' => [
                        ['label' => 'Delete', 'url' => 'cms/block/delete/id/{{id}}', 'method' => 'post'],
                    ],
                ],
            ],
        ]);
        $this->urlBuilder->expects($this->never())->method('getUrl');

        $this->assertSame('', $this->block->getRowUrl(['id' => '4']));
    }

    // =========================================================================
    // What a row click does (settings.rowClick)
    // =========================================================================

    /**
     * A grid that says nothing opens its Edit action. Stating it in every
     * definition is the same sentence written 84 times; a grid that wants an
     * inert row says so once.
     */
    public function testRowClickDefaultsToEditWhenTheGridHasAnEditAction(): void
    {
        $this->assertSame(Grid::ROW_CLICK_EDIT, $this->block->getRowClickMode());
    }

    /**
     * Still `none` when there is genuinely nothing to open — the reports and
     * the cache and index management screens, which carry no actions column.
     */
    public function testRowClickIsNoneWhenThereIsNothingToOpen(): void
    {
        $this->setDefinition(['columns' => ['name' => ['label' => 'Name', 'type' => 'text']]]);

        $this->assertSame(Grid::ROW_CLICK_NONE, $this->block->getRowClickMode());
    }

    public function testRowClickDefaultsToEditWhenTheGridHasARowUrl(): void
    {
        $this->setDefinition(['settings' => ['rowUrl' => 'catalog/product/edit/id/{{entity_id}}']]);

        $this->assertSame(Grid::ROW_CLICK_EDIT, $this->block->getRowClickMode());
    }

    /**
     * `edit` with no `rowUrl` borrows the row's own Edit action, the same way
     * `rowUrl: true` does, so the product grid states the mode and not the route.
     */
    public function testRowClickEditBorrowsTheRowsOwnActionUrl(): void
    {
        $this->setDefinition([
            'settings' => ['rowClick' => 'edit'],
            'columns' => $this->fixture['columns'],
        ]);
        $this->urlBuilder->method('getUrl')
            ->with('catalog/product/edit/id/7')
            ->willReturn('/admin/catalog/product/edit/id/7');

        $this->assertSame(Grid::ROW_CLICK_EDIT, $this->block->getRowClickMode());
        $this->assertSame('/admin/catalog/product/edit/id/7', $this->block->getRowUrl(['entity_id' => '7']));
    }

    public function testRowClickNoneMakesTheRowInertEvenWithARowUrl(): void
    {
        $this->setDefinition([
            'settings' => ['rowClick' => 'none', 'rowUrl' => 'catalog/product/edit/id/{{entity_id}}'],
        ]);

        $this->assertSame(Grid::ROW_CLICK_NONE, $this->block->getRowClickMode());
    }

    public function testRowClickEditFallsBackToNoneWithNothingSafeToBorrow(): void
    {
        $this->setDefinition([
            'settings' => ['rowClick' => 'edit'],
            'columns' => [
                'actions' => [
                    'label' => '',
                    'type' => 'actions',
                    'actions' => [
                        ['label' => 'Delete', 'url' => 'cms/block/delete/id/{{id}}', 'method' => 'post'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(Grid::ROW_CLICK_NONE, $this->block->getRowClickMode());
    }

    /**
     * An unrecognised value is a typo, not an instruction, so it reads as if
     * the key were absent. `nebula:lint` is where a typo gets named.
     */
    public function testRowClickIgnoresAnUnknownMode(): void
    {
        $this->setDefinition([
            'settings' => ['rowClick' => 'drawer', 'rowUrl' => 'catalog/product/edit/id/{{entity_id}}'],
        ]);

        $this->assertSame(Grid::ROW_CLICK_EDIT, $this->block->getRowClickMode());
    }

    public function testRowClickSelectIsAMode(): void
    {
        $this->setDefinition(['settings' => ['rowClick' => 'select']]);

        $this->assertSame(Grid::ROW_CLICK_SELECT, $this->block->getRowClickMode());
    }

    public function testRowIdFollowsTheMassActionIdFieldByDefault(): void
    {
        $this->setDefinition(['settings' => ['massActionIdField' => 'entity_id']]);

        $this->assertSame('entity_id', $this->block->getRowIdField());
        $this->assertSame('7', $this->block->getRowId(['entity_id' => 7, 'id' => 1]));
    }

    public function testRowIdFieldOverridesTheMassActionIdField(): void
    {
        $this->setDefinition(['settings' => ['massActionIdField' => 'entity_id', 'rowIdField' => 'code']]);

        $this->assertSame('ab', $this->block->getRowId(['entity_id' => 7, 'code' => 'ab']));
    }

    public function testRowIdIsEmptyWhenTheRowHasNoSuchField(): void
    {
        $this->setDefinition([]);

        $this->assertSame('', $this->block->getRowId(['name' => 'x']));
    }

    public function testGetFormKeyDelegates(): void
    {
        $this->formKey->expects($this->once())->method('getFormKey')->willReturn('ABC123');

        $this->assertSame('ABC123', $this->block->getFormKey());
    }

    // =========================================================================
    // Filters
    // =========================================================================

    public function testGetActiveFiltersStripsEmptyValues(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                if ($key === 'filters') {
                    return ['name' => 'foo', 'sku' => '', 'status' => null];
                }
                return $default;
            }
        );

        $filters = $this->block->getActiveFilters();

        $this->assertSame(['name' => 'foo'], $filters);
    }

    /**
     * The mass-action POST always carries `filters[placeholder]=true` (#311) and a refused
     * bulk save redirects with `_current=true`, so the admin lands back on the listing holding
     * a filter key no column declares. The data side skips it, so the rows are unfiltered —
     * and a grid that calls itself filtered anyway hides the whole-collection select button,
     * offers to clear nothing, and suppresses the default view, all during a retry.
     */
    public function testGetActiveFiltersIgnoresAKeyNoColumnDeclares(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                if ($key === 'filters') {
                    return ['placeholder' => 'true'];
                }
                return $default;
            }
        );

        $this->assertSame([], $this->block->getActiveFilters());
    }

    public function testGetActiveFiltersKeepsBothHalvesOfARangeFilter(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                if ($key === 'filters') {
                    return ['price_from' => '5', 'price_to' => '50', 'placeholder' => 'true'];
                }
                return $default;
            }
        );

        $this->assertSame(
            ['price_from' => '5', 'price_to' => '50'],
            $this->block->getActiveFilters()
        );
    }

    public function testGetActiveFiltersIgnoresArrayValues(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                if ($key === 'filters') {
                    return ['name' => 'foo', 'status' => ['pending'], 'sku' => ['a' => ['b']]];
                }
                return $default;
            }
        );

        $this->assertSame(['name' => 'foo'], $this->block->getActiveFilters());
    }

    public function testGetActiveFiltersReturnsEmptyArrayWhenNotArray(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'filters' ? 'garbage' : $default
        );

        $this->assertSame([], $this->block->getActiveFilters());
    }

    public function testGetFiltersJsonSerializes(): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'filters' ? ['name' => 'foo'] : $default
        );

        $this->assertSame('{"name":"foo"}', $this->block->getFiltersJson());
    }

    // =========================================================================
    // Renderer pool integration
    // =========================================================================

    public function testGetColumnRendererComponentUsesPoolDefault(): void
    {
        $this->assertSame('nebulaColumn_badge', $this->block->getColumnRendererComponent('badge'));
    }

    public function testTranslatePassthroughReturnsString(): void
    {
        $this->assertIsString($this->block->translate('Any text'));
    }

    // =========================================================================
    // Default-hidden columns (`hiddenByDefault`)
    // =========================================================================

    public function testGetDefaultHiddenColumnsIsEmptyWhenNoneDeclared(): void
    {
        $this->assertSame([], $this->block->getDefaultHiddenColumns());
    }

    public function testGetDefaultHiddenColumnsReturnsOnlyFlaggedColumns(): void
    {
        $this->setDefinition([
            'columns' => [
                'code' => ['label' => 'Code', 'type' => 'text'],
                'fax' => ['label' => 'Fax', 'type' => 'text', 'hiddenByDefault' => true],
                'phone' => ['label' => 'Phone', 'type' => 'text', 'hiddenByDefault' => false],
            ],
        ]);

        $this->assertSame(['fax'], $this->block->getDefaultHiddenColumns());
    }

    /**
     * A column the user can never show again must not start hidden, or it is
     * gone for good — `hideable: false` wins over `hiddenByDefault`.
     */
    public function testGetDefaultHiddenColumnsSkipsUnhideableColumns(): void
    {
        $this->setDefinition([
            'columns' => [
                'code' => ['label' => 'Code', 'type' => 'text', 'hideable' => false, 'hiddenByDefault' => true],
                'fax' => ['label' => 'Fax', 'type' => 'text', 'hiddenByDefault' => true],
                'actions' => ['label' => '', 'type' => 'actions', 'hiddenByDefault' => true],
            ],
        ]);

        $this->assertSame(['fax'], $this->block->getDefaultHiddenColumns());
    }

    public function testIsAllowedDelegatesToDefinitionAccessControl(): void
    {
        $denyingControl = $this->createStub(DefinitionAccessControl::class);
        $denyingControl->method('isAllowed')->willReturn(false);

        $helper = new UnitObjectManagerHelper($this);
        $block = $helper->getObject(Grid::class, [
            'context' => $this->createConfiguredContext(),
            'definitionResolver' => $this->definitionResolver,
            'formKey' => $this->formKey,
            'rendererPool' => new RendererPool([], []),
            'columnDispatcher' => $this->columnDispatcher,
            'columnLoader' => new ColumnLoader($this->optionSourceResolver),
            'massActionLoader' => new MassActionLoader($this->optionSourceResolver, $this->appState),
            'gridDataLoader' => $this->gridDataLoader,
            'gridDefinitionNormalizer' => $this->gridDefinitionNormalizer,
            'definitionAccessControl' => $denyingControl,
            'data' => ['grid_id' => 'product_listing'],
        ]);

        $this->assertFalse($block->isAllowed());
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function loadFixture(string $name): array
    {
        $raw = file_get_contents(__DIR__ . '/../_fixtures/' . $name);
        if ($raw === false) {
            $this->fail('Unable to load fixture: ' . $name);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function setProviderData(array $data): void
    {
        $reflection = new \ReflectionClass($this->block);
        $prop = $reflection->getProperty('providerData');
        $prop->setValue($this->block, $data);
    }

    /**
     * Seed the block's memoized definition directly, bypassing the resolver, so
     * a test can exercise accessors against an arbitrary definition shape.
     *
     * @param array<string, mixed> $definition
     */
    private function setDefinition(array $definition): void
    {
        $prop = new \ReflectionProperty($this->block, 'definition');
        $prop->setValue($this->block, $definition);
    }

    // =========================================================================
    // Add-button ACL gating
    // =========================================================================

    public function testIsAddButtonAllowedWhenNoAddButton(): void
    {
        $this->setDefinition(['settings' => []]);
        $this->authorization->expects($this->never())->method('isAllowed');

        $this->assertTrue($this->block->isAddButtonAllowed());
    }

    public function testIsAddButtonAllowedWhenButtonHasNoAcl(): void
    {
        $this->setDefinition(['settings' => ['addButton' => ['label' => 'Add', 'url' => 'a/b/c']]]);
        $this->authorization->expects($this->never())->method('isAllowed');

        $this->assertTrue($this->block->isAddButtonAllowed());
    }

    public function testIsAddButtonAllowedWhenAclGranted(): void
    {
        $this->setDefinition(['settings' => ['addButton' => ['label' => 'Add', 'url' => 'a/b/c', 'acl' => 'Magento_Sales::create']]]);
        $this->authorization->expects($this->once())
            ->method('isAllowed')
            ->with('Magento_Sales::create')
            ->willReturn(true);

        $this->assertTrue($this->block->isAddButtonAllowed());
    }

    public function testIsAddButtonNotAllowedWhenAclDenied(): void
    {
        $this->setDefinition(['settings' => ['addButton' => ['label' => 'Add', 'url' => 'a/b/c', 'acl' => 'Magento_Sales::create']]]);
        $this->authorization->expects($this->once())
            ->method('isAllowed')
            ->with('Magento_Sales::create')
            ->willReturn(false);

        $this->assertFalse($this->block->isAddButtonAllowed());
    }

    public function testGetButtonsHidesButtonWhenAclDenied(): void
    {
        $this->setDefinition(['settings' => ['buttons' => [
            ['label' => 'Open', 'url' => 'a/b/c'],
            ['label' => 'Flush', 'url' => 'a/b/d', 'acl' => 'Magento_Backend::flush_cache_storage'],
        ]]]);
        $this->authorization->expects($this->once())
            ->method('isAllowed')
            ->with('Magento_Backend::flush_cache_storage')
            ->willReturn(false);

        $this->assertSame([['label' => 'Open', 'url' => 'a/b/c']], $this->block->getButtons());
    }

    public function testGetButtonsKeepsButtonWhenAclGranted(): void
    {
        $buttons = [['label' => 'Flush', 'url' => 'a/b/d', 'acl' => 'Magento_Backend::flush_cache_storage']];
        $this->setDefinition(['settings' => ['buttons' => $buttons]]);
        $this->authorization->expects($this->once())
            ->method('isAllowed')
            ->with('Magento_Backend::flush_cache_storage')
            ->willReturn(true);

        $this->assertSame($buttons, $this->block->getButtons());
    }

    private function createConfiguredContext(): Context
    {
        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        $escaper->method('escapeUrl')->willReturnArgument(0);

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getUrlBuilder')->willReturn($this->urlBuilder);
        $context->method('getEscaper')->willReturn($escaper);

        return $context;
    }
}
