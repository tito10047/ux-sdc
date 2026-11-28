<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\UX\Sdc\Debug\SetupInspector;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\TestComponent;

/**
 * Without `component_namespace`, the namespace composer.json maps to the
 * component directory is used; the configured one always wins.
 */
final class SdcExtensionComponentNamespaceTest extends TestCase
{
    private const NAMESPACE = 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Component\\';

    private string $projectDir;

    private string $componentsDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ux_sdc_namespace_' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->projectDir);
        // Committed fixtures, mapped by an absolute path.
        $this->componentsDir = (string) realpath(__DIR__ . '/../../Integration/Fixtures/Component');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testDerivesTheNamespaceFromComposerJson(): void
    {
        $this->writeComposerJson([self::NAMESPACE => $this->componentsDir . '/']);

        $container = $this->load([]);

        $this->assertSame(self::NAMESPACE, $container->getParameter('ux_sdc.component_namespace'));
        $this->assertTrue($container->hasDefinition(TestComponent::class), 'The classes of the directory are registered.');
        $this->assertSame('composer.json', $container->getDefinition(SetupInspector::class)->getArgument('$componentNamespaceSource'));
        $this->assertContainsEquals(new FileResource($this->projectDir . '/composer.json'), $container->getResources(), 'A change of composer.json rebuilds the container.');
    }

    public function testThePrependedTwigComponentDefaultsUseTheDerivedNamespace(): void
    {
        $this->writeComposerJson([self::NAMESPACE => $this->componentsDir . '/']);

        $container = $this->container();
        $container->prependExtensionConfig('ux_sdc', ['ux_components_dir' => $this->componentsDir]);
        (new SdcExtension())->prepend($container);

        $this->assertSame([['defaults' => [self::NAMESPACE => ['template_directory' => '']]]], $container->getExtensionConfig('twig_component'));
    }

    public function testTheConfiguredNamespaceWins(): void
    {
        $this->writeComposerJson(['Other\\' => $this->componentsDir . '/']);

        $container = $this->load(['component_namespace' => self::NAMESPACE]);

        $this->assertSame(self::NAMESPACE, $container->getParameter('ux_sdc.component_namespace'));
        $this->assertSame('config', $container->getDefinition(SetupInspector::class)->getArgument('$componentNamespaceSource'));
    }

    public function testFalseDerivesNothing(): void
    {
        $this->writeComposerJson([self::NAMESPACE => $this->componentsDir . '/']);

        $container = $this->load(['component_namespace' => false]);

        $this->assertNull($container->getParameter('ux_sdc.component_namespace'));
        $this->assertFalse($container->hasDefinition(TestComponent::class));
        $this->assertSame('config', $container->getDefinition(SetupInspector::class)->getArgument('$componentNamespaceSource'));
    }

    public function testWithoutAMappingThereIsNoNamespace(): void
    {
        $this->writeComposerJson(['App\\' => 'src/']);

        $container = $this->load([]);

        $this->assertNull($container->getParameter('ux_sdc.component_namespace'));
        $this->assertFalse($container->hasDefinition(TestComponent::class));
        $this->assertNull($container->getDefinition(SetupInspector::class)->getArgument('$componentNamespaceSource'));
    }

    public function testTheCreationOfComposerJsonIsTracked(): void
    {
        $container = $this->load([]);

        $this->assertNull($container->getParameter('ux_sdc.component_namespace'));
        $this->assertContainsEquals(new FileExistenceResource($this->projectDir . '/composer.json'), $container->getResources());
    }

    /**
     * @param array<string, string> $psr4
     */
    private function writeComposerJson(array $psr4): void
    {
        file_put_contents($this->projectDir . '/composer.json', json_encode(['autoload' => ['psr-4' => $psr4]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = $this->container();

        (new SdcExtension())->load([['ux_components_dir' => $this->componentsDir] + $config], $container);

        return $container;
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->projectDir);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);

        return $container;
    }
}
