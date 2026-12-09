<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\CompilerPass;

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\UX\Sdc\Attribute\Asset;
use Tito10047\UX\Sdc\Attribute\AsSdcComponent;
use Tito10047\UX\Sdc\Debug\ComponentInspector;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;
use Tito10047\UX\Sdc\ImportMap\ComponentImportMapEntries;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;
use Tito10047\UX\Sdc\Service\ComponentMetadata;
use Tito10047\UX\Sdc\Service\ComponentMetadataResolver;
use Tito10047\UX\Sdc\Service\ComponentName;
use Tito10047\UX\Sdc\Service\StimulusControllerNameResolver;
use Tito10047\UX\Sdc\Twig\ComponentDirectoryTemplateFinder;
use Twig\Loader\FilesystemLoader;

/**
 * Collects what the resolver needs to know about the application — its Twig
 * paths, its AssetMapper paths and the components registered with an explicit
 * template — for the runtime resolver and for the build-time one, hands the
 * components, anonymous ones included, to `debug:sdc`, and, with
 * `ux_sdc.metadata_cache` on, dumps the metadata of every component into
 * `sdc_metadata.php`.
 *
 * The paths are read from the services they configure, after every extension
 * has loaded: the Twig filesystem loader and the AssetMapper repository. That
 * is the list each of them actually uses — `twig.default_path`, `twig.paths`,
 * bundle templates, `framework.asset_mapper.paths` and bundle public
 * directories, normalised and merged — rather than a second reading of the
 * raw configuration.
 *
 * Components that Twig Components renders with a service of its own rather than
 * a template (`UX:Icon` of symfony/ux-icons) are read the same way: from the
 * renderers its Twig runtime is given.
 *
 * @phpstan-import-type SdcMetadataCache from SdcMetadataRegistry
 * @phpstan-import-type SdcComponentAsset from ComponentMetadata
 * @phpstan-import-type SdcProblem from ComponentMetadata
 *
 * @internal
 */
final class AssetComponentCompilerPass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    /**
     * Whether the metadata is resolved at build time, as resolved by SdcExtension
     * from `ux_sdc.metadata_cache`: always a boolean.
     *
     * A build parameter (leading dot): it is not dumped into the compiled container.
     */
    public const METADATA_CACHE_PARAMETER = '.ux_sdc.metadata_cache';

    /**
     * Below the default priority, after Twig Components' TwigComponentPass has
     * named the component classes and their templates.
     */
    public const PRIORITY = -8;

    private const TWIG_LOADER = 'twig.loader.native_filesystem';
    private const ASSET_MAPPER_REPOSITORY = 'asset_mapper.repository';
    private const COMPONENT_FACTORY = 'ux.twig_component.component_factory';
    private const COMPONENT_TEMPLATE_FINDER = 'ux.twig_component.component_template_finder';
    private const COMPONENT_RUNTIME = 'ux.twig_component.twig.component_runtime';

    /**
     * The tag of the services that render a component without a template,
     * keyed by the lowercased component name (symfony/ux-icons tags its runtime
     * with `ux:icon`). Twig Components hands them to its Twig runtime from 2.21 on.
     */
    private const TWIG_RENDERER_TAG = 'ux.twig_component.twig_renderer';

    /**
     * The directory of a bundle's Twig path Twig Components looks anonymous
     * components up in: `@Acme/components/Button.html.twig` is `<twig:Acme:Button>`.
     */
    private const BUNDLE_ANONYMOUS_DIRECTORY = 'components';

    public function process(ContainerBuilder $container): void
    {
        $twigRoots = $this->collectTwigRoots($container);
        $assetRoots = $this->collectAssetMapperRoots($container);
        $componentClasses = $this->collectComponentClasses($container);
        $classesWithExplicitTemplate = $this->collectClassesWithExplicitTemplate($container);

        $metadataCache = true === $container->getParameter(self::METADATA_CACHE_PARAMETER);

        // Validated as a boolean node by the bundle configuration.
        $autoDiscovery = (bool) $container->getParameter('ux_sdc.auto_discovery');

        /** @var list<string> $sassDirectories */
        $sassDirectories = $container->hasParameter(SdcExtension::SASS_DIRECTORIES_PARAMETER) ? $container->getParameter(SdcExtension::SASS_DIRECTORIES_PARAMETER) : [];

        // Only looks templates up; the anonymous components are needed before
        // the resolver below can be built.
        $locator = new ComponentMetadataResolver($twigRoots, $assetRoots, $autoDiscovery);
        $anonymousTemplates = $this->collectAnonymousTemplates($container, $twigRoots, $locator, $componentClasses);

        // What #[Asset(component: …)] may name a component by.
        $componentClassesByName = $this->collectComponentClassesByName($container);
        $anonymousComponentsByName = self::indexAnonymousComponentsByName($anonymousTemplates);

        // Both pipelines resolve against the same roots and registrations. Only
        // a compiler pass sees them complete, which is why the runtime resolver
        // gets them from here and not from SdcExtension.
        if ($container->hasDefinition(ComponentMetadataResolver::class)) {
            $container->getDefinition(ComponentMetadataResolver::class)
                ->setArgument('$twigRoots', $twigRoots)
                ->setArgument('$assetRoots', $assetRoots)
                ->setArgument('$classesWithExplicitTemplate', $classesWithExplicitTemplate)
                ->setArgument('$componentClasses', $componentClassesByName)
                ->setArgument('$anonymousComponents', $anonymousComponentsByName);
        }

        // With the metadata cache on, files the resolver has to leave out are
        // reported to the compiler log, the build-time counterpart of the
        // `logger` service, which does not exist yet. The kernel keeps that log
        // for debug containers only (and the profiler shows it), so the resolver
        // is told it runs in debug: in a production build the report goes
        // nowhere without any further check. Without the cache, the runtime
        // resolver reports them on render; this one only names templates.
        $resolver = new ComponentMetadataResolver(
            $twigRoots,
            $assetRoots,
            $autoDiscovery,
            $metadataCache ? new CompilerLogLogger($container, $this) : null,
            $metadataCache,
            $classesWithExplicitTemplate,
            $componentClassesByName,
            $anonymousComponentsByName,
            $sassDirectories,
        );

        if ($container->hasDefinition(ComponentInspector::class)) {
            $container->getDefinition(ComponentInspector::class)
                ->setArgument('$componentClasses', $componentClasses)
                ->setArgument('$classesWithExplicitTemplate', $classesWithExplicitTemplate)
                ->setArgument('$anonymousTemplates', $anonymousTemplates)
                ->setArgument('$componentRenderers', $this->collectComponentRenderers($container));
        }

        if ($container->hasDefinition(ComponentImportMapEntries::class) && $container->hasDefinition(ComponentMetadataResolver::class)) {
            // A resolver of its own, without a logger: the files it has to
            // leave out are reported when their component renders, not on
            // every page that has an import map. With the metadata cache on,
            // the entries come from the registry, and no resolver is built
            // for each import map.
            $silentResolver = $metadataCache ? null : (clone $container->getDefinition(ComponentMetadataResolver::class))
                ->setArgument('$logger', null)
                ->clearTags();

            $container->getDefinition(ComponentImportMapEntries::class)
                ->setArgument('$metadataResolver', $silentResolver)
                ->setArgument('$componentClasses', $this->filterScriptCandidates($container, $componentClasses, $assetRoots, $autoDiscovery))
                ->setArgument('$anonymousTemplates', $this->filterScriptTemplateCandidates(array_keys($anonymousTemplates), $resolver, $assetRoots, $autoDiscovery));
        }

        // The reflection StimulusControllerNameResolver would do on render,
        // done here with the rest of the build-time metadata.
        if ($metadataCache && $container->hasDefinition(StimulusControllerNameResolver::class)) {
            $container->getDefinition(StimulusControllerNameResolver::class)
                ->setArgument('$ownControllerVariables', $this->collectOwnControllerVariables($container, $componentClasses));
        }

        if (!$container->hasDefinition(SdcMetadataRegistry::class)) {
            return;
        }

        $registryDefinition = $container->getDefinition(SdcMetadataRegistry::class);
        $cachePath = $container->getParameterBag()->resolveValue($registryDefinition->getArgument('$cachePath'));

        if (!$metadataCache) {
            // The metadata is resolved on render. A file left behind by an earlier
            // build with the cache on would describe components as they were then;
            // the registry does not read it, but nothing should be left to mislead.
            if (file_exists($cachePath)) {
                unlink($cachePath);
            }

            return;
        }

        $this->dumpCache($cachePath, [
            'components' => $this->resolveComponents($componentClasses, $resolver),
            'anonymous' => $this->resolveAnonymousComponents(array_keys($anonymousTemplates), $resolver),
        ]);
    }

    /**
     * The directories of the Twig filesystem loader, in the order Twig looks
     * templates up, as registered by TwigBundle: `addPath($path)` or, from
     * Symfony 8.2 on, `addPath($path, '__main__')` for the main namespace,
     * `addPath($path, $namespace)` for any other.
     *
     * @return array<string, string|null> existing directories, as real paths, => namespace (null for the main one)
     */
    private function collectTwigRoots(ContainerBuilder $container): array
    {
        if (!$container->hasDefinition(self::TWIG_LOADER)) {
            return [];
        }

        $roots = [];
        foreach ($container->getDefinition(self::TWIG_LOADER)->getMethodCalls() as [$method, $arguments]) {
            if ('addPath' !== $method || !isset($arguments[0]) || !\is_string($arguments[0])) {
                continue;
            }

            $namespace = isset($arguments[1]) && \is_string($arguments[1]) && '' !== $arguments[1] && FilesystemLoader::MAIN_NAMESPACE !== $arguments[1] ? $arguments[1] : null;
            $realPath = $this->resolveDirectory($container, $arguments[0]);

            // `ux_sdc.ux_components_dir` is registered twice, in the main
            // namespace and as @component: the main namespace is kept, so its
            // templates keep the names they have always had.
            if (null !== $realPath && (!\array_key_exists($realPath, $roots) || null === $namespace)) {
                $roots[$realPath] = $namespace;
            }
        }

        return $roots;
    }

    /**
     * The directories of the AssetMapper repository, in the order AssetMapper
     * looks assets up. Its first constructor argument has been the map of
     * directory => namespace FrameworkBundle builds from
     * `framework.asset_mapper.paths` since AssetMapper exists.
     *
     * @return array<string, string> existing directories, as real paths, => namespace ('' for none)
     */
    private function collectAssetMapperRoots(ContainerBuilder $container): array
    {
        // Absent when AssetMapper is disabled.
        if (!$container->hasDefinition(self::ASSET_MAPPER_REPOSITORY)) {
            return [];
        }

        $arguments = $container->getDefinition(self::ASSET_MAPPER_REPOSITORY)->getArguments();
        $paths = $arguments[0] ?? $arguments['$paths'] ?? null;
        if (!\is_array($paths)) {
            throw new LogicException(\sprintf('UX SDC cannot read the AssetMapper paths: the first argument of the "%s" service is not the array of paths it expects (%s). This version of AssetMapper is not supported.', self::ASSET_MAPPER_REPOSITORY, get_debug_type($paths)));
        }

        $roots = [];
        foreach ($paths as $path => $namespace) {
            if (!\is_string($path) || !\is_string($namespace)) {
                continue;
            }

            $realPath = $this->resolveDirectory($container, $path);
            if (null !== $realPath && !\array_key_exists($realPath, $roots)) {
                $roots[$realPath] = $namespace;
            }
        }

        return $roots;
    }

    /**
     * Components whose registration names their template: the `template`
     * argument of #[AsTwigComponent] and its subclasses, or of a `twig.component`
     * tag registered by hand. TwigComponent only fills in a default template
     * for a tag that names none, and does so in its own copy of the tag, so the
     * tags still say what the application chose — except for the classes
     * ComponentNamePass gave the default template, because it shortened their
     * name.
     *
     * @return list<string>
     */
    private function collectClassesWithExplicitTemplate(ContainerBuilder $container): array
    {
        $classes = [];

        $defaultTemplateClasses = $container->hasParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER) ? $container->getParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER) : [];
        $defaultTemplateClasses = array_fill_keys(\is_array($defaultTemplateClasses) ? $defaultTemplateClasses : [], true);

        foreach ($container->findTaggedServiceIds('twig.component') as $id => $tags) {
            foreach ($tags as $tag) {
                if (!isset($tag['template']) && !isset($tag['template_from_method'])) {
                    continue;
                }

                $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());
                if (\is_string($class) && !isset($defaultTemplateClasses[$class])) {
                    $classes[] = $class;
                }

                break;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The services Twig Components renders components with instead of a
     * template: `{{ component('UX:Icon') }}` and `<twig:UX:Icon />` call the
     * renderer keyed `ux:icon` and never look for a template.
     *
     * They are read from the argument of the Twig runtime of Twig Components
     * that collects them, and keyed the way that argument keys them, so a
     * version that does not take them (2.20) has none, and a component it
     * renders with a template is not mistaken for one rendered without.
     *
     * @return array<string, string> key (a lowercased component name) => class of the renderer, or its service ID when the class is not known
     */
    private function collectComponentRenderers(ContainerBuilder $container): array
    {
        if (!$container->hasDefinition(self::COMPONENT_RUNTIME)) {
            return [];
        }

        foreach ($container->getDefinition(self::COMPONENT_RUNTIME)->getArguments() as $argument) {
            $renderers = $argument instanceof ServiceLocatorArgument ? $argument->getTaggedIteratorArgument() : null;

            if ($renderers instanceof TaggedIteratorArgument && self::TWIG_RENDERER_TAG === $renderers->getTag()) {
                return array_map(
                    static function (Reference $reference) use ($container): string {
                        $class = $container->getParameterBag()->resolveValue($container->findDefinition((string) $reference)->getClass());

                        return \is_string($class) ? $class : (string) $reference;
                    },
                    $this->findAndSortTaggedServices($renderers, $container),
                );
            }
        }

        return [];
    }

    /**
     * Resolves a configured directory the way Twig and AssetMapper do: relative
     * to the project directory unless absolute.
     *
     * @return string|null the real path; null when the directory does not exist
     */
    private function resolveDirectory(ContainerBuilder $container, string $path): ?string
    {
        $parameterBag = $container->getParameterBag();
        $resolved = $container->resolveEnvPlaceholders($parameterBag->unescapeValue($parameterBag->resolveValue($path)), true);
        if (!\is_string($resolved) || '' === $resolved) {
            return null;
        }

        if (!(new Filesystem())->isAbsolutePath($resolved) && $container->hasParameter('kernel.project_dir')) {
            $projectDir = $container->getParameter('kernel.project_dir');
            if (\is_string($projectDir)) {
                $resolved = $projectDir . '/' . $resolved;
            }
        }

        $realPath = realpath($resolved);

        return false !== $realPath && is_dir($realPath) ? $realPath : null;
    }

    /**
     * The classes of the `twig.component` services that exist.
     *
     * @return list<class-string>
     */
    private function collectComponentClasses(ContainerBuilder $container): array
    {
        $classes = [];

        foreach (array_keys($container->findTaggedServiceIds('twig.component')) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());

            if (\is_string($class) && class_exists($class)) {
                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The name of each component class, as Twig Components registered it
     * (from the component configuration TwigComponentPass hands its factory).
     *
     * @return array<string, string> component name => class
     */
    private function collectComponentClassesByName(ContainerBuilder $container): array
    {
        $config = $container->hasDefinition(self::COMPONENT_FACTORY) ? $container->getDefinition(self::COMPONENT_FACTORY)->getArguments()[4] ?? null : null;
        if (!\is_array($config)) {
            return [];
        }

        $classes = [];
        foreach ($config as $name => $component) {
            $class = \is_array($component) && isset($component['class']) ? $container->getParameterBag()->resolveValue($component['class']) : null;

            if (\is_string($name) && \is_string($class)) {
                $classes[$name] = $class;
            }
        }

        return $classes;
    }

    /**
     * @param array<string, list<string>> $anonymousTemplates template name => component names, the most likely first
     *
     * @return array<string, string> component name => template; a name two templates may have goes to the first
     */
    private static function indexAnonymousComponentsByName(array $anonymousTemplates): array
    {
        $templates = [];
        foreach ($anonymousTemplates as $template => $names) {
            foreach ($names as $name) {
                $templates[$name] ??= $template;
            }
        }

        return $templates;
    }

    /**
     * @param list<class-string> $componentClasses
     *
     * @return array<class-string, array{bool, bool}> per class in `component_namespace`, as StimulusControllerNameResolver::findOwnControllerVariable() returns it
     */
    private function collectOwnControllerVariables(ContainerBuilder $container, array $componentClasses): array
    {
        $namespace = $container->hasParameter('ux_sdc.component_namespace') ? $container->getParameter('ux_sdc.component_namespace') : null;
        $nameResolver = new StimulusControllerNameResolver(\is_string($namespace) ? $namespace : null);

        $variables = [];
        foreach ($componentClasses as $class) {
            if (null !== $nameResolver->resolve($class)) {
                $variables[$class] = StimulusControllerNameResolver::findOwnControllerVariable($class);
            }
        }

        return $variables;
    }

    /**
     * The component classes that can have a script, for the import map: those
     * declaring one with #[Asset] or #[AsSdcComponent], and, with auto
     * discovery, those in a directory of the AssetMapper paths — a script next
     * to any other class is left out by the resolver anyway. A component of a
     * bundle that does not use this bundle (EasyAdmin's, say) is none of them,
     * so it is not resolved for every import map with the metadata cache off.
     *
     * The list is fixed when the container is built. A class file is tracked
     * as a resource (ReflectionClassResource, attributes included), so adding
     * an #[Asset] rebuilds a debug container; a script added next to a class
     * of the list is still seen without one.
     *
     * @param list<class-string>    $componentClasses
     * @param array<string, string> $assetRoots       real path => namespace
     *
     * @return list<class-string>
     */
    private function filterScriptCandidates(ContainerBuilder $container, array $componentClasses, array $assetRoots, bool $autoDiscovery): array
    {
        $candidates = [];

        foreach ($componentClasses as $class) {
            $reflection = $container->getReflectionClass($class, false);
            if (null === $reflection) {
                continue;
            }

            if ([] !== $reflection->getAttributes(Asset::class) || [] !== $reflection->getAttributes(AsSdcComponent::class)) {
                $candidates[] = $class;

                continue;
            }

            $fileName = $reflection->getFileName();
            if ($autoDiscovery && false !== $fileName && self::isInRoots(\dirname($fileName), $assetRoots)) {
                $candidates[] = $class;
            }
        }

        return $candidates;
    }

    /**
     * The anonymous components that can have a script, for the import map:
     * with auto discovery, those whose template is in a directory of the
     * AssetMapper paths, as the script next to it has to be.
     *
     * @param list<string>          $templates
     * @param array<string, string> $assetRoots real path => namespace
     *
     * @return list<string>
     */
    private function filterScriptTemplateCandidates(array $templates, ComponentMetadataResolver $resolver, array $assetRoots, bool $autoDiscovery): array
    {
        if (!$autoDiscovery) {
            return [];
        }

        return array_values(array_filter(
            $templates,
            static fn (string $template): bool => null !== ($file = $resolver->locateTemplate($template)) && self::isInRoots(\dirname($file), $assetRoots),
        ));
    }

    /**
     * @param array<string, string> $roots real path => namespace
     */
    private static function isInRoots(string $directory, array $roots): bool
    {
        $directory = (realpath($directory) ?: $directory) . DIRECTORY_SEPARATOR;

        foreach (array_keys($roots) as $root) {
            if (str_starts_with($directory, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The templates of anonymous components: every `.html.twig` file of the
     * directories Twig Components looks anonymous components up in, under the
     * name it gives the template, with the names it may know the component by.
     *
     *  - `twig_component.anonymous_template_directory` in each Twig path of
     *    the main namespace: `components/Alert.html.twig` is `<twig:Alert>`;
     *  - `components/` in each namespaced Twig path:
     *    `@Acme/components/Button.html.twig` is `<twig:Acme:Button>`;
     *  - `ux_sdc.ux_components_dir`, where ComponentDirectoryTemplateFinder
     *    looks them up, named by ComponentName: `UI/Badge.html.twig` is
     *    `<twig:UI:Badge>`, and so is `UI/Badge/Badge.html.twig`.
     *
     * Of the names, the one that resolves to the template is only known once
     * Twig Components runs (`index.html.twig` is the template of its directory
     * from Twig Components 2.32 on, a template may be shadowed by another, a
     * class may take the name), so `debug:sdc` checks them then. Here, only the
     * templates of classes are left out: the template named in the
     * registration of a component class or given to it by Twig Components by
     * default, the `.html.twig` file named after a component class, next to it
     * — used by the class or not, it belongs to the class — and, in the
     * component directory, any template next to a PHP file of the same name,
     * such as the page of a controller, and any partial, a template whose file
     * name starts with `_` (see ComponentDirectoryTemplateFinder, which does not
     * find them either).
     *
     * @param array<string, string|null> $twigRoots        existing directories, as real paths, => namespace (null for the main one)
     * @param list<class-string>         $componentClasses
     *
     * @return array<string, list<string>> template name => component names, the most likely first
     */
    private function collectAnonymousTemplates(ContainerBuilder $container, array $twigRoots, ComponentMetadataResolver $resolver, array $componentClasses): array
    {
        $directories = [];

        $anonymousDirectory = $this->readAnonymousTemplateDirectory($container);
        foreach ($twigRoots as $root => $namespace) {
            if (null === $namespace) {
                // Joined as Twig Components joins it: the directory, then "/".
                $directories[] = [$root, $anonymousDirectory, rtrim($anonymousDirectory, '/') . '/', '', false];
            } else {
                $directories[] = [$root, self::BUNDLE_ANONYMOUS_DIRECTORY, '@' . $namespace . '/' . self::BUNDLE_ANONYMOUS_DIRECTORY . '/', $namespace . ':', false];
            }
        }

        $componentsDir = $container->hasParameter('ux_sdc.ux_components_dir') ? $container->getParameter('ux_sdc.ux_components_dir') : null;
        $componentsDir = \is_string($componentsDir) ? $this->resolveDirectory($container, $componentsDir) : null;
        // Looked up only when the directory is a Twig path, under the namespace SdcExtension gives it.
        if (null !== $componentsDir && \array_key_exists($componentsDir, $twigRoots)) {
            $directories[] = [$componentsDir, '', '', '', true];
        }

        $classTemplates = $this->collectClassTemplateFiles($container, $resolver, $componentClasses);

        $templates = [];
        foreach ($directories as [$root, $directory, $templatePrefix, $namePrefix, $isComponentsDir]) {
            foreach (self::findTemplates($root . ('' === trim($directory, '/') ? '' : '/' . trim($directory, '/'))) as $relativePath) {
                $template = $templatePrefix . $relativePath;

                $file = $resolver->locateTemplate($template);
                if (null === $file || isset($classTemplates[$file]) || isset($templates[$template])) {
                    continue;
                }

                // The rules of ComponentDirectoryTemplateFinder, which is what
                // finds the templates of this directory at runtime.
                if ($isComponentsDir && (ComponentDirectoryTemplateFinder::isPartial($relativePath) || ComponentDirectoryTemplateFinder::belongsToClass($root . '/' . $relativePath))) {
                    continue;
                }

                $path = substr($relativePath, 0, -\strlen('.html.twig'));
                $name = $namePrefix . ($isComponentsDir ? ComponentName::fromSegments(explode('/', $path)) : str_replace('/', ':', $path));

                // From Twig Components 2.32 on, `Alert/index.html.twig` is `<twig:Alert>`.
                $templates[$template] = str_ends_with($name, ':index') && ':index' !== $name
                    ? [substr($name, 0, -\strlen(':index')), $name]
                    : [$name];
            }
        }

        return $templates;
    }

    /**
     * `twig_component.anonymous_template_directory`, as Twig Components hands
     * it to its template finder. Not set at all, which Twig Components 2.x
     * still accepts (deprecated), its finder looks in `components/` first.
     */
    private function readAnonymousTemplateDirectory(ContainerBuilder $container): string
    {
        if (!$container->hasDefinition(self::COMPONENT_TEMPLATE_FINDER)) {
            return 'components';
        }

        $directory = $container->getDefinition(self::COMPONENT_TEMPLATE_FINDER)->getArguments()[1] ?? null;
        if (null === $directory) {
            return 'components';
        }

        $directory = $container->getParameterBag()->resolveValue($directory);
        if (!\is_string($directory)) {
            throw new LogicException(\sprintf('UX SDC cannot read the directory of anonymous components: the second argument of the "%s" service is not the string it expects (%s). This version of Twig Components is not supported.', self::COMPONENT_TEMPLATE_FINDER, get_debug_type($directory)));
        }

        return $directory;
    }

    /**
     * The template files of the component classes, which no anonymous
     * component renders: the template Twig Components gives each class (from
     * the component configuration TwigComponentPass hands its factory), and
     * the `.html.twig` file named after the class, next to it.
     *
     * @param list<class-string> $componentClasses
     *
     * @return array<string, true> real paths
     */
    private function collectClassTemplateFiles(ContainerBuilder $container, ComponentMetadataResolver $resolver, array $componentClasses): array
    {
        $files = [];

        foreach ($componentClasses as $class) {
            $reflectionClass = new \ReflectionClass($class);
            $classFile = $reflectionClass->getFileName();
            if (false === $classFile) {
                continue;
            }

            $template = realpath(\dirname($classFile) . '/' . $reflectionClass->getShortName() . '.html.twig');
            if (false !== $template) {
                $files[$template] = true;
            }
        }

        if (!$container->hasDefinition(self::COMPONENT_FACTORY)) {
            return $files;
        }

        $config = $container->getDefinition(self::COMPONENT_FACTORY)->getArguments()[4] ?? null;
        if (!\is_array($config)) {
            throw new LogicException(\sprintf('UX SDC cannot read the templates of the component classes: the fifth argument of the "%s" service is not the component configuration it expects (%s). This version of Twig Components is not supported.', self::COMPONENT_FACTORY, get_debug_type($config)));
        }

        foreach ($config as $component) {
            $template = \is_array($component) && isset($component['template']) && \is_string($component['template'])
                ? $resolver->locateTemplate($component['template'])
                : null;

            if (null !== $template) {
                $files[$template] = true;
            }
        }

        return $files;
    }

    /**
     * @return list<string> the `.html.twig` files under the directory, relative to it, with forward slashes, sorted
     */
    private static function findTemplates(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $templates = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.html.twig')) {
                $templates[] = str_replace('\\', '/', substr($file->getPathname(), \strlen($directory) + 1));
            }
        }

        sort($templates);

        return $templates;
    }

    /**
     * @param list<string> $componentClasses
     *
     * @return array<string, array{assets: list<SdcComponentAsset>, template: string|null, problems: list<SdcProblem>}>
     */
    private function resolveComponents(array $componentClasses, ComponentMetadataResolver $resolver): array
    {
        $metadata = [];

        foreach ($componentClasses as $class) {
            $componentMetadata = $resolver->resolve($class);

            if (!$componentMetadata->isEmpty()) {
                $metadata[$class] = [
                    'assets' => $componentMetadata->assets,
                    'template' => $componentMetadata->template,
                    'problems' => $componentMetadata->problems,
                ];
            }
        }

        return $metadata;
    }

    /**
     * @param list<string> $templates
     *
     * @return array<string, array{assets: list<SdcComponentAsset>, problems: list<SdcProblem>}>
     */
    private function resolveAnonymousComponents(array $templates, ComponentMetadataResolver $resolver): array
    {
        $metadata = [];

        foreach ($templates as $template) {
            $componentMetadata = $resolver->resolveAnonymous($template);

            if (!$componentMetadata->isEmpty()) {
                $metadata[$template] = [
                    'assets' => $componentMetadata->assets,
                    'problems' => $componentMetadata->problems,
                ];
            }
        }

        return $metadata;
    }

    /**
     * @param SdcMetadataCache $data
     */
    private function dumpCache(string $path, array $data): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $content = '<?php return ' . var_export($data, true) . ';';
        file_put_contents($path, $content);
    }
}
