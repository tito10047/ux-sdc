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
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfonycasts\SassBundle\DependencyInjection\SymfonycastsSassExtension;
use Symfonycasts\SassBundle\SymfonycastsSassBundle;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;

/**
 * What the Sass integration prepends to the configuration of sass-bundle and
 * AssetMapper.
 */
final class SdcExtensionSassTest extends TestCase
{
    private const COMPONENTS_DIR = __DIR__ . '/../../Integration/Fixtures/Sass';

    protected function setUp(): void
    {
        if (!class_exists(SymfonycastsSassBundle::class)) {
            self::markTestSkipped('symfonycasts/sass-bundle is not installed; SassWithoutSassBundleTest covers its absence.');
        }
    }

    /**
     * An application that sets no root_sass relies on sass-bundle's default,
     * which a prepended list would replace: it is kept.
     */
    public function testKeepsTheDefaultRootOfSassBundle(): void
    {
        $container = $this->prepend([]);

        $this->assertSame(
            [['root_sass' => ['%kernel.project_dir%/assets/styles/app.scss', self::COMPONENTS_DIR . '/**/*.scss']]],
            $container->getExtensionConfig('symfonycasts_sass'),
        );
    }

    /**
     * The list is merged: the application's own roots stay.
     */
    public function testAddsTheComponentDirectoryNextToTheRootsOfTheApplication(): void
    {
        $container = $this->prepend([['root_sass' => ['assets/admin.scss']]]);

        $this->assertSame([['root_sass' => [self::COMPONENTS_DIR . '/**/*.scss']], ['root_sass' => ['assets/admin.scss']]], $container->getExtensionConfig('symfonycasts_sass'));

        $config = (new SymfonycastsSassExtension())->getConfiguration([], $container);
        $this->assertNotNull($config);
        $processed = (new Processor())->processConfiguration($config, $container->getExtensionConfig('symfonycasts_sass'));
        $this->assertSame([self::COMPONENTS_DIR . '/**/*.scss', 'assets/admin.scss'], $processed['root_sass']);
    }

    /**
     * sass-bundle rejects a root listed twice.
     */
    public function testAddsNoRootTheApplicationListsAlready(): void
    {
        $container = $this->prepend([['root_sass' => [self::COMPONENTS_DIR . '/**/*.scss']]]);

        $this->assertSame([['root_sass' => [self::COMPONENTS_DIR . '/**/*.scss']]], $container->getExtensionConfig('symfonycasts_sass'));
    }

    /**
     * The application may write the same root with a parameter, or as a path
     * relative to the project directory.
     */
    public function testAddsNoRootTheApplicationListsAlreadyInAnotherForm(): void
    {
        $listed = [
            '%kernel.project_dir%/tests/Integration/Fixtures/Sass/**/*.scss',
            'tests/Integration/Fixtures/Sass/**/*.scss',
            '%kernel.project_dir%/tests/Unit/../Integration/Fixtures/Sass/**/*.scss',
        ];

        foreach ($listed as $root) {
            $container = $this->prepend([['root_sass' => [$root]]], ['ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/Sass']);
            $this->assertSame([['root_sass' => [$root]]], $container->getExtensionConfig('symfonycasts_sass'), $root);

            $container = $this->prepend([['root_sass' => [$root]]]);
            $this->assertSame([['root_sass' => [$root]]], $container->getExtensionConfig('symfonycasts_sass'), $root . ', components dir written as an absolute path');
        }
    }

    public function testKeepsThePartialsOutOfTheAssetMap(): void
    {
        $patterns = $this->excludedPatterns($this->prepend([]));

        $this->assertContains(str_replace('\\', '/', (string) realpath(self::COMPONENTS_DIR)) . '/{*/,}_*.scss', $patterns);
    }

    public function testPrependsNothingWhenTurnedOff(): void
    {
        foreach ([false, ['enabled' => false]] as $sass) {
            $container = $this->prepend([], ['sass' => $sass]);

            $this->assertSame([], $container->getExtensionConfig('symfonycasts_sass'));
            $this->assertSame([], array_filter($this->excludedPatterns($container), static fn (string $pattern): bool => str_ends_with($pattern, '.scss')));
        }
    }

    public function testPrependsNothingWithoutSassBundle(): void
    {
        $container = $this->prepend([], bundles: []);

        $this->assertSame([], $container->getExtensionConfig('symfonycasts_sass'));
    }

    /**
     * The runtime resolver, and through the parameter the build-time one, look
     * the .scss up exactly when sass-bundle compiles it.
     */
    public function testHandsTheComponentDirectoryToTheResolver(): void
    {
        foreach ([[true, [self::COMPONENTS_DIR]], [false, []]] as [$enabled, $expected]) {
            $container = $this->container(['SymfonycastsSassBundle' => SymfonycastsSassBundle::class]);
            (new SdcExtension())->load([['ux_components_dir' => self::COMPONENTS_DIR, 'sass' => $enabled]], $container);

            $this->assertSame($expected, $container->getParameter(SdcExtension::SASS_DIRECTORIES_PARAMETER));
        }
    }

    /**
     * @param list<array<string, mixed>>   $sassConfigs the application's symfonycasts_sass configuration
     * @param array<string, mixed>         $sdcConfig
     * @param array<string, class-string>  $bundles
     */
    private function prepend(array $sassConfigs, array $sdcConfig = [], ?array $bundles = null): ContainerBuilder
    {
        $container = $this->container($bundles ?? ['SymfonycastsSassBundle' => SymfonycastsSassBundle::class]);
        $container->registerExtension(new SymfonycastsSassExtension());
        foreach ($sassConfigs as $config) {
            $container->loadFromExtension('symfonycasts_sass', $config);
        }
        $container->loadFromExtension('ux_sdc', $sdcConfig + ['ux_components_dir' => self::COMPONENTS_DIR]);

        (new SdcExtension())->prepend($container);

        return $container;
    }

    /**
     * @param array<string, class-string> $bundles
     */
    private function container(array $bundles): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 3));
        $container->setParameter('kernel.bundles', $bundles);
        $container->registerExtension(new SdcExtension());

        return $container;
    }

    /**
     * @return list<string>
     */
    private function excludedPatterns(ContainerBuilder $container): array
    {
        $patterns = [];
        foreach ($container->getExtensionConfig('framework') as $config) {
            foreach ($config['asset_mapper']['excluded_patterns'] ?? [] as $pattern) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }
}
