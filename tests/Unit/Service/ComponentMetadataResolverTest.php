<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Service;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Tito10047\UX\Sdc\Service\ComponentMetadataResolver;
use Tito10047\UX\Sdc\Tests\TestLogger;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Alert\Alert;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\Feed;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\FeedItem;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\MissingChild;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Preload\Preload;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Sass\Both\Both;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Sass\Card\Card;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\SdcAlert\SdcAlert;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\UntypedAsset\UntypedAsset;

final class ComponentMetadataResolverTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures';

    /**
     * A directory that exists but does not contain the fixture.
     */
    private const UNRELATED_ROOT = __DIR__ . '/../../Integration/Fixtures/templates';

    private const EXPLICIT_ASSET = ['path' => 'vendor/explicit.css', 'type' => 'css', 'priority' => 3, 'attributes' => [], 'source' => '#[Asset]'];

    public function testResolvesFilesNextToTheClassRelativeToTheirRoots(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, $logger, true))->resolve(Alert::class);

        $this->assertSame([
            self::EXPLICIT_ASSET,
            ['path' => 'Alert/Alert.css', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
            ['path' => 'Alert/Alert.js', 'type' => 'js', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
        ], $metadata->assets);
        $this->assertSame('Alert/Alert.html.twig', $metadata->template);
        $this->assertSame([], $metadata->problems);
        $this->assertSame([], $logger->records);
    }

    /**
     * A file outside every root has no name to be loaded by: it is left out
     * instead of being guessed (it used to become "Alert.css", a 404).
     */
    public function testLeavesOutFilesOutsideEveryRootAndWarnsInDebug(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::UNRELATED_ROOT], [self::UNRELATED_ROOT], true, $logger, true))->resolve(Alert::class);

        $this->assertSame([self::EXPLICIT_ASSET], $metadata->assets, 'Explicit assets are not affected.');
        $this->assertNull($metadata->template);

        $warnings = $logger->recordsOf(LogLevel::WARNING);
        $this->assertCount(3, $warnings);
        $this->assertSame($logger->records, $warnings);

        $files = array_map(static fn (array $record): mixed => $record['context']['file'], $warnings);
        $this->assertSame([
            realpath(self::FIXTURES . '/Alert/Alert.css'),
            realpath(self::FIXTURES . '/Alert/Alert.js'),
            realpath(self::FIXTURES . '/Alert/Alert.html.twig'),
        ], $files);

        foreach ($warnings as $warning) {
            $this->assertSame(Alert::class, $warning['context']['component']);
            $this->assertSame(realpath(self::UNRELATED_ROOT), $warning['context']['roots']);
            $this->assertStringContainsString('"{component}"', $warning['message']);
            $this->assertStringContainsString('ux_sdc.ux_components_dir', $warning['message']);
        }

        $this->assertStringContainsString('outside every AssetMapper path', $warnings[0]['message']);
        $this->assertStringContainsString('#[Asset]', $warnings[0]['message']);
        $this->assertStringContainsString('outside every Twig path', $warnings[2]['message']);
        $this->assertStringContainsString('"template" argument', $warnings[2]['message']);

        // The log and debug:sdc read the same problems.
        $this->assertCount(3, $metadata->problems);
        foreach ($metadata->problems as $i => $problem) {
            $this->assertSame('Component "{component}": ' . $problem['message'], $warnings[$i]['message']);
            $this->assertSame(['component' => Alert::class] + $problem['context'], $warnings[$i]['context']);
        }
        $this->assertSame(
            '"' . realpath(self::FIXTURES . '/Alert/Alert.css') . '" next to the class is outside every AssetMapper path (' . realpath(self::UNRELATED_ROOT) . '), so it is not loaded with the component. Move the component into the directory configured as "ux_sdc.ux_components_dir", add its directory to "framework.asset_mapper.paths", or reference the file by its AssetMapper logical path with #[Asset].',
            $metadata->getProblemMessages()[0],
        );
    }

    public function testNamesWhereEachAssetComesFrom(): void
    {
        $metadata = (new ComponentMetadataResolver([], [self::FIXTURES], true))->resolve(SdcAlert::class);

        $this->assertSame([
            ['css/sdc.css', '#[AsSdcComponent]'],
            ['js/sdc.js', '#[AsSdcComponent]'],
            ['SdcAlert/SdcAlert.css', 'discovered'],
        ], array_map(static fn (array $asset): array => [$asset['path'], $asset['source']], $metadata->assets));
    }

    /**
     * The type of an #[Asset] is the one it declares or its path tells.
     */
    public function testResolvesTheTypeOfEachAsset(): void
    {
        $metadata = (new ComponentMetadataResolver([], [], false))->resolve(Preload::class);

        $this->assertSame([
            ['path' => 'fonts/inter.woff2', 'type' => 'font', 'priority' => 10, 'attributes' => [], 'source' => '#[Asset]'],
            ['path' => 'https://cdn.example.com/hero?w=1200', 'type' => 'image', 'priority' => 0, 'attributes' => ['fetchpriority' => 'high'], 'source' => '#[Asset]'],
        ], $metadata->assets, 'The #[Asset] without a path is left out.');
    }

    /**
     * The attribute cannot tell which class it is on; the resolver can.
     */
    public function testNamesTheComponentOfAnInvalidAsset(): void
    {
        try {
            (new ComponentMetadataResolver([], [], false))->resolve(UntypedAsset::class);
            $this->fail('An #[Asset] whose type is not known must not be resolved.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                \sprintf('An #[Asset] of the component "%s" is invalid: The type of the asset "https://cdn.example.com/lib" cannot be told from its path. Declare it: #[Asset(type: …)] with one of "css", "js", "font", "image".', UntypedAsset::class),
                $e->getMessage(),
            );
            $this->assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        }
    }

    /**
     * A template under a namespaced Twig path is only loadable by its
     * namespaced name.
     */
    public function testNamesTheTemplateWithTheNamespaceOfItsTwigPath(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES => 'ui'], [self::FIXTURES], true))->resolve(Alert::class);

        $this->assertSame('@ui/Alert/Alert.html.twig', $metadata->template);
    }

    /**
     * `ux_components_dir` is registered both in the main namespace and as
     * @component: the name without a namespace is kept, whatever the order.
     */
    public function testPrefersTheMainNamespace(): void
    {
        $roots = [self::FIXTURES . '/' => 'component', self::FIXTURES => null];

        $this->assertSame('Alert/Alert.html.twig', (new ComponentMetadataResolver($roots, [], true))->resolve(Alert::class)->template);
        $this->assertSame('Alert/Alert.html.twig', (new ComponentMetadataResolver(array_reverse($roots, true), [], true))->resolve(Alert::class)->template);
    }

    /**
     * `__main__` is the name Twig's filesystem loader gives the main namespace,
     * and the one TwigBundle registers its default path under from Symfony 8.2
     * on: the template gets the name without a namespace, never `@__main__/…`.
     */
    public function testTheMainNamespaceByName(): void
    {
        $roots = [self::FIXTURES . '/' => 'component', self::FIXTURES => '__main__'];

        $this->assertSame('Alert/Alert.html.twig', (new ComponentMetadataResolver($roots, [], true))->resolve(Alert::class)->template);
        $this->assertSame('Alert/Alert.html.twig', (new ComponentMetadataResolver(array_reverse($roots, true), [], true))->resolve(Alert::class)->template);
    }

    /**
     * A logical path depends on the AssetMapper paths alone, prefixed with
     * their namespace; the Twig namespace plays no part in it.
     */
    public function testNamesAssetsByTheirAssetMapperPathAndNamespace(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES => 'ui'], [self::FIXTURES => 'lib/ui'], true))->resolve(Alert::class);

        $this->assertSame(['vendor/explicit.css', 'lib/ui/Alert/Alert.css', 'lib/ui/Alert/Alert.js'], array_column($metadata->assets, 'path'));
        $this->assertSame('@ui/Alert/Alert.html.twig', $metadata->template);
    }

    /**
     * As AssetMapper names a file: by the first of its paths that contains it.
     */
    public function testNamesAssetsByTheFirstAssetMapperPathContainingThem(): void
    {
        $metadata = (new ComponentMetadataResolver([], [self::FIXTURES . '/Alert' => 'alert', self::FIXTURES => ''], true))->resolve(Alert::class);

        $this->assertSame(['vendor/explicit.css', 'alert/Alert.css', 'alert/Alert.js'], array_column($metadata->assets, 'path'));
    }

    /**
     * A Twig path that is not an AssetMapper path, such as `templates/`: the
     * template is found, a stylesheet or script could not be served.
     */
    public function testLeavesOutAssetsUnderATwigPathThatIsNoAssetMapperPath(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::UNRELATED_ROOT => ''], true, $logger, true))->resolve(Alert::class);

        $this->assertSame([self::EXPLICIT_ASSET], $metadata->assets);
        $this->assertSame('Alert/Alert.html.twig', $metadata->template);

        $this->assertCount(2, $logger->records);
        foreach ($logger->records as $record) {
            $this->assertStringContainsString('outside every AssetMapper path', $record['message']);
            $this->assertSame(realpath(self::UNRELATED_ROOT), $record['context']['roots']);
        }
    }

    /**
     * A template named in the registration of the component wins over the one
     * next to its class, which is then not even looked up (nor reported).
     */
    public function testLeavesTheTemplateToAComponentRegisteredWithOne(): void
    {
        $logger = new TestLogger();
        $resolver = new ComponentMetadataResolver([self::UNRELATED_ROOT], [self::FIXTURES], true, $logger, true, [Alert::class]);
        $metadata = $resolver->resolve(Alert::class);

        $this->assertNull($metadata->template);
        $this->assertSame(['vendor/explicit.css', 'Alert/Alert.css', 'Alert/Alert.js'], array_column($metadata->assets, 'path'), 'Assets are still discovered.');
        $this->assertSame([], $logger->records);
    }

    /**
     * #[Asset(component: …)] loads every asset of the component it names —
     * discovered, declared, and those of the components that one names — after
     * the component's own, each once. Feed names FeedItem by class and the
     * anonymous Notice by name; FeedItem names Feed back and Alert by its
     * registered name.
     */
    public function testLoadsTheAssetsOfTheComponentsItNames(): void
    {
        $logger = new TestLogger();
        $metadata = $this->createComponentResolver($logger)->resolve(Feed::class);

        $this->assertSame([
            // Alert declares it too, with a higher priority.
            ['path' => 'vendor/explicit.css', 'type' => 'css', 'priority' => 3, 'attributes' => [], 'source' => '#[Asset]'],
            ['path' => 'Feed/FeedItem.css', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => '#[Asset(component)]'],
            ['path' => 'components/Notice.css', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => '#[Asset(component)]'],
            ['path' => 'components/Notice.js', 'type' => 'js', 'priority' => 0, 'attributes' => [], 'source' => '#[Asset(component)]'],
            ['path' => 'Alert/Alert.css', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => '#[Asset(component)]'],
            ['path' => 'Alert/Alert.js', 'type' => 'js', 'priority' => 0, 'attributes' => [], 'source' => '#[Asset(component)]'],
        ], $metadata->assets);
        $this->assertNull($metadata->template, 'Only the assets of a component named are loaded, not its template.');
        $this->assertSame([], $metadata->problems);
        $this->assertSame([], $logger->records);
    }

    /**
     * Components naming each other get the same assets, their own first.
     */
    public function testFollowsEachComponentOnce(): void
    {
        $metadata = $this->createComponentResolver()->resolve(FeedItem::class);

        $this->assertSame([
            'Feed/FeedItem.css',
            'vendor/explicit.css',
            'Alert/Alert.css',
            'Alert/Alert.js',
            'components/Notice.css',
            'components/Notice.js',
        ], array_column($metadata->assets, 'path'));
        $this->assertSame('discovered', $metadata->assets[0]['source']);
    }

    /**
     * A component the attribute names that does not exist is a problem of
     * the class, for debug:sdc; one naming itself is nothing.
     */
    public function testReportsAComponentNamedThatDoesNotExist(): void
    {
        $logger = new TestLogger();
        $metadata = $this->createComponentResolver($logger)->resolve(MissingChild::class);

        $this->assertSame([], $metadata->assets);
        $this->assertSame([
            '#[Asset(component: "Feed:Missing")] names no component: there is no class and no component of that name, so no asset of it is loaded with this one. Use the class of the component or its name, as <twig:…> takes it.',
        ], $metadata->getProblemMessages());
        $this->assertSame([LogLevel::WARNING], array_column($logger->records, 'level'));
    }

    public function testWarnsOncePerClass(): void
    {
        $logger = new TestLogger();
        $resolver = new ComponentMetadataResolver([self::UNRELATED_ROOT], [self::UNRELATED_ROOT], true, $logger, true);

        $resolver->resolve(Alert::class);
        $resolver->resolve(Alert::class);

        $this->assertCount(3, $logger->records);
    }

    /**
     * Not logged, but still reported in the metadata, for debug:sdc.
     */
    public function testDoesNotWarnOutsideDebug(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::UNRELATED_ROOT], [self::UNRELATED_ROOT], true, $logger, false))->resolve(Alert::class);

        $this->assertSame([self::EXPLICIT_ASSET], $metadata->assets);
        $this->assertNull($metadata->template);
        $this->assertCount(3, $metadata->problems);
        $this->assertSame([], $logger->records);
    }

    public function testNamesTheMissingRootsWhenThereAreNone(): void
    {
        $logger = new TestLogger();
        (new ComponentMetadataResolver([], [], true, $logger, true))->resolve(Alert::class);

        $this->assertSame('none configured', $logger->records[0]['context']['roots']);
    }

    public function testWithoutAutoDiscoveryOnlyExplicitAssetsAreResolved(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::UNRELATED_ROOT], [self::UNRELATED_ROOT], false, $logger, true))->resolve(Alert::class);

        $this->assertSame([self::EXPLICIT_ASSET], $metadata->assets);
        $this->assertNull($metadata->template);
        $this->assertSame([], $logger->records);
    }

    public function testUnknownClassHasNoMetadata(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true))->resolve('App\\DoesNotExist');

        $this->assertTrue($metadata->isEmpty());
    }
    /**
     * An anonymous component is resolved from its template: the stylesheet and
     * script named after it, next to it.
     */
    public function testResolvesAnAnonymousComponentFromItsTemplate(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, $logger, true))->resolveAnonymous('components/Notice.html.twig');

        $this->assertSame([
            ['path' => 'components/Notice.css', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
            ['path' => 'components/Notice.js', 'type' => 'js', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
        ], $metadata->assets);
        $this->assertNull($metadata->template, 'Twig Components renders the template it found.');
        $this->assertSame([], $metadata->problems);
        $this->assertSame([], $logger->records);
    }

    /**
     * `templates/`, as TwigBundle registers it from Symfony 8.2 on: in the main
     * namespace by its name, `__main__`.
     */
    public function testResolvesAnAnonymousComponentOfTheMainNamespaceRegisteredByName(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES => '__main__'], [self::FIXTURES], true))->resolveAnonymous('components/Notice.html.twig');

        $this->assertSame(['components/Notice.css', 'components/Notice.js'], array_column($metadata->assets, 'path'));
    }

    /**
     * The template is looked up in the Twig paths of its namespace; the assets
     * are named after their AssetMapper path, whatever the Twig namespace.
     */
    public function testResolvesAnAnonymousComponentOfANamespacedTwigPath(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES . '/Acme' => 'Acme'], [self::FIXTURES => 'lib'], true))->resolveAnonymous('@Acme/components/Button.html.twig');

        $this->assertSame(['lib/Acme/components/Button.css'], array_column($metadata->assets, 'path'));
    }

    public function testLeavesOutFilesNextToAnAnonymousTemplateOutsideEveryAssetMapperPath(): void
    {
        $logger = new TestLogger();
        $resolver = new ComponentMetadataResolver([self::FIXTURES], [self::UNRELATED_ROOT], true, $logger, true);
        $metadata = $resolver->resolveAnonymous('components/Notice.html.twig');

        $this->assertSame([], $metadata->assets);
        $this->assertCount(2, $metadata->problems);

        $warnings = $logger->recordsOf(LogLevel::WARNING);
        $this->assertCount(2, $warnings);
        $this->assertSame('Anonymous component "{component}": "{file}" next to the template is outside every AssetMapper path ({roots}), so it is not loaded with the component. Move the component into the directory configured as "ux_sdc.ux_components_dir", or add its directory to "framework.asset_mapper.paths".', $warnings[0]['message']);
        $this->assertSame('components/Notice.html.twig', $warnings[0]['context']['component']);
        $this->assertSame(realpath(self::FIXTURES . '/components/Notice.css'), $warnings[0]['context']['file']);
        $this->assertSame(realpath(self::FIXTURES . '/components/Notice.js'), $warnings[1]['context']['file']);

        // Once per template.
        $this->assertSame($metadata, $resolver->resolveAnonymous('components/Notice.html.twig'));
        $this->assertCount(2, $logger->records);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function anonymousTemplatesWithoutAssets(): iterable
    {
        yield 'no file next to the template' => ['components/Panel/index.html.twig'];
        yield 'not in any Twig path' => ['components/Missing.html.twig'];
        yield 'unknown namespace' => ['@Missing/components/Notice.html.twig'];
        yield 'not a .html.twig template' => ['components/Notice.css'];
    }

    #[DataProvider('anonymousTemplatesWithoutAssets')]
    public function testAnonymousComponentWithoutFilesNextToItHasNoMetadata(string $template): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, $logger, true))->resolveAnonymous($template);

        $this->assertTrue($metadata->isEmpty());
        $this->assertSame([], $logger->records);
    }

    public function testWithoutAutoDiscoveryAnAnonymousComponentHasNoMetadata(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], false))->resolveAnonymous('components/Notice.html.twig');

        $this->assertTrue($metadata->isEmpty());
    }

    /**
     * As the Twig filesystem loader finds a template: in the paths of its
     * namespace, in order, the name normalised.
     *
     * @param array<int|string, string|null> $twigRoots
     */
    #[DataProvider('templateLocations')]
    public function testLocatesATemplateTheWayTwigDoes(array $twigRoots, string $template, ?string $expected): void
    {
        $resolver = new ComponentMetadataResolver($twigRoots, [], true);

        $this->assertSame(null === $expected ? null : realpath($expected), $resolver->locateTemplate($template));
    }

    /**
     * @return iterable<string, array{array<int|string, string|null>, string, string|null}>
     */
    public static function templateLocations(): iterable
    {
        $notice = self::FIXTURES . '/components/Notice.html.twig';

        yield 'main namespace' => [[self::FIXTURES], 'components/Notice.html.twig', $notice];
        yield 'first path holding it' => [[self::UNRELATED_ROOT, self::FIXTURES], 'components/Notice.html.twig', $notice];
        yield 'leading and doubled slashes' => [[self::FIXTURES], '/components//Notice.html.twig', $notice];
        yield 'backslashes' => [[self::FIXTURES], 'components\\Notice.html.twig', $notice];
        yield 'namespace' => [[self::FIXTURES => 'ui'], '@ui/components/Notice.html.twig', $notice];
        yield 'main namespace is not a named one' => [[self::FIXTURES => 'ui'], 'components/Notice.html.twig', null];
        yield 'named namespace is not the main one' => [[self::FIXTURES], '@ui/components/Notice.html.twig', null];
        yield 'main namespace by name' => [[self::FIXTURES], '@__main__/components/Notice.html.twig', $notice];
        yield 'main namespace registered by name' => [[self::FIXTURES => '__main__'], 'components/Notice.html.twig', $notice];
        yield 'namespace without a path' => [[self::FIXTURES => 'ui'], '@ui', null];
        yield 'missing' => [[self::FIXTURES], 'components/Missing.html.twig', null];
    }

    /**
     * With sass-bundle compiling the directory, the .scss next to the class is
     * the stylesheet, by its logical path: sass-bundle serves it as .css.
     */
    public function testLoadsTheSassStylesheetSassBundleCompiles(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, $logger, true, sassDirectories: [self::FIXTURES]))->resolve(Card::class);

        $this->assertSame([
            ['path' => 'Sass/Card/Card.scss', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
        ], $metadata->assets);
        $this->assertSame([], $metadata->problems);
        $this->assertSame([], $logger->records);
    }

    /**
     * Without the Sass integration nothing would compile the file, and
     * AssetMapper would serve it as it is.
     */
    public function testLeavesOutASassStylesheetNothingCompiles(): void
    {
        $logger = new TestLogger();
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, $logger, true))->resolve(Card::class);

        $this->assertSame([], $metadata->assets);
        $this->assertSame([
            '"' . realpath(self::FIXTURES . '/Sass/Card/Card.scss') . '" next to the class is not loaded with the component: nothing compiles it. Install symfonycasts/sass-bundle 0.10 or later (composer require symfonycasts/sass-bundle) and keep "ux_sdc.sass" on: the bundle then has it compile the .scss files of "ux_sdc.ux_components_dir".',
        ], $metadata->getProblemMessages());
        $this->assertCount(1, $logger->recordsOf(LogLevel::WARNING));
    }

    /**
     * The integration has sass-bundle compile ux_components_dir only.
     */
    public function testLeavesOutASassStylesheetOutsideTheDirectoriesSassBundleCompiles(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, sassDirectories: [self::UNRELATED_ROOT]))->resolve(Card::class);

        $this->assertSame([], $metadata->assets);
        $this->assertCount(1, $metadata->problems);
        $this->assertSame(realpath(self::UNRELATED_ROOT), $metadata->problems[0]['context']['directories']);
        $this->assertStringContainsString('symfonycasts_sass.root_sass', $metadata->getProblemMessages()[0]);
    }

    /**
     * The .scss is the source the .css next to it most likely was compiled
     * from: it wins, and the .css is reported.
     */
    public function testPrefersTheSassStylesheetOverACssOneOfTheSameName(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, sassDirectories: [self::FIXTURES]))->resolve(Both::class);

        $this->assertSame(['Sass/Both/Both.scss'], array_column($metadata->assets, 'path'));
        $this->assertSame([
            '"' . realpath(self::FIXTURES . '/Sass/Both/Both.css') . '" next to the class is not loaded with the component: "' . realpath(self::FIXTURES . '/Sass/Both/Both.scss') . '" next to it is, compiled by sass-bundle. Remove one of the two.',
        ], $metadata->getProblemMessages());
    }

    /**
     * Without the integration, a .css of the same name is the stylesheet,
     * whatever made it, and the .scss is its business.
     */
    public function testLoadsTheCssStylesheetNextToASassOneNothingCompiles(): void
    {
        $metadata = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true))->resolve(Both::class);

        $this->assertSame(['Sass/Both/Both.css'], array_column($metadata->assets, 'path'));
        $this->assertSame([], $metadata->problems);
    }

    public function testLoadsTheSassStylesheetOfAnAnonymousComponent(): void
    {
        $withSass = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true, sassDirectories: [self::FIXTURES]))->resolveAnonymous('Sass/Toast.html.twig');
        $withoutSass = (new ComponentMetadataResolver([self::FIXTURES], [self::FIXTURES], true))->resolveAnonymous('Sass/Toast.html.twig');

        $this->assertSame([
            ['path' => 'Sass/Toast.scss', 'type' => 'css', 'priority' => 0, 'attributes' => [], 'source' => 'discovered'],
        ], $withSass->assets);
        $this->assertSame([], $withSass->problems);

        $this->assertSame([], $withoutSass->assets);
        $this->assertStringContainsString('" next to the template is not loaded with the component: nothing compiles it.', $withoutSass->getProblemMessages()[0]);
    }

    /**
     * Alert is registered as `alert`, components/Notice.html.twig is the
     * anonymous `Notice`, as AssetComponentCompilerPass hands them over.
     */
    private function createComponentResolver(?TestLogger $logger = null): ComponentMetadataResolver
    {
        return new ComponentMetadataResolver(
            [self::FIXTURES],
            [self::FIXTURES],
            true,
            $logger,
            true,
            componentClasses: ['alert' => Alert::class],
            anonymousComponents: ['Notice' => 'components/Notice.html.twig'],
        );
    }
}
