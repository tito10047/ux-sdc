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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;

/**
 * The loader controller is added to the asset map whether AssetMapper is
 * configured by FrameworkBundle (up to Symfony 8.1) or by AssetMapperBundle
 * (Symfony 8.2+).
 */
final class SdcExtensionAssetMapperTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ux_sdc_asset_mapper_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/FrameworkBundle/Resources/config', 0777, true);
        mkdir($this->dir . '/AssetMapperBundle', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testFrameworkBundleWithAssetMapperConfiguration(): void
    {
        touch($this->dir . '/FrameworkBundle/Resources/config/asset_mapper.php');

        $this->assertContains('@tito10047/ux-sdc', $this->assetMapperPaths(['FrameworkBundle']));
    }

    public function testAssetMapperBundle(): void
    {
        $this->assertContains('@tito10047/ux-sdc', $this->assetMapperPaths(['FrameworkBundle', 'AssetMapperBundle']));
    }

    public function testNeitherConfiguresAssetMapper(): void
    {
        $this->assertNotContains('@tito10047/ux-sdc', $this->assetMapperPaths(['FrameworkBundle']));
    }

    /**
     * @param list<string> $bundles
     *
     * @return array<int|string, string>
     */
    private function assetMapperPaths(array $bundles): array
    {
        $metadata = [];
        foreach ($bundles as $bundle) {
            $metadata[$bundle] = ['path' => $this->dir . '/' . $bundle, 'namespace' => ''];
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.project_dir', $this->dir);
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.bundles_metadata', $metadata);
        $container->registerExtension(new SdcExtension());
        $container->loadFromExtension('ux_sdc', []);

        (new SdcExtension())->prepend($container);

        $paths = [];
        foreach ($container->getExtensionConfig('framework') as $config) {
            $paths += $config['asset_mapper']['paths'] ?? [];
        }

        return $paths;
    }
}
