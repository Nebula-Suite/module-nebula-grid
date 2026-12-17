<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Renderer\Column;

use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Component\Model\PhtmlRenderer;
use Nebula\Grid\Renderer\Column\ActionsRenderer;

class ActionsRendererTest extends TestCase
{
    public function testToViewDataBuildsInterpolatedActions(): void
    {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnArgument(0);

        $renderer = new ActionsRenderer(
            $this->createStub(Escaper::class),
            $url,
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $this->createStub(ObjectManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $column = [
            'actions' => [
                ['label' => 'Edit', 'url' => '/admin/thing/{{id}}/edit'],
                ['label' => 'Delete', 'url' => '/admin/thing/{{id}}/delete'],
                ['label' => 'View', 'url' => '/admin/thing/{{id}}/view'],
            ],
        ];
        $item = ['id' => 99];

        $result = $this->invokeToViewData($renderer, $column, 'actions', $item);

        $this->assertCount(3, $result['actions']);
        $this->assertSame('Edit', $result['actions'][0]['label']);
        $this->assertSame(['edit', 'other', 'view'], array_column($result['actions'], 'kind'));
        $this->assertSame('/admin/thing/99/edit', $result['actions'][0]['url']);
        $this->assertSame('/admin/thing/99/delete', $result['actions'][1]['url']);
    }

    public function testTwoActionColumnsOfOneClassKeepTheirOwnNamesAndIdentifiers(): void
    {
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->exactly(2))->method('create')->willReturnCallback(
            static fn (string $class, array $args): object => new class ($args['data']) {
                public function __construct(private array $config)
                {}
                public function prepareDataSource(array $data): array
                {
                    $row = &$data['data']['items'][0];
                    $row[$this->config['name']] = ['edit' => [
                        'href' => '/edit/' . $row[$this->config['indexField']], 'label' => 'Edit',
                    ]];
                    return $data;
                }
            }
        );
        $renderer = new ActionsRenderer(
            $this->createStub(Escaper::class),
            $this->createStub(UrlInterface::class),
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $om,
            $this->createStub(LoggerInterface::class)
        );
        $row = ['id' => 1, 'other_id' => 2];
        foreach (['actions' => ['id', '/edit/1'], 'other_actions' => ['other_id', '/edit/2']] as $key => [$id, $url]) {
            $column = ['_magentoColumnClass' => 'Vendor\\Actions', '_actionsKey' => $key, '_indexField' => $id];
            self::assertSame($url, $this->invokeToViewData($renderer, $column, $key, $row)['actions'][0]['url']);
            self::assertSame($url, $this->invokeToViewData($renderer, $column, $key, $row)['actions'][0]['url']);
        }
    }

    public function testToViewDataReturnsEmptyWhenNoActions(): void
    {
        $renderer = new ActionsRenderer(
            $this->createStub(Escaper::class),
            $this->createStub(UrlInterface::class),
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $this->createStub(ObjectManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $result = $this->invokeToViewData($renderer, [], 'actions', []);

        $this->assertSame([], $result['actions']);
    }

    /**
     * The path most listings take: the UI Component's own actions column class builds each row's
     * actions in PHP, shaped for Magento's JS grid. Its confirmation is `{title, message}`, and a
     * message may carry `${ $.$data.<field> }`, which only Magento's Knockout template fills in.
     * `actions.phtml` translates `confirm` as a string, so passing the object through failed every
     * bridged grid that had rows ("Array to string conversion"). A delete marked `post` has to stay a
     * POST, and an action Magento marks hidden must not render.
     */
    public function testActionsFromAMagentoColumnClassAreMappedTheWayMagentoRendersThem(): void
    {
        $column = [
            '_magentoColumnClass' => 'Vendor\\Blog\\Ui\\Component\\Listing\\Column\\PostActions',
            '_actionsKey' => 'actions',
            '_indexField' => 'post_id',
        ];
        $renderer = $this->rendererWithMagentoActions([
            'edit' => ['href' => '/admin/blog/post/edit/post_id/7/', 'label' => 'Edit'],
            'delete' => [
                'href' => '/admin/blog/post/delete/post_id/7/',
                'label' => 'Delete',
                'confirm' => ['title' => 'Delete "${ $.$data.title }"', 'message' => 'Delete the post "${ $.$data.title }"?'],
                'post' => true,
            ],
            'preview' => ['href' => '/preview/7', 'label' => 'Preview', 'hidden' => true],
        ]);

        $actions = $this->invokeToViewData($renderer, $column, 'actions', ['post_id' => 7, 'title' => 'Hello'])['actions'];

        $this->assertSame(['Edit', 'Delete'], array_column($actions, 'label'));
        $this->assertSame(['get', 'post'], array_column($actions, 'method'));
        $this->assertSame(['edit', 'other'], array_column($actions, 'kind'));
        $this->assertSame(null, $actions[0]['confirm']);
        $this->assertSame('Delete the post "Hello"?', $actions[1]['confirm']);
    }

    public function testAMagentoConfirmationWithoutAMessageFallsBackToItsTitle(): void
    {
        $renderer = $this->rendererWithMagentoActions([
            'delete' => ['href' => '/x', 'label' => 'Delete', 'confirm' => ['title' => 'Delete this record?']],
        ]);

        $actions = $this->invokeToViewData($renderer, ['_magentoColumnClass' => 'Vendor\\Actions'], 'actions', ['id' => 1])['actions'];

        $this->assertSame('Delete this record?', $actions[0]['confirm']);
    }

    public function testTranslatedMagentoEditAndViewActionsKeepTheirPresentationWithoutChangingOtherActions(): void
    {
        $renderer = $this->rendererWithMagentoActions([
            'edit' => ['href' => '/record/edit/id/7/', 'label' => 'Bearbeiten'],
            'view' => ['href' => '/record/view/id/7/', 'label' => 'Ansehen'],
            'delete' => ['href' => '/record/delete/id/7/', 'label' => 'Löschen', 'post' => true],
        ]);

        $actions = $this->invokeToViewData($renderer, ['_magentoColumnClass' => 'Vendor\\Actions'], 'actions', ['id' => 7])['actions'];

        $this->assertSame(['edit', 'view', 'other'], array_column($actions, 'kind'));
        $this->assertSame(['Bearbeiten', 'Ansehen', 'Löschen'], array_column($actions, 'label'));
        $this->assertSame(['get', 'get', 'post'], array_column($actions, 'method'));
    }

    /**
     * @param array<string, array<string, mixed>> $magentoActions actions the column class attaches to every row
     */
    private function rendererWithMagentoActions(array $magentoActions): ActionsRenderer
    {
        $magentoColumn = new class ($magentoActions) {
            /**
             * @param array<string, array<string, mixed>> $actions
             */
            public function __construct(private readonly array $actions)
            {
            }

            /**
             * @param array<string, mixed> $dataSource
             * @return array<string, mixed>
             */
            public function prepareDataSource(array $dataSource): array
            {
                foreach ($dataSource['data']['items'] as $index => $row) {
                    $dataSource['data']['items'][$index]['actions'] = $this->actions;
                }

                return $dataSource;
            }
        };
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($magentoColumn);

        return new ActionsRenderer(
            $this->createStub(Escaper::class),
            $this->createStub(UrlInterface::class),
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $objectManager,
            $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * @param array<string, mixed> $column
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function whenProvider(): array
    {
        return [
            'in lists the status that shows it' => [['field' => 'status', 'in' => ['draft', 'failed']], ['Edit', 'Cancel']],
            'in misses the status' => [['field' => 'status', 'in' => ['live']], ['Edit']],
            'notIn hides a listed status' => [['field' => 'status', 'notIn' => ['draft']], ['Edit']],
            'notIn shows an unlisted status' => [['field' => 'status', 'notIn' => ['live']], ['Edit', 'Cancel']],
            'numbers compare as strings' => [['field' => 'level', 'in' => [2]], ['Edit', 'Cancel']],
            'missing field is the empty string' => [['field' => 'nope', 'in' => ['draft']], ['Edit']],
            'condition without in or notIn hides' => [['field' => 'status'], ['Edit']],
            'condition without field hides' => [['in' => ['draft']], ['Edit']],
        ];
    }

    /**
     * @param array<string, mixed> $when
     * @param list<string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('whenProvider')]
    public function testWhenFiltersActionsPerRow(array $when, array $expected): void
    {
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnArgument(0);
        $renderer = new ActionsRenderer(
            $this->createStub(Escaper::class),
            $url,
            $this->createStub(LayoutInterface::class),
            new PhtmlRenderer(),
            $this->createStub(ObjectManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );
        $column = ['actions' => [
            ['id' => 'edit', 'label' => 'Edit', 'url' => 'r/edit/{{id}}'],
            ['id' => 'cancel', 'label' => 'Cancel', 'url' => 'r/cancel/{{id}}', 'when' => $when],
        ]];

        $result = $this->invokeToViewData($renderer, $column, 'actions', ['id' => 5, 'status' => 'draft', 'level' => 2]);

        $this->assertSame($expected, array_column($result['actions'], 'label'));
    }

    private function invokeToViewData(ActionsRenderer $renderer, array $column, string $key, array $item): array
    {
        $reflection = new \ReflectionMethod($renderer, 'toViewData');

        /** @var array<string, mixed> $data */
        $data = $reflection->invoke($renderer, $column, $key, $item);

        return $data;
    }
}
