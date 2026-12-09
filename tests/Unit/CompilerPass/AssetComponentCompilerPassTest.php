<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\CompilerPass;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Tito10047\UX\Sdc\Attribute\Asset;
use Tito10047\UX\Sdc\CompilerPass\AssetComponentCompilerPass;
use Tito10047\UX\Sdc\CompilerPass\ComponentNamePass;
use Tito10047\UX\Sdc\Debug\ComponentInspector;
use Tito10047\UX\Sdc\ImportMap\ComponentImportMapEntries;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;
use Tito10047\UX\Sdc\Service\ComponentMetadataResolver;
use Tito10047\UX\Sdc\Service\StimulusControllerNameResolver;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Stimulus\Own\OwnMethod;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Stimulus\Plain\Plain;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Alert\Alert;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\Feed;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\FeedItem;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed\MissingChild;
use Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Homepage\HomepageAction;

#[Asset(path: 'test.css', priority: 5)]
class MockComponent
{
}

class MockRenderer
{
}

final class AssetComponentCompilerPassTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../Service/Fixtures';

    private string $cachePath;

    protected function setUp(): void
    {
        $this->cachePath = sys_get_temp_dir().'/'.uniqid('ux-sdc-compiler-pass-', true).'.php';
        if (file_exists($this->cachePath)) {
            unlink($this->cachePath);
        }
    }

    protected function tearDown(): void
    {
        if (file_exists($this->cachePath)) {
            unlink($this->cachePath);
        }
    }

    public function testProcess(): void
    {
        $container = $this->createContainer(metadataCache: true);

        $pass = new AssetComponentCompilerPass();
        $pass->process($container);

        $this->assertFileExists($this->cachePath);
        $map = require $this->cachePath;

        $this->assertArrayHasKey(MockComponent::class, $map['components']);
        $this->assertSame([], $map['anonymous']);
        $this->assertSame('test.css', $map['components'][MockComponent::class]['assets'][0]['path']);
        $this->assertSame(5, $map['components'][MockComponent::class]['assets'][0]['priority']);
        $this->assertNull($map['components'][MockComponent::class]['template']);
    }

    public function testNothingIsDumpedWithoutMetadataCache(): void
    {
        $container = $this->createContainer(metadataCache: false);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertFileDoesNotExist($this->cachePath);
    }

    /**
     * Switching `metadata_cache` from true to false rebuilds the container in the
     * same cache directory: the file of the previous build must not survive it.
     */
    public function testStaleCacheIsRemovedWithoutMetadataCache(): void
    {
        (new AssetComponentCompilerPass())->process($this->createContainer(metadataCache: true));
        $this->assertFileExists($this->cachePath);

        (new AssetComponentCompilerPass())->process($this->createContainer(metadataCache: false));

        $this->assertFileDoesNotExist($this->cachePath);
    }

    public function testDumpsTheTemplateNextToTheClass(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);

        (new AssetComponentCompilerPass())->process($container);

        $map = require $this->cachePath;
        $this->assertSame('Alert/Alert.html.twig', $map['components'][Alert::class]['template']);
        $this->assertSame(['vendor/explicit.css', 'Alert/Alert.css', 'Alert/Alert.js'], array_column($map['components'][Alert::class]['assets'], 'path'));
        $this->assertSame([], $container->getCompiler()->getLog());
    }

    /**
     * The template is named after the namespace of its Twig path, the assets
     * after the namespace of their AssetMapper path.
     */
    public function testDumpsNamespacedNames(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class);
        $this->addTwigPaths($container, [self::FIXTURES => 'ui']);
        $this->addAssetMapperPaths($container, [self::FIXTURES => 'lib/ui']);

        (new AssetComponentCompilerPass())->process($container);

        $map = require $this->cachePath;
        $this->assertSame('@ui/Alert/Alert.html.twig', $map['components'][Alert::class]['template']);
        $this->assertSame(['vendor/explicit.css', 'lib/ui/Alert/Alert.css', 'lib/ui/Alert/Alert.js'], array_column($map['components'][Alert::class]['assets'], 'path'));
    }

    /**
     * There is no `logger` service while the container is built: what the
     * resolver has to leave out goes to the compiler log, which the kernel keeps
     * for debug containers and the profiler shows.
     */
    public function testFilesOutsideEveryRootAreReportedToTheCompilerLog(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class);

        (new AssetComponentCompilerPass())->process($container);

        $map = require $this->cachePath;
        $this->assertSame(['vendor/explicit.css'], array_column($map['components'][Alert::class]['assets'], 'path'));
        $this->assertNull($map['components'][Alert::class]['template']);

        // Kept for debug:sdc, which reads them from the registry.
        $this->assertSame(
            [realpath(self::FIXTURES . '/Alert/Alert.css'), realpath(self::FIXTURES . '/Alert/Alert.js'), realpath(self::FIXTURES . '/Alert/Alert.html.twig')],
            array_map(static fn (array $problem): string => $problem['context']['file'], $map['components'][Alert::class]['problems']),
        );

        $log = $container->getCompiler()->getLog();
        $this->assertCount(3, $log);
        $this->assertStringStartsWith(AssetComponentCompilerPass::class . ': [warning] Component "' . Alert::class . '": "' . realpath(self::FIXTURES . '/Alert/Alert.css') . '" next to the class is outside every AssetMapper path (none configured)', $log[0]);
        $this->assertStringStartsWith(AssetComponentCompilerPass::class . ': [warning] Component "' . Alert::class . '": the template "' . realpath(self::FIXTURES . '/Alert/Alert.html.twig') . '" next to the class is outside every Twig path (none configured)', $log[2]);
    }

    public function testDumpsNoTemplateForAComponentRegisteredWithOne(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class, tag: ['template' => 'alert.html.twig']);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);

        (new AssetComponentCompilerPass())->process($container);

        $map = require $this->cachePath;
        $this->assertNull($map['components'][Alert::class]['template']);
        $this->assertSame(['vendor/explicit.css', 'Alert/Alert.css', 'Alert/Alert.js'], array_column($map['components'][Alert::class]['assets'], 'path'));
    }

    /**
     * The runtime resolver works from the same roots and registrations as the
     * build-time one, read from the services that use them: Twig paths in
     * their order with the main namespace preferred for a directory registered
     * twice, AssetMapper paths relative to the project directory, components
     * registered with a template or a template method.
     */
    public function testGivesTheRuntimeResolverTheRootsAndExplicitTemplates(): void
    {
        $container = $this->createContainer(metadataCache: false, component: Alert::class, tag: ['template_from_method' => 'template']);
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 3));
        $container->setParameter('fixtures_dir', self::FIXTURES);
        $container->register(ComponentMetadataResolver::class);
        $container->register('other_component', MockComponent::class)->addTag('twig.component', ['key' => 'other']);

        $this->addTwigPaths($container, ['%fixtures_dir%/' => 'component', '%fixtures_dir%' => null, __DIR__ => 'Unit', '/does/not/exist' => null]);
        $this->addAssetMapperPaths($container, ['tests/Unit/Service/Fixtures' => '', __DIR__ . '/' => 'unit', 'missing/' => '']);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentMetadataResolver::class);
        $this->assertSame([realpath(self::FIXTURES) => null, realpath(__DIR__) => 'Unit'], $definition->getArgument('$twigRoots'));
        $this->assertSame([realpath(self::FIXTURES) => '', realpath(__DIR__) => 'unit'], $definition->getArgument('$assetRoots'));
        $this->assertSame([Alert::class], $definition->getArgument('$classesWithExplicitTemplate'));
    }

    /**
     * Without TwigBundle's loader or with AssetMapper disabled there is
     * nothing to resolve against.
     */
    public function testGivesTheRuntimeResolverNoRootsWithoutTheServices(): void
    {
        $container = $this->createContainer(metadataCache: false);
        $container->register(ComponentMetadataResolver::class);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentMetadataResolver::class);
        $this->assertSame([], $definition->getArgument('$twigRoots'));
        $this->assertSame([], $definition->getArgument('$assetRoots'));
        $this->assertSame([], $definition->getArgument('$classesWithExplicitTemplate'));
        $this->assertSame([], $definition->getArgument('$componentClasses'));
        $this->assertSame([], $definition->getArgument('$anonymousComponents'));
    }

    /**
     * #[Asset(component: …)] names a component by class or by name: both
     * resolvers know the names of the component classes, as Twig Components
     * registered them, and of the anonymous components. The build resolves
     * the assets of the components named into the cache, and reports one
     * that does not exist.
     */
    public function testResolvesTheComponentsAnAssetNames(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Feed::class);
        $container->register(ComponentMetadataResolver::class);
        $container->register('feed_item', FeedItem::class)->addTag('twig.component', ['key' => 'Feed:FeedItem']);
        $container->register('alert', Alert::class)->addTag('twig.component', ['key' => 'alert']);
        $container->register('missing_child', MissingChild::class)->addTag('twig.component', ['key' => 'MissingChild']);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);
        $this->addComponentFactory($container, [
            'Feed:Feed' => ['key' => 'Feed:Feed', 'class' => Feed::class],
            'Feed:FeedItem' => ['key' => 'Feed:FeedItem', 'class' => FeedItem::class],
            'alert' => ['key' => 'alert', 'class' => Alert::class],
        ]);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentMetadataResolver::class);
        $this->assertSame(['Feed:Feed' => Feed::class, 'Feed:FeedItem' => FeedItem::class, 'alert' => Alert::class], $definition->getArgument('$componentClasses'));
        $this->assertSame(['Default' => 'components/Default.html.twig', 'Notice' => 'components/Notice.html.twig', 'Panel' => 'components/Panel/index.html.twig', 'Panel:index' => 'components/Panel/index.html.twig'], $definition->getArgument('$anonymousComponents'));

        $map = require $this->cachePath;
        $this->assertSame(
            ['vendor/explicit.css', 'Feed/FeedItem.css', 'components/Notice.css', 'components/Notice.js', 'Alert/Alert.css', 'Alert/Alert.js'],
            array_column($map['components'][Feed::class]['assets'], 'path'),
        );
        $this->assertSame([['message' => '#[Asset(component: "{component}")] names no component: there is no class and no component of that name, so no asset of it is loaded with this one. Use the class of the component or its name, as <twig:…> takes it.', 'context' => ['component' => 'Feed:Missing']]], $map['components'][MissingChild::class]['problems']);
    }

    /**
     * debug:sdc lists the classes of the `twig.component` services that exist,
     * once each, and knows which have an explicit template.
     */
    public function testGivesTheInspectorTheComponents(): void
    {
        $container = $this->createContainer(metadataCache: false, component: Alert::class, tag: ['template' => 'alert.html.twig']);
        $container->register(ComponentInspector::class);
        $container->register('other_component', MockComponent::class)
            ->addTag('twig.component', ['key' => 'other'])
            ->addTag('twig.component', ['key' => 'other_alias']);
        $container->register('missing_component', 'App\\DoesNotExist')->addTag('twig.component', ['key' => 'missing']);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentInspector::class);
        $this->assertSame([Alert::class, MockComponent::class], $definition->getArgument('$componentClasses'));
        $this->assertSame([Alert::class], $definition->getArgument('$classesWithExplicitTemplate'));
    }

    /**
     * The renderers Twig Components hands its Twig runtime (2.21+), keyed as
     * it keys them: by the `key` of the tag, the lowercased component name.
     */
    public function testGivesTheInspectorTheComponentRenderers(): void
    {
        $container = $this->createContainer(metadataCache: false);
        $container->register(ComponentInspector::class);
        $container->register('ux.twig_component.twig.component_runtime')->setArguments([
            new Reference('ux.twig_component.component_renderer'),
            new ServiceLocatorArgument(new TaggedIteratorArgument('ux.twig_component.twig_renderer', indexAttribute: 'key', needsIndexes: true)),
            new Reference('ux.twig_component.component_stack'),
        ]);
        $container->register('icon_runtime', MockRenderer::class)->addTag('ux.twig_component.twig_renderer', ['key' => 'ux:icon']);
        $container->setParameter('renderer.class', MockRenderer::class);
        $container->register('other_runtime', '%renderer.class%')->addTag('ux.twig_component.twig_renderer', ['key' => 'acme:chart']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame(
            ['ux:icon' => MockRenderer::class, 'acme:chart' => MockRenderer::class],
            $container->getDefinition(ComponentInspector::class)->getArgument('$componentRenderers'),
        );
    }

    /**
     * Twig Components 2.20 ignores the tag: its runtime takes the component
     * renderer alone, and renders every component with a template.
     */
    public function testGivesTheInspectorNoRenderersTheTwigRuntimeDoesNotTake(): void
    {
        $container = $this->createContainer(metadataCache: false);
        $container->register(ComponentInspector::class);
        $container->register('ux.twig_component.twig.component_runtime')->setArguments([new Reference('ux.twig_component.component_renderer')]);
        $container->register('icon_runtime', MockRenderer::class)->addTag('ux.twig_component.twig_renderer', ['key' => 'ux:icon']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([], $container->getDefinition(ComponentInspector::class)->getArgument('$componentRenderers'));
    }

    /**
     * The templates of anonymous components, under the name Twig Components
     * gives each and the component names it may know them by: in the
     * anonymous template directory of each main Twig path, in `components/`
     * of each namespaced one, and in ux_components_dir. The templates of the
     * component classes are left out — the one next to a class, and the one
     * Twig Components gives a class.
     */
    public function testGivesTheInspectorTheAnonymousTemplates(): void
    {
        $container = $this->createContainer(metadataCache: false, component: Alert::class);
        $container->register(ComponentInspector::class);
        $this->addTwigPaths($container, [self::FIXTURES, self::FIXTURES . '/Acme' => 'Acme']);
        $this->addComponentFactory($container, ['default' => ['key' => 'default', 'class' => MockComponent::class, 'template' => 'components/Default.html.twig']]);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([
            'components/Notice.html.twig' => ['Notice'],
            'components/Panel/index.html.twig' => ['Panel', 'Panel:index'],
            '@Acme/components/Button.html.twig' => ['Acme:Button'],
        ], $container->getDefinition(ComponentInspector::class)->getArgument('$anonymousTemplates'));
    }

    /**
     * From Symfony 8.2 TwigBundle registers its default path and the form
     * themes with addPath($path, '__main__'), the name Twig's filesystem
     * loader gives the main namespace: such a path is one of the main
     * namespace, not a namespaced one, for the anonymous templates, the
     * template names and the runtime resolver alike.
     */
    public function testTheMainNamespaceRegisteredByName(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class);
        $container->register(ComponentInspector::class);
        $container->register(ComponentMetadataResolver::class);
        $this->addTwigPaths($container, [self::FIXTURES . '/' => 'component', self::FIXTURES => '__main__', self::FIXTURES . '/Acme' => 'Acme']);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([realpath(self::FIXTURES) => null, realpath(self::FIXTURES . '/Acme') => 'Acme'], $container->getDefinition(ComponentMetadataResolver::class)->getArgument('$twigRoots'));
        $this->assertSame([
            'components/Default.html.twig' => ['Default'],
            'components/Notice.html.twig' => ['Notice'],
            'components/Panel/index.html.twig' => ['Panel', 'Panel:index'],
            '@Acme/components/Button.html.twig' => ['Acme:Button'],
        ], $container->getDefinition(ComponentInspector::class)->getArgument('$anonymousTemplates'));

        $map = require $this->cachePath;
        $this->assertSame('Alert/Alert.html.twig', $map['components'][Alert::class]['template']);
    }

    /**
     * ux_components_dir, a Twig path of the main namespace, holds anonymous
     * components under their path, where ComponentDirectoryTemplateFinder
     * finds them — except a template next to a PHP file of the same name,
     * such as the page of a controller, which belongs to that class, and a
     * partial, whose file name starts with `_`. Without
     * `twig_component.anonymous_template_directory` (deprecated in Twig
     * Components 2.x), `components/` is looked in.
     */
    public function testAnonymousTemplatesOfTheComponentDirectory(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class);
        $container->register(ComponentInspector::class);
        $container->setParameter('ux_sdc.ux_components_dir', self::FIXTURES);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), null]);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([
            'components/Default.html.twig' => ['Default'],
            'components/Notice.html.twig' => ['Notice'],
            'components/Panel/index.html.twig' => ['Panel', 'Panel:index'],
            'Acme/components/Button.html.twig' => ['Acme:components:Button'],
            'Sass/Toast.html.twig' => ['Sass:Toast'],
        ], $container->getDefinition(ComponentInspector::class)->getArgument('$anonymousTemplates'), 'The template next to Alert belongs to the class, the one next to the HomepageAction controller to that class, Alert/_row.html.twig is a partial.');

        $map = require $this->cachePath;
        $this->assertSame(['components/Notice.html.twig', 'Acme/components/Button.html.twig', 'Sass/Toast.html.twig'], array_keys($map['anonymous']));
        $this->assertSame(['components/Notice.css', 'components/Notice.js'], array_column($map['anonymous']['components/Notice.html.twig']['assets'], 'path'));
        $this->assertSame([], $map['anonymous']['components/Notice.html.twig']['problems']);
        $this->assertSame('Alert/Alert.html.twig', $map['components'][Alert::class]['template']);
    }

    /**
     * A template of the component directory named like its directory goes by
     * the name of the directory (see ComponentName); the metadata cache keys
     * it by its template all the same.
     */
    public function testNamesAnonymousTemplatesLikeTheirDirectory(): void
    {
        $componentsDir = __DIR__ . '/../Twig/Fixtures';
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true);
        $container->register(ComponentInspector::class);
        $container->register(ComponentMetadataResolver::class);
        $container->setParameter('ux_sdc.ux_components_dir', $componentsDir);
        $this->addTwigPaths($container, [$componentsDir]);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([
            'Tip.html.twig' => ['Tip'],
            'Tip/Tip.html.twig' => ['Tip'],
            'UI/Badge/Badge.html.twig' => ['UI:Badge'],
        ], $container->getDefinition(ComponentInspector::class)->getArgument('$anonymousTemplates'), 'Card/Card.html.twig belongs to the class next to it.');
        $this->assertSame(['Tip' => 'Tip.html.twig', 'UI:Badge' => 'UI/Badge/Badge.html.twig'], $container->getDefinition(ComponentMetadataResolver::class)->getArgument('$anonymousComponents'), 'A name two templates have goes to the first.');
    }

    /**
     * The template ComponentNamePass gave a class, because it shortened its
     * name, is the one Twig Components would have given it: not one the
     * application chose, so the template next to the class is still looked up.
     */
    public function testATemplateComponentNamePassGaveIsNoExplicitTemplate(): void
    {
        $container = $this->createContainer(metadataCache: true, autoDiscovery: true, component: Alert::class, tag: ['key' => 'Alert', 'template' => '/Alert/Alert.html.twig']);
        $container->setParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER, [Alert::class]);
        $container->register(ComponentInspector::class);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([], $container->getDefinition(ComponentInspector::class)->getArgument('$classesWithExplicitTemplate'));
        $map = require $this->cachePath;
        $this->assertSame('Alert/Alert.html.twig', $map['components'][Alert::class]['template']);
    }

    /**
     * Twig Components joins its anonymous template directory and the name
     * with a slash, so an empty directory gives names with a leading one.
     */
    public function testAnEmptyAnonymousTemplateDirectoryIsEveryMainTwigPath(): void
    {
        $container = $this->createContainer(metadataCache: false, component: Alert::class);
        $container->register(ComponentInspector::class);
        $this->addTwigPaths($container, [self::FIXTURES . '/components']);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), '']);

        (new AssetComponentCompilerPass())->process($container);

        $this->assertSame([
            '/Default.html.twig' => ['Default'],
            '/Notice.html.twig' => ['Notice'],
            '/Panel/index.html.twig' => ['Panel', 'Panel:index'],
        ], $container->getDefinition(ComponentInspector::class)->getArgument('$anonymousTemplates'));
    }

    /**
     * The import map gets the components that can have a script: one with
     * #[Asset] wherever it is (Alert, MockComponent), one in an AssetMapper
     * path with auto discovery (HomepageAction),
     * an anonymous one whose template is in an AssetMapper path — not a class
     * elsewhere without either attribute, such as one of another bundle, nor a
     * template outside every AssetMapper path. Without the metadata cache, it
     * gets a resolver of its own, without a logger.
     */
    public function testGivesTheImportMapTheComponentsThatCanHaveAScript(): void
    {
        $container = $this->createContainer(metadataCache: false, autoDiscovery: true, component: Alert::class);
        $container->register(ComponentMetadataResolver::class)->setArgument('$logger', new Reference('logger'))->addTag('monolog.logger');
        $container->register(ComponentImportMapEntries::class);
        $container->register('asset_component', MockComponent::class)->addTag('twig.component', ['key' => 'asset']);
        $container->register('foreign_component', MockRenderer::class)->addTag('twig.component', ['key' => 'foreign']);
        $container->register('mapped_component', HomepageAction::class)->addTag('twig.component', ['key' => 'mapped']);
        $this->addTwigPaths($container, [self::FIXTURES, self::FIXTURES . '/Acme' => 'Acme']);
        $this->addAssetMapperPaths($container, [self::FIXTURES . '/components' => '', self::FIXTURES . '/Homepage' => 'home']);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentImportMapEntries::class);
        $this->assertSame([Alert::class, MockComponent::class, HomepageAction::class], $definition->getArgument('$componentClasses'));
        $this->assertSame(['components/Default.html.twig', 'components/Notice.html.twig', 'components/Panel/index.html.twig'], $definition->getArgument('$anonymousTemplates'), 'Not @Acme/components/Button.html.twig: Acme/ is no AssetMapper path.');

        $resolver = $definition->getArgument('$metadataResolver');
        $this->assertInstanceOf(Definition::class, $resolver);
        $this->assertNull($resolver->getArgument('$logger'));
        $this->assertSame([], $resolver->getTags());
    }

    /**
     * Without auto discovery, a script is declared with an attribute or there
     * is none: an anonymous component cannot have one.
     */
    public function testGivesTheImportMapOnlyTheComponentsWithAnAttributeWithoutAutoDiscovery(): void
    {
        $container = $this->createContainer(metadataCache: false, component: HomepageAction::class);
        $container->register(ComponentMetadataResolver::class);
        $container->register(ComponentImportMapEntries::class);
        $container->register('asset_component', MockComponent::class)->addTag('twig.component', ['key' => 'asset']);
        $this->addTwigPaths($container, [self::FIXTURES]);
        $this->addAssetMapperPaths($container, [self::FIXTURES => '']);
        $container->register('ux.twig_component.component_template_finder', \stdClass::class)->setArguments([new Reference('twig.loader'), 'components/']);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentImportMapEntries::class);
        $this->assertSame([MockComponent::class], $definition->getArgument('$componentClasses'));
        $this->assertSame([], $definition->getArgument('$anonymousTemplates'));
    }

    /**
     * With the metadata cache on, the import map reads the registry: no
     * resolver is built for it.
     */
    public function testGivesTheImportMapNoResolverWithMetadataCache(): void
    {
        $container = $this->createContainer(metadataCache: true);
        $container->register(ComponentMetadataResolver::class);
        $container->register(ComponentImportMapEntries::class);

        (new AssetComponentCompilerPass())->process($container);

        $definition = $container->getDefinition(ComponentImportMapEntries::class);
        $this->assertNull($definition->getArgument('$metadataResolver'));
        $this->assertSame([MockComponent::class], $definition->getArgument('$componentClasses'));
    }

    /**
     * With the metadata cache on, whether a component in the namespace
     * exposes a `controller` of its own is worked out when the container is
     * built; without it, on render.
     */
    public function testGivesTheControllerNameResolverTheOwnControllerVariables(): void
    {
        foreach ([true, false] as $metadataCache) {
            $container = $this->createContainer(metadataCache: $metadataCache, component: OwnMethod::class);
            $container->setParameter('ux_sdc.component_namespace', 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Component\\');
            $container->register(StimulusControllerNameResolver::class)->setArguments(['%ux_sdc.component_namespace%']);
            $container->register('plain_component', Plain::class)->addTag('twig.component', ['key' => 'plain']);
            $container->register('outside_component', MockComponent::class)->addTag('twig.component', ['key' => 'outside']);

            (new AssetComponentCompilerPass())->process($container);

            $arguments = $container->getDefinition(StimulusControllerNameResolver::class)->getArguments();
            if ($metadataCache) {
                $this->assertSame([OwnMethod::class => [true, false], Plain::class => [false, false]], $arguments['$ownControllerVariables']);
            } else {
                $this->assertArrayNotHasKey('$ownControllerVariables', $arguments);
            }
        }
    }

    /**
     * The templates of the component classes come from the configuration
     * TwigComponentPass gives the component factory: without it, the pass ran
     * too early, or Twig Components changed.
     */
    public function testFailsOnAComponentFactoryWithoutComponentConfiguration(): void
    {
        $container = $this->createContainer(metadataCache: false);
        $container->register('ux.twig_component.component_factory', \stdClass::class)
            ->setArguments([null, null, null, null, new AbstractArgument('Added in TwigComponentPass.')]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"ux.twig_component.component_factory"');

        (new AssetComponentCompilerPass())->process($container);
    }

    public function testFailsOnAnAssetMapperRepositoryItDoesNotKnow(): void
    {
        $container = $this->createContainer(metadataCache: false);
        $container->register('asset_mapper.repository', \stdClass::class)->setArguments([new Reference('somewhere')]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"asset_mapper.repository"');

        (new AssetComponentCompilerPass())->process($container);
    }

    /**
     * As TwigBundle registers them: addPath($path) for the main namespace.
     *
     * @param array<int|string, string|null> $paths
     */
    private function addTwigPaths(ContainerBuilder $container, array $paths): void
    {
        $loader = $container->register('twig.loader.native_filesystem', \stdClass::class);

        foreach ($paths as $path => $namespace) {
            if (\is_int($path)) {
                [$path, $namespace] = [$namespace, null];
            }

            $loader->addMethodCall('addPath', null === $namespace ? [$path] : [$path, $namespace]);
        }
    }

    /**
     * As TwigComponentPass sets it: the configuration of each component, fifth argument.
     *
     * @param array<string, array<string, string>> $config
     */
    private function addComponentFactory(ContainerBuilder $container, array $config): void
    {
        $container->register('ux.twig_component.component_factory', \stdClass::class)->setArguments([null, null, null, null, $config]);
    }

    /**
     * As FrameworkBundle sets them: the directory => namespace map, first argument.
     *
     * @param array<string, string> $paths
     */
    private function addAssetMapperPaths(ContainerBuilder $container, array $paths): void
    {
        $container->register('asset_mapper.repository', \stdClass::class)->setArguments([$paths, '%kernel.project_dir%']);
    }

    /**
     * @param class-string          $component
     * @param array<string, string> $tag
     */
    private function createContainer(bool $metadataCache, bool $autoDiscovery = false, string $component = MockComponent::class, array $tag = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('ux_sdc.auto_discovery', $autoDiscovery);
        $container->setParameter(AssetComponentCompilerPass::METADATA_CACHE_PARAMETER, $metadataCache);

        $registryDefinition = new Definition(SdcMetadataRegistry::class);
        $registryDefinition->setArgument('$cachePath', $this->cachePath);
        $container->setDefinition(SdcMetadataRegistry::class, $registryDefinition);

        $componentDefinition = new Definition($component);
        $componentDefinition->addTag('twig.component', ['key' => 'test_component', ...$tag]);
        $container->setDefinition('test_component_service', $componentDefinition);

        return $container;
    }
}
