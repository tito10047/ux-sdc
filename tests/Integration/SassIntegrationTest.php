<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\AssetMapperRepository;
use Symfony\Component\Console\Tester\CommandTester;
use Symfonycasts\SassBundle\SassBuilder;
use Symfonycasts\SassBundle\SymfonycastsSassBundle;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;

/**
 * The Sass integration with the real symfonycasts/sass-bundle: `sass:build`
 * compiles the .scss files of ux_components_dir next to those of the
 * application, AssetMapper serves them as .css through sass-bundle's compiler,
 * and the components get them like a co-located .css.
 *
 * Fixtures/Sass holds `Card` (a class, Card.scss using the partial
 * _tokens.scss) and the anonymous `Notice:Notice` (Notice.scss); the
 * application's own root is Fixtures/SassApp/app.scss. sass-bundle writes the
 * compiled files to %kernel.project_dir%/var/sass and downloads Dart Sass to
 * var/dart-sass unless a `sass` binary is on the PATH.
 */
final class SassIntegrationTest extends FunctionalTestCase
{
    private const PAGE = '/page/sass.html.twig';

    protected function setUp(): void
    {
        if (!class_exists(SymfonycastsSassBundle::class)) {
            self::markTestSkipped('symfonycasts/sass-bundle is not installed; SassWithoutSassBundleTest covers its absence.');
        }
    }

    private const COMPONENTS_DIR = __DIR__ . '/Fixtures/Sass';

    private const APP_ROOT = '%kernel.project_dir%/tests/Integration/Fixtures/SassApp/app.scss';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function metadataCache(): iterable
    {
        yield 'metadata cache' => [true];
        yield 'no metadata cache' => [false];
    }

    #[DataProvider('metadataCache')]
    public function testComponentsGetTheSassStylesheetsNextToThem(bool $metadataCache): void
    {
        $client = self::createClient($this->options($metadataCache));
        $this->buildSass();

        $client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $assetMapper = $this->assetMapper();
        $card = $assetMapper->getAsset('Card/Card.scss');
        $notice = $assetMapper->getAsset('Notice/Notice.scss');
        $this->assertNotNull($card);
        $this->assertNotNull($notice);

        $this->assertMatchesRegularExpression('~^/assets/Card/Card-[\w-]+\.css$~', $card->publicPath);
        $this->assertMatchesRegularExpression('~^/assets/Notice/Notice-[\w-]+\.css$~', $notice->publicPath);
        $this->assertStringContainsString('<link rel="stylesheet" href="' . $card->publicPath . '" data-turbo-track="dynamic">', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="' . $notice->publicPath . '" data-turbo-track="dynamic">', $html);

        // Compiled by Sass, the partial's variable included.
        $this->assertStringContainsString('padding: 12px;', $card->content ?? '');
        $this->assertStringContainsString('.card__title', $card->content ?? '');
        $this->assertStringContainsString('.notice > a', $notice->content ?? '');
    }

    /**
     * The root the bundle adds goes next to those of the application, which
     * Sass compiles as before; a partial is no root and no asset.
     */
    public function testSassBundleCompilesTheComponentDirectoryNextToTheApplication(): void
    {
        self::bootKernel($this->options(false));

        $builder = self::getContainer()->get('sass.builder');
        $this->assertInstanceOf(SassBuilder::class, $builder);

        $sources = array_map(static fn (string $target): string => explode(':', $target)[0], $builder->getScssCssTargets());
        $this->assertSame([
            realpath(self::COMPONENTS_DIR . '/Card/Card.scss'),
            realpath(self::COMPONENTS_DIR . '/Notice/Notice.scss'),
            realpath(__DIR__ . '/Fixtures/SassApp/app.scss'),
        ], $sources);

        $assetMapper = $this->assetMapper();
        $this->assertNull($assetMapper->getAsset('Card/_tokens.scss'), 'asset-map:compile would publish it.');

        // What asset-map:compile publishes.
        $repository = self::getContainer()->get('asset_mapper.repository');
        $this->assertInstanceOf(AssetMapperRepository::class, $repository);
        $logicalPaths = array_keys($repository->all());
        $this->assertNotContains('Card/_tokens.scss', $logicalPaths);
        $this->assertContains('Card/Card.scss', $logicalPaths);
    }

    #[DataProvider('metadataCache')]
    public function testDebugSdcShowsTheSassStylesheetsWithoutProblems(bool $metadataCache): void
    {
        self::bootKernel($this->options($metadataCache));
        $this->buildSass();

        $tester = $this->executeCommand('debug:sdc', ['--format' => 'json']);
        $tester->assertCommandIsSuccessful();
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);
        $components = array_column($output['components'], null, 'name');

        foreach (['Card:Card' => 'Card/Card.scss', 'Notice:Notice' => 'Notice/Notice.scss'] as $name => $stylesheet) {
            $this->assertSame([], $components[$name]['problems'], $name);
            $this->assertSame([$stylesheet], array_column($components[$name]['assets'], 'path'), $name);
            $this->assertTrue($components[$name]['assets'][0]['mapped'], $name);
            $this->assertStringEndsWith('.css', $components[$name]['assets'][0]['public_path'], $name);
        }
    }

    public function testTheMetadataCacheHoldsTheSassStylesheets(): void
    {
        self::bootKernel($this->options(true));

        $registry = self::getContainer()->get(SdcMetadataRegistry::class);
        $this->assertInstanceOf(SdcMetadataRegistry::class, $registry);

        $this->assertSame(['Card/Card.scss'], array_column($registry->getAssets(Fixtures\Sass\Card\Card::class), 'path'));
        $this->assertSame(['Notice/Notice.scss'], array_column($registry->getAnonymousComponentMetadata('Notice/Notice.html.twig')->assets, 'path'));
    }

    /**
     * Off, the component directory is the application's business: no root is
     * added, the partials stay mapped, and a .scss next to a component is
     * not loaded.
     */
    public function testTheIntegrationCanBeTurnedOff(): void
    {
        self::bootKernel($this->options(false, ['sass' => false]));

        $builder = self::getContainer()->get('sass.builder');
        $this->assertInstanceOf(SassBuilder::class, $builder);
        $this->assertSame([realpath(__DIR__ . '/Fixtures/SassApp/app.scss')], array_map(static fn (string $target): string => explode(':', $target)[0], $builder->getScssCssTargets()));

        $this->assertNotNull($this->assetMapper()->getAsset('Card/_tokens.scss'));

        $tester = $this->executeCommand('debug:sdc', ['name' => 'Card:Card', '--format' => 'json']);
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);
        $card = $output['components'][0];
        $this->assertSame([], $card['assets']);
        $this->assertStringContainsString('composer require symfonycasts/sass-bundle', $card['problems'][0]);
    }

    /**
     * @param array<string, mixed> $configs
     *
     * @return array<string, mixed>
     */
    private function options(bool $metadataCache, array $configs = []): array
    {
        return [
            'configs' => [
                'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/Sass',
                'component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Sass',
                'metadata_cache' => $metadataCache,
            ] + $configs,
            'bundles' => [new SymfonycastsSassBundle()],
            'extensions' => ['symfonycasts_sass' => ['root_sass' => [self::APP_ROOT]]],
        ];
    }

    private function buildSass(): void
    {
        $this->executeCommand('sass:build')->assertCommandIsSuccessful();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeCommand(string $name, array $input = []): CommandTester
    {
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find($name));
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }

    private function assetMapper(): AssetMapperInterface
    {
        $assetMapper = self::getContainer()->get(AssetMapperInterface::class);
        $this->assertInstanceOf(AssetMapperInterface::class, $assetMapper);

        return $assetMapper;
    }
}
