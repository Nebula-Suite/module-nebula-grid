<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Renderer\Column;

use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Framework\View\LayoutInterface;
use PHPUnit\Framework\TestCase;
use Nebula\Component\Api\V1\SnippetResolverInterface;
use Nebula\Component\Model\PhtmlRenderer;
use Nebula\Component\Model\RendererPool;
use Nebula\Component\Model\SnippetViewModelRegistry;
use Nebula\Grid\Renderer\Column\BadgeRenderer;
use Nebula\Grid\Renderer\Column\BooleanRenderer;
use Nebula\Grid\Renderer\Column\SnippetRenderer;

class SnippetRendererTest extends TestCase
{
    /**
     * @param array<string, mixed> $snippet
     * @param array<string, mixed>|null $captured
     */
    private function renderer(array $snippet, ?ArgumentInterface $viewModel, ?array &$captured): SnippetRenderer
    {
        $resolver = $this->createStub(SnippetResolverInterface::class);
        $resolver->method('resolve')->willReturn($snippet);

        $registry = $this->createStub(SnippetViewModelRegistry::class);
        $registry->method('get')->willReturn($viewModel);

        $phtml = $this->createStub(PhtmlRenderer::class);
        $phtml->method('render')->willReturnCallback(
            static function ($layout, string $template, array $data) use (&$captured): string {
                $captured = $data;

                return 'rendered';
            }
        );

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn ($value) => htmlspecialchars($value));
        $url = $this->createStub(UrlInterface::class);
        $layout = $this->createStub(LayoutInterface::class);

        return new SnippetRenderer(
            $escaper,
            $url,
            $layout,
            $phtml,
            $resolver,
            $registry,
            new RendererPool(columnRenderers: [
                'boolean' => new BooleanRenderer($escaper, $url, $layout, $phtml),
                'badge' => new BadgeRenderer($escaper, $url, $layout, $phtml),
            ])
        );
    }

    /**
     * The bug this pins: only the form's SectionRenderer used to consult the
     * registry, so a snippet shared between a grid column and a form section
     * got its ViewModel in one place and not the other. `theme_preview` is
     * shared that way and the grid threw.
     */
    public function testTheSnippetsRegisteredViewModelReachesTheTemplate(): void
    {
        $viewModel = $this->createStub(ArgumentInterface::class);
        $captured = null;
        $renderer = $this->renderer(
            ['template' => 'Nebula_Store::snippet/theme_preview.phtml'],
            $viewModel,
            $captured
        );

        $renderer->render(
            ['renderer' => 'snippet.theme_preview'],
            'preview_image',
            ['theme_id' => 3, 'preview_image' => 'p.jpeg']
        );

        $this->assertSame($viewModel, $captured['view_model']);
    }

    public function testASnippetWithNoRegisteredViewModelPassesNull(): void
    {
        $captured = null;
        $renderer = $this->renderer(
            ['template' => 'Nebula_Theme::snippet/plain.phtml'],
            null,
            $captured
        );

        $renderer->render(['renderer' => 'snippet.plain'], 'k', ['k' => 'v']);

        $this->assertArrayHasKey('view_model', $captured);
        $this->assertNull($captured['view_model']);
    }

    public function testTheCellContextIsStillPassedAlongside(): void
    {
        $captured = null;
        $renderer = $this->renderer(
            ['template' => 'Nebula_Store::snippet/theme_preview.phtml'],
            $this->createStub(ArgumentInterface::class),
            $captured
        );

        $renderer->render(
            ['renderer' => 'snippet.theme_preview'],
            'preview_image',
            ['theme_id' => 3, 'preview_image' => 'p.jpeg']
        );

        $this->assertSame('preview_image', $captured['key']);
        $this->assertSame('p.jpeg', $captured['value']);
        $this->assertSame(['theme_id' => 3, 'preview_image' => 'p.jpeg'], $captured['item']);
    }

    /**
     * The half of the context this renderer shares with the form's
     * SectionRenderer, so a snippet used by both stops sniffing which caller it
     * got. `record` is the row here and the entity data there. D12.
     */
    public function testTheSharedRecordContextIsPassed(): void
    {
        $captured = null;
        $renderer = $this->renderer(
            ['template' => 'Nebula_Store::snippet/theme_preview.phtml'],
            $this->createStub(ArgumentInterface::class),
            $captured
        );

        $renderer->render(
            ['renderer' => 'snippet.theme_preview'],
            'preview_image',
            ['theme_id' => 3, 'preview_image' => 'p.jpeg']
        );

        $this->assertSame(['theme_id' => 3, 'preview_image' => 'p.jpeg'], $captured['record']);
        $this->assertSame('grid', $captured['nebula_context']);
    }

    public function testBooleanSnippetUsesTheSharedRendererForBothDatabaseValues(): void
    {
        $snippet = json_decode((string) file_get_contents(
            dirname(__DIR__, 5) . '/module-nebula-component/view/adminhtml/snippet/boolean_badge.json'
        ), true, 512, JSON_THROW_ON_ERROR);
        foreach (['0' => false, '1' => true] as $input => $expected) {
            $captured = null;
            $renderer = $this->renderer($snippet, null, $captured);
            $this->assertSame('rendered', $renderer->render(
                ['renderer' => 'snippet.boolean_badge'],
                'is_required',
                ['is_required' => (string) $input]
            ));
            $this->assertSame($expected, $captured['value']);
        }
    }

    public function testBadgeSnippetResolvesLabelsWithoutATemplate(): void
    {
        $captured = null;
        $renderer = $this->renderer([
            'type' => 'badge',
            'options' => ['2' => ['label' => 'Website', 'class' => 'warning']],
        ], null, $captured);
        $this->assertSame('rendered', $renderer->render(
            ['renderer' => 'snippet.scope_badge'],
            'scope',
            ['scope' => 2]
        ));
        $this->assertTrue($captured['has_option']);
        $this->assertSame('Website', $captured['label']);
    }

    public function testUntypedSnippetStillEscapesItsFallbackValue(): void
    {
        $captured = null;
        $renderer = $this->renderer([], null, $captured);
        $this->assertSame('&lt;b&gt;raw&lt;/b&gt;', $renderer->render(
            ['renderer' => 'snippet.plain'],
            'value',
            ['value' => '<b>raw</b>']
        ));
    }
}
