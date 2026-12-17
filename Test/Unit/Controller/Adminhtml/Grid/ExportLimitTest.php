<?php

declare(strict_types=1);

namespace Nebula\Grid\Test\Unit\Controller\Adminhtml\Grid;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Model\Authorization\DefinitionAccessControl;
use Nebula\Component\Model\DataProviderResolver;
use Nebula\Grid\Controller\Adminhtml\Grid\Export;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ExportLimitTest extends TestCase
{
    public function testIncompleteProviderResultReturnsAnErrorAndNeverCreatesAPartialDownload(): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed =>
            $key === 'grid_id' ? 'limited' : $default);
        $resolver = $this->createStub(DefinitionResolverInterface::class);
        $resolver->method('resolve')->willReturn(['dataSource' => ['provider' => 'test']]);
        $access = $this->createStub(DefinitionAccessControl::class);
        $access->method('isAllowed')->willReturn(true);
        $provider = $this->createStub(DataProviderResolver::class);
        $provider->method('fetch')->willReturn(['items' => [['id' => 1]], 'totalCount' => 2]);
        $result = $this->createMock(Json::class);
        $result->expects($this->once())->method('setHttpResponseCode')->with(422)->willReturnSelf();
        $result->expects($this->once())->method('setData')->with($this->callback(
            static fn (array $data): bool => str_contains($data['error'] ?? '', 'Apply filters')
        ))->willReturnSelf();
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);
        $files = $this->createMock(FileFactory::class);
        $files->expects($this->never())->method('create');
        $controller = (new \ReflectionClass(Export::class))->newInstanceWithoutConstructor();
        foreach (
            ['definitionResolver' => $resolver, 'dataProviderResolver' => $provider, 'jsonFactory' => $factory,
            'fileFactory' => $files, 'definitionAccessControl' => $access, 'logger' => $this->createStub(LoggerInterface::class)] as $key => $value
        ) {
            (new \ReflectionProperty(Export::class, $key))->setValue($controller, $value);
        }
        (new \ReflectionProperty(\Magento\Framework\App\Action\AbstractAction::class, '_request'))->setValue($controller, $request);
        self::assertSame($result, $controller->execute());
    }
}
