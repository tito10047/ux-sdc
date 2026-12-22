<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\DependencyInjection;

use Nelmio\SecurityBundle\NelmioSecurityBundle;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Config\FileLocator;
use Tito10047\UX\Sdc\CompilerPass\AssetComponentCompilerPass;
use Tito10047\UX\Sdc\CompilerPass\ComponentRoutesCompilerPass;
use Tito10047\UX\Sdc\CompilerPass\StimulusControllerPathsCompilerPass;
use Tito10047\UX\Sdc\Csp\NelmioNonceProvider;
use Tito10047\UX\Sdc\Debug\ComponentInspector;
use Tito10047\UX\Sdc\ImportMap\ComponentImportMapEntries;
use Tito10047\UX\Sdc\EventListener\AssetResponseListener;
use Tito10047\UX\Sdc\EventListener\ComponentRenderListener;
use Tito10047\UX\Sdc\EventListener\DevComponentRenderListener;
use Tito10047\UX\Sdc\Response\PageAssetInjector;
use Tito10047\UX\Sdc\SdcBundle;
use Tito10047\UX\Sdc\Routing\ComponentRouteLoader;
use Symfony\UX\Icons\IconFactory;
use Symfony\UX\Icons\IconRegistryInterface;
use Tito10047\UX\Sdc\Icons\Command\ImportComponentIconCommand;
use Tito10047\UX\Sdc\Icons\ComponentIconFinder;
use Tito10047\UX\Sdc\Icons\ComponentIconRegistry;
use Tito10047\UX\Sdc\Icons\Twig\ComponentIconExtension;
use Tito10047\UX\Sdc\Icons\Twig\ComponentIconNodeVisitor;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;
use Tito10047\UX\Sdc\Service\ComponentMetadataResolver;
use Tito10047\UX\Sdc\Twig\AssetExtension;

/**
 * Loads the `ux_sdc` configuration and prepends the Twig, AssetMapper and
 * Twig Components configuration the component directory needs.
 *
 * @internal
 */
final class SdcExtension extends Extension implements PrependExtensionInterface
{
    /**
     * The Twig namespace `ux_components_dir` is registered under, besides the
     * main one: `@component/Alert/Alert.html.twig` names a file of that
     * directory and of no other.
     */
    public const TWIG_NAMESPACE = 'component';

    /**
     * Deprecated since 1.0, removed in 2.0: use `ux_sdc.ux_components_dir`.
     */
    private const LEGACY_COMPONENTS_DIR_PARAMETER = 'app.ui_components.dir';

    /**
     * The directories whose `.scss` files sass-bundle compiles for the
     * components, read by ComponentMetadataResolver and by
     * AssetComponentCompilerPass for the build-time one. Empty without the
     * Sass integration.
     */
    public const SASS_DIRECTORIES_PARAMETER = '.ux_sdc.sass_directories';

    private const SASS_BUNDLE = 'Symfonycasts\SassBundle\SymfonycastsSassBundle';

    public function getAlias(): string
    {
        return 'ux_sdc';
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');

        // The web profiler panel. ProfilerCompilerPass takes it out again
        // when the container has no profiler.
        if (true === $this->kernelDebug($container)) {
            $loader->load('profiler.php');
        }

        $container->setParameter('ux_sdc.auto_discovery', $config['auto_discovery']);
        $container->setParameter('ux_sdc.ux_components_dir', $config['ux_components_dir']);
        $container->setParameter(
            self::SASS_DIRECTORIES_PARAMETER,
            $this->isSassEnabled($container, $this->isConfigEnabled($container, $config['sass'])) ? [$config['ux_components_dir']] : [],
        );

        // Read by StimulusControllerPathsCompilerPass, which adds the component
        // directory to the controller paths StimulusBundle resolved.
        $container->setParameter(
            StimulusControllerPathsCompilerPass::ENABLED_PARAMETER,
            $this->isConfigEnabled($container, $config['stimulus']),
        );

        $this->registerMetadataResolver($container, $config);
        $this->registerIcons($container, $config);

        // One decision, made here and read by AssetComponentCompilerPass too: the
        // pass dumps the metadata cache exactly when the listener reading it is kept.
        $metadataCache = $this->isMetadataCacheEnabled($container, $config['metadata_cache']);
        $container->setParameter(AssetComponentCompilerPass::METADATA_CACHE_PARAMETER, $metadataCache);
        $container->removeDefinition($metadataCache ? DevComponentRenderListener::class : ComponentRenderListener::class);
        foreach ([ComponentInspector::class, ComponentImportMapEntries::class] as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setArgument('$metadataCache', $metadataCache);
            }
        }

        $this->registerNelmioNonceProvider($container);

        // Printed by render_component_assets(), looked for by the listener,
        // replaced by the injector.
        foreach ([AssetExtension::class, AssetResponseListener::class, PageAssetInjector::class] as $id) {
            $container->getDefinition($id)->setArgument('$placeholder', $config['placeholder']);
        }

        // The loader is a controller of the bundle's package, registered by
        // StimulusBundle; without it the attribute would name nothing.
        if ($config['stimulus']['attach_loader'] && $this->hasStimulusBundle($container)) {
            $container->getDefinition(PageAssetInjector::class)
                ->setArgument('$loaderController', SdcBundle::STIMULUS_CONTROLLER);
        }

        if (null !== $config['csp_nonce_provider']) {
            $container->getDefinition(PageAssetInjector::class)
                ->setArgument('$nonceProvider', new Reference($config['csp_nonce_provider']));
        }

        $namespace = isset($config['component_namespace']) ? self::normalizeNamespace((string) $config['component_namespace']) : null;
        $container->setParameter('ux_sdc.component_namespace', $namespace);
        $container->setParameter('ux_sdc.maker.css_layer', $config['maker']['css_layer']);

        $uxComponentsDir = $container->resolveEnvPlaceholders($config['ux_components_dir'], true);

        if (null !== $namespace) {
            // Not created yet: prepend() makes the container track the
            // directory, so that it is rebuilt once the directory exists.
            if (file_exists($uxComponentsDir)) {
                $this->registerClasses($container, $namespace, $uxComponentsDir);
            }
        }

        $this->configureRouting($container, $namespace, $this->isConfigEnabled($container, $config['routing']), $uxComponentsDir);

        // The old name of ux_sdc.ux_components_dir, kept for BC until 2.0. The
        // app.* parameters belong to the application, not to a bundle.
        $container->setParameter(self::LEGACY_COMPONENTS_DIR_PARAMETER, $config['ux_components_dir']);
        $container->deprecateParameter(self::LEGACY_COMPONENTS_DIR_PARAMETER, 'tito10047/ux-sdc', '1.0', 'The parameter "%s" is deprecated, use "ux_sdc.ux_components_dir" instead.');

        $container->register(SdcMetadataRegistry::class)
            ->setArguments([
                '$cachePath' => '%kernel.cache_dir%/sdc_metadata.php',
                '$cacheEnabled' => $metadataCache,
                '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('monolog.logger', ['channel' => 'ux_sdc'])
            ->setPublic(true); // Set to true for easier testing in Integration tests
    }

    public function prepend(ContainerBuilder $container): void
    {
        $configs = $container->getExtensionConfig('ux_sdc');

        $config = [];
        foreach ($configs as $c) {
            $config = array_merge($config, $c);
        }

        $uxComponentsDir = $config['ux_components_dir'] ?? '%kernel.project_dir%/src_component';
        $uxComponentsDir = $container->resolveEnvPlaceholders($uxComponentsDir, true);

        // Right after `composer require`, before the first component is made,
        // the directory does not exist yet, and both Twig's FilesystemLoader and
        // AssetMapper (in debug) throw on a path that does not exist: Twig as
        // soon as the "twig" service is created, which took down every page of
        // the application. The directory is therefore registered only once it
        // exists, the way TwigBundle treats its own default path, and the
        // container tracks its existence so that a debug container is rebuilt
        // when it appears. A container that is never rebuilt — production,
        // warmed up before the directory was created — keeps going without it.
        $uxComponentsDirPath = $this->filesystemPath($container, $uxComponentsDir);
        $container->addResource(new FileExistenceResource($uxComponentsDirPath));
        $uxComponentsDirExists = is_dir($uxComponentsDirPath);

        if ($uxComponentsDirExists) {
            $container->prependExtensionConfig('twig', [
                'paths' => [
                    rtrim($uxComponentsDir, DIRECTORY_SEPARATOR) => null,
                    $uxComponentsDir.DIRECTORY_SEPARATOR => self::TWIG_NAMESPACE,
                ],
            ]);
        }

        $paths = [];
        if ($uxComponentsDirExists) {
            $paths[] = $uxComponentsDir;
        }
        if ($this->isAssetMapperAvailable($container)) {
            $paths[__DIR__.'/../../assets/controllers'] = '@tito10047/ux-sdc';
        }
        $assetMapper = ['paths' => $paths];
        if ($uxComponentsDirExists && $this->excludesTemplatesFromAssetMap($container, $config)) {
            $assetMapper['excluded_patterns'] = [self::templateExclusionPattern($uxComponentsDir)];
        }
        $sass = $uxComponentsDirExists && $this->isSassEnabled($container, self::isRawConfigEnabled($container, $config['sass'] ?? null));
        if ($sass) {
            $assetMapper['excluded_patterns'][] = self::globDirectory($uxComponentsDir) . '/{*/,}_*.scss';
            $this->prependSassRoot($container, $uxComponentsDir);
        }
        $container->prependExtensionConfig('framework', [
            'asset_mapper' => $assetMapper,
        ]);

        if (isset($config['component_namespace'])) {
            $namespace = self::normalizeNamespace((string) $config['component_namespace']);
            $container->prependExtensionConfig('twig_component', [
                'defaults' => [
                    $namespace => [
                        'template_directory' => '',
                    ],
                ],
            ]);
        }
    }

    /**
     * Component-local icons. Everything is registered only when ux-icons is
     * installed; ComponentIconsCompilerPass removes it again when its bundle
     * is not enabled.
     *
     * @param array<string, mixed> $config
     */
    private function registerIcons(ContainerBuilder $container, array $config): void
    {
        // IconFactory arrived in ux-icons 2.36.1; older versions leave the feature off.
        if (!($config['icons']['enabled'] ?? false) || !interface_exists(IconRegistryInterface::class) || !class_exists(IconFactory::class)) {
            return;
        }

        $componentsDir = $config['ux_components_dir'];
        $subdir = $config['icons']['subdir'] ?? '';

        $container->register('ux_sdc.icons.registry', ComponentIconRegistry::class)
            ->setArguments([
                new Reference('.ux_icons.icon_factory'),
                $componentsDir,
                $subdir,
                ($config['icons']['fallback_to_global'] ?? true) ? new Reference('.ux_icons.local_svg_icon_registry') : null,
            ])
            // in front of the local (10) and the Iconify (-10) registries
            ->addTag('ux_icons.registry', ['priority' => 20]);

        $container->register('ux_sdc.icons.node_visitor', ComponentIconNodeVisitor::class)
            ->setArguments([$componentsDir, []]);

        $container->register('ux_sdc.icons.twig_extension', ComponentIconExtension::class)
            ->setArguments([new Reference('ux_sdc.icons.node_visitor')])
            ->addTag('twig.extension');

        $container->register('ux_sdc.icons.finder', ComponentIconFinder::class)
            ->setArguments([$componentsDir, $subdir]);

        $container->register('ux_sdc.icons.command.import', ImportComponentIconCommand::class)
            ->setArguments([
                new Reference('.ux_icons.iconify'),
                new Reference('ux.twig_component.component_factory', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                $componentsDir,
                $subdir,
            ])
            ->addTag('console.command', ['command' => 'ux:sdc:icons:import']);
    }

    /**
     * Whether the Sass integration is on: configured so, and sass-bundle there
     * to do the compiling. Globs in `symfonycasts_sass.root_sass`, which the
     * integration adds, arrived in sass-bundle 0.10 along with its
     * SassFileHelper; an older version would hand the glob to Sass as a file
     * name, so the integration stays off with it.
     */
    private function isSassEnabled(ContainerBuilder $container, bool $configured): bool
    {
        if (!$configured || !class_exists('Symfonycasts\\SassBundle\\SassFileHelper') || !$container->hasParameter('kernel.bundles')) {
            return false;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        return \in_array(self::SASS_BUNDLE, $bundles, true);
    }

    /**
     * Whether an unprocessed `canBeDisabled()` node is on, as prepend() sees it:
     * false, or an "enabled" key that is false, turns it off.
     */
    private static function isRawConfigEnabled(ContainerBuilder $container, mixed $node): bool
    {
        $node = $container->resolveEnvPlaceholders($node, true);

        if (\is_array($node)) {
            $node = $node['enabled'] ?? true;
        }

        return false !== $node;
    }

    /**
     * Adds the .scss files of the component directory to the Sass roots of
     * sass-bundle. `root_sass` is a list, so the application's own entries are
     * kept next to it; its default (`assets/styles/app.scss`) applies only when
     * no configuration sets the list, and is therefore added along with it when
     * the application sets none.
     */
    private function prependSassRoot(ContainerBuilder $container, string $uxComponentsDir): void
    {
        $root = rtrim($uxComponentsDir, '/\\') . '/**/*.scss';
        $roots = [$root];
        $rootPath = $this->sassRootPath($container, $root);

        $configured = false;
        foreach ($container->getExtensionConfig('symfonycasts_sass') as $config) {
            if (!isset($config['root_sass'])) {
                continue;
            }

            $configured = true;
            // sass-bundle rejects a root listed twice, compared once the
            // parameters are resolved; the application may write it either way.
            foreach ((array) $config['root_sass'] as $listed) {
                if (\is_string($listed) && $this->sassRootPath($container, $listed) === $rootPath) {
                    return;
                }
            }
        }

        if (!$configured) {
            array_unshift($roots, ...$this->defaultSassRoots($container));
        }

        $container->prependExtensionConfig('symfonycasts_sass', ['root_sass' => $roots]);
    }

    /**
     * A Sass root as the path it stands for: parameters resolved, relative to
     * the project directory, as sass-bundle resolves it, and canonical. A root
     * naming a parameter not defined yet is taken as written.
     */
    private function sassRootPath(ContainerBuilder $container, string $root): string
    {
        $root = $container->resolveEnvPlaceholders($root, true);

        try {
            $resolved = $container->getParameterBag()->resolveValue($root);
            if (\is_string($resolved)) {
                $root = $resolved;
            }
        } catch (ParameterNotFoundException) {
            // Defined later in the build; compared as written.
        }

        return Path::canonicalize($this->filesystemPath($container, $root));
    }

    /**
     * The `root_sass` sass-bundle uses when no configuration sets it, read
     * from its configuration tree.
     *
     * @return list<string>
     */
    private function defaultSassRoots(ContainerBuilder $container): array
    {
        $extension = $container->getExtension('symfonycasts_sass');
        $configuration = $extension instanceof ConfigurationExtensionInterface ? $extension->getConfiguration([], $container) : null;
        $tree = $configuration?->getConfigTreeBuilder()->buildTree();
        $node = $tree instanceof ArrayNode ? ($tree->getChildren()['root_sass'] ?? null) : null;

        if (null === $node || !$node->hasDefaultValue()) {
            return [];
        }

        return array_values(array_filter((array) $node->getDefaultValue(), 'is_string'));
    }

    private function hasStimulusBundle(ContainerBuilder $container): bool
    {
        if (!$container->hasParameter('kernel.bundles')) {
            return false;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        return \in_array('Symfony\UX\StimulusBundle\StimulusBundle', $bundles, true);
    }

    /**
     * The adapter for NelmioSecurityBundle, available to `csp_nonce_provider` when
     * the bundle is enabled. It refers to Nelmio's CSP listener, which exists only
     * with Nelmio's `csp` feature on; unless `csp_nonce_provider` selects it, the
     * adapter is private and unused, and the container removes it without
     * resolving that reference.
     */
    private function registerNelmioNonceProvider(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('kernel.bundles')) {
            return;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        if (!\in_array(NelmioSecurityBundle::class, $bundles, true)) {
            return;
        }

        $container->register(NelmioNonceProvider::class, NelmioNonceProvider::class)
            ->setArguments([new Reference('nelmio_security.csp_listener')]);
    }

    /**
     * The "ux_sdc" route import loads the component directory when routing is
     * enabled and there is a component namespace — without one, the bundle
     * registers no component classes to route. Otherwise it loads nothing, and
     * with routing disabled ComponentRoutesCompilerPass also keeps the classes
     * of the namespace out of Symfony 7.4's `resource: routing.controllers`.
     */
    private function configureRouting(ContainerBuilder $container, ?string $namespace, bool $enabled, string $uxComponentsDir): void
    {
        $routed = $enabled && null !== $namespace;

        $container->getDefinition(ComponentRouteLoader::class)
            ->replaceArgument(0, $routed ? $this->filesystemPath($container, $uxComponentsDir) : null)
            ->replaceArgument(1, $routed ? $namespace : null);

        $container->setParameter('ux_sdc.routing.enabled', $enabled);
        $container->setParameter(ComponentRoutesCompilerPass::DISABLED_NAMESPACE_PARAMETER, $routed ? null : $namespace);
    }

    /**
     * The directory a configured path names on the filesystem: parameters and
     * environment variables resolved, unescaped, and relative to the project
     * directory unless absolute — as Twig and AssetMapper read it.
     */
    private function filesystemPath(ContainerBuilder $container, string $path): string
    {
        $unescaped = $container->getParameterBag()->unescapeValue($path);
        if (\is_string($unescaped)) {
            $path = $unescaped;
        }

        if ((new Filesystem())->isAbsolutePath($path) || !$container->hasParameter('kernel.project_dir')) {
            return $path;
        }

        $projectDir = $container->getParameter('kernel.project_dir');

        return \is_string($projectDir) ? $projectDir.'/'.$path : $path;
    }

    /**
     * Resolves `metadata_cache`, where "auto" follows kernel.debug: a debug
     * container resolves metadata on render, any other uses the build-time cache.
     * The environment name plays no part, so `staging` or `prod_debug` get the
     * pipeline their debug flag calls for.
     */
    private function isMetadataCacheEnabled(ContainerBuilder $container, bool|string $metadataCache): bool
    {
        if (\is_bool($metadataCache)) {
            return $metadataCache;
        }

        // Configuration lets through nothing else but environment variable
        // placeholders. The value picks services when the container is built,
        // so it could never follow a variable that changes afterwards.
        if ('auto' !== $metadataCache) {
            throw new InvalidConfigurationException('The "ux_sdc.metadata_cache" option cannot come from an environment variable: it selects services when the container is built. Set it to true, false or "auto".');
        }

        // Every kernel sets it. A container built without one is a production
        // build as far as anything else is concerned, so it gets the cache.
        if (!$container->hasParameter('kernel.debug')) {
            return true;
        }

        $isDebug = $this->kernelDebug($container);

        if (null === $isDebug) {
            $debug = $container->resolveEnvPlaceholders($container->getParameter('kernel.debug'), true);

            throw new InvalidConfigurationException(\sprintf('The "ux_sdc.metadata_cache" option is "auto", which follows the "kernel.debug" parameter, but that parameter resolves to %s, which cannot be read as a boolean. Set "ux_sdc.metadata_cache" to true or false.', \is_scalar($debug) ? var_export($debug, true) : get_debug_type($debug)));
        }

        return !$isDebug;
    }

    /**
     * kernel.debug, which may be bound to an environment variable. The services
     * that depend on it are chosen now, once, so the variable is read now, at
     * build time.
     *
     * @return bool|null null when the container has no such parameter, or it cannot be read as a boolean
     */
    private function kernelDebug(ContainerBuilder $container): ?bool
    {
        if (!$container->hasParameter('kernel.debug')) {
            return null;
        }

        $debug = $container->resolveEnvPlaceholders($container->getParameter('kernel.debug'), true);

        return \is_bool($debug) ? $debug : filter_var($debug, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
    }

    /**
     * The bundle's own configuration is not processed yet when prepend() runs,
     * so the raw value is read here the way Symfony merges a scalar: last wins.
     *
     * @param array<string, mixed> $config
     */
    private function excludesTemplatesFromAssetMap(ContainerBuilder $container, array $config): bool
    {
        $exclude = $container->resolveEnvPlaceholders($config['exclude_templates_from_asset_map'] ?? true, true);

        // Anything that is not a boolean is rejected by Configuration once
        // load() processes the same value, so it is not interpreted here.
        return false !== $exclude;
    }

    /**
     * Builds the glob that keeps every Twig template of the component
     * directory out of the asset map.
     *
     * FrameworkBundle compiles `excluded_patterns` with
     * Glob::toRegex($glob, true, false), anchored at both ends, and
     * AssetMapperRepository matches it against the absolute path of each file,
     * built from the realpath() of the mapped directory and normalised to
     * forward slashes. That is the same in Symfony 6.4, 7.x and 8.x. Hence:
     *
     *  - the directory goes in as its realpath(), with forward slashes, or a
     *    symlinked or "../"-containing path would never match;
     *  - `*` crosses `/` (strict wildcard slash is off), so one pattern covers
     *    templates in nested component directories too;
     *  - glob metacharacters in the directory name are escaped. `[` and `]`
     *    have no escape in Symfony's Glob (they reach the regex untouched),
     *    so each becomes `?`, which matches any single character;
     *  - `%` is doubled, because the pattern is resolved as a container
     *    parameter once more before FrameworkBundle reads it.
     */
    private static function templateExclusionPattern(string $uxComponentsDir): string
    {
        return self::globDirectory($uxComponentsDir) . '/*.twig';
    }

    /**
     * The component directory as the start of an `excluded_patterns` glob,
     * without a trailing slash; see templateExclusionPattern().
     */
    private static function globDirectory(string $uxComponentsDir): string
    {
        $directory = realpath($uxComponentsDir);
        if (false === $directory) {
            $directory = $uxComponentsDir;
        }

        $directory = rtrim(str_replace('\\', '/', $directory), '/');

        return strtr($directory, [
            '*' => '\\*',
            '?' => '\\?',
            '{' => '\\{',
            '}' => '\\}',
            '[' => '?',
            ']' => '?',
            '%' => '%%',
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerMetadataResolver(ContainerBuilder $container, array $config): void
    {
        $container->register(ComponentMetadataResolver::class)
            ->setArguments([
                // The roots and the components with an explicit template are set
                // by AssetComponentCompilerPass, which sees those of the application.
                '$twigRoots' => [],
                '$assetRoots' => [],
                '$autoDiscoveryEnabled' => $config['auto_discovery'],
                '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                '$debug' => '%kernel.debug%',
                '$classesWithExplicitTemplate' => [],
                // The value, not a `%…%` reference: DependencyInjection 6.4.0 does not
                // inline an array parameter, and a build parameter is gone at runtime.
                '$sassDirectories' => $container->getParameter(self::SASS_DIRECTORIES_PARAMETER),
            ])
            ->addTag('monolog.logger', ['channel' => 'ux_sdc']);
    }

    /**
     * `component_namespace` with exactly one trailing backslash, the form the
     * class registration and the `defaults` of Twig Components expect.
     */
    private static function normalizeNamespace(string $namespace): string
    {
        return rtrim($namespace, '\\') . '\\';
    }

    private function registerClasses(ContainerBuilder $container, string $namespace, string $resource): void
    {
        $loader = new class ($container, new FileLocator()) extends \Symfony\Component\DependencyInjection\Loader\PhpFileLoader {
            public function doRegister(string $namespace, string $resource): void
            {
                $prototype = (new \Symfony\Component\DependencyInjection\Definition())
                    ->setAutowired(true)
                    ->setAutoconfigured(true);

                $this->registerClasses($prototype, $namespace, $resource);
            }
        };

        $loader->doRegister($namespace, $resource);
    }
    private function isAssetMapperAvailable(ContainerBuilder $container): bool
    {
        if (!interface_exists(AssetMapperInterface::class)) {
            return false;
        }

        if (!$container->hasParameter('kernel.bundles_metadata')) {
            return false;
        }

        // FrameworkBundle 6.3 to 8.1 provides the AssetMapper configuration;
        // from Symfony 8.2 AssetMapperBundle does (as StimulusBundle checks).
        $bundlesMetadata = $container->getParameter('kernel.bundles_metadata');
        if (!isset($bundlesMetadata['FrameworkBundle'])) {
            return false;
        }

        return isset($bundlesMetadata['AssetMapperBundle'])
            || is_file($bundlesMetadata['FrameworkBundle']['path'].'/Resources/config/asset_mapper.php');
    }
}
