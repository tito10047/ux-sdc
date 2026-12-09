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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Tito10047\UX\Sdc\Service\ComponentName;

/**
 * Names the component classes of `component_namespace` without a repeated
 * last segment: `App\Component\UI\Alert\Alert` is `UI:Alert`, not
 * `UI:Alert:Alert` (see ComponentName).
 *
 * Twig Components names a class without an explicit name after its namespace
 * relative to the matching `twig_component.defaults` entry, which SdcExtension
 * prepends for `component_namespace`. Its TwigComponentPass takes the `key` of
 * a `twig.component` tag as the name when there is one, and has done so in
 * every supported version, so this pass gives that key to the tags without
 * one, right before TwigComponentPass runs. Everything Twig Components builds
 * from the name — the component factory, the Live Component URLs,
 * `debug:twig-component` — then has the short one, and nothing of Twig
 * Components that is internal has to be decorated.
 *
 * The name is the only thing that changes. A tag Twig Components would have
 * given the template `UI/Alert/Alert.html.twig` by default, derived from the
 * long name, gets that template from here: the default template of a class
 * stays where it was. Those classes are listed in a build parameter, so that
 * AssetComponentCompilerPass does not take the template for one the
 * application chose. An explicit name (`#[AsSdcComponent('X')]`,
 * `#[AsTwigComponent('X')]`, a `key` of the tag) is left alone, and so is a
 * class outside `component_namespace`.
 *
 * Twig Components fails only when two automatic names are the same, while an
 * explicit name silently replaces the component that has it. Two names made
 * the same by dropping a segment fail too, whichever other name it is:
 * `App\Component\UI\Alert` and `App\Component\UI\Alert\Alert` would otherwise
 * both be `UI:Alert`, and one of them would never be rendered.
 *
 * Runs after the autoconfiguration (priority 100), which tags the classes
 * carrying #[AsTwigComponent] and its subclasses, and before TwigComponentPass
 * (default priority, 0).
 *
 * @internal
 */
final class ComponentNamePass implements CompilerPassInterface
{
    public const PRIORITY = 1;

    /**
     * The classes whose tag this pass gave the template Twig Components would
     * give them by default.
     *
     * A build parameter (leading dot): it is not dumped into the compiled container.
     */
    public const DEFAULT_TEMPLATE_CLASSES_PARAMETER = '.ux_sdc.default_template_classes';

    private const TAG = 'twig.component';

    /** Set by TwigComponentExtension, removed by TwigComponentPass. */
    private const DEFAULTS_PARAMETER = 'ux.twig_component.component_defaults';

    /** Twig Components 2.x without `twig_component.defaults`: the short class name is the name. */
    private const LEGACY_AUTONAMING_PARAMETER = 'ux.twig_component.legacy_autonaming';

    public function process(ContainerBuilder $container): void
    {
        $container->setParameter(self::DEFAULT_TEMPLATE_CLASSES_PARAMETER, []);

        $namespace = $container->hasParameter('ux_sdc.component_namespace') ? $container->getParameter('ux_sdc.component_namespace') : null;
        if (!\is_string($namespace) || '' === $namespace || !$container->hasParameter(self::DEFAULTS_PARAMETER) || $container->hasParameter(self::LEGACY_AUTONAMING_PARAMETER)) {
            return;
        }

        $componentDefaults = $container->getParameter(self::DEFAULTS_PARAMETER);
        if (!\is_array($componentDefaults)) {
            return;
        }

        // Every name a tag ends up with => the classes that have it, and the
        // name the class would have had for one this pass shortens.
        $owners = [];
        // Service ID => tag index => [name, template or null to leave it]
        $renamed = [];

        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            if (!\is_string($class)) {
                continue;
            }

            foreach ($tags as $index => $tag) {
                if (\array_key_exists('key', $tag)) {
                    if (\is_string($tag['key'])) {
                        $owners[$tag['key']][] = [$class, null];
                    }

                    continue;
                }

                // No defaults: TwigComponentPass reports the class.
                $defaults = self::findMatchingDefaults($class, $componentDefaults);
                if (null === $defaults) {
                    continue;
                }

                $segments = explode('\\', substr($class, \strlen($defaults['namespace'])));
                $longName = self::prefix(implode(ComponentName::SEPARATOR, $segments), $defaults);

                if (!str_starts_with($class, $namespace) || !ComponentName::endsWithRepeatedSegment($segments)) {
                    $owners[$longName][] = [$class, null];

                    continue;
                }

                $name = self::prefix(ComponentName::fromSegments($segments), $defaults);
                $owners[$name][] = [$class, $longName];
                $renamed[$id][$index] = [$name, isset($tag['template']) ? null : self::defaultTemplate($segments, $defaults)];
            }
        }

        self::failOnCollision($owners);

        $defaultTemplateClasses = [];
        foreach ($renamed as $id => $names) {
            $definition = $container->getDefinition($id);
            $tags = $definition->getTag(self::TAG);
            $definition->clearTag(self::TAG);

            foreach ($tags as $index => $tag) {
                if (isset($names[$index])) {
                    [$tag['key'], $template] = $names[$index];

                    if (null !== $template) {
                        $tag['template'] = $template;
                        $defaultTemplateClasses[] = $container->getParameterBag()->resolveValue($definition->getClass());
                    }
                }

                $definition->addTag(self::TAG, $tag);
            }
        }

        $container->setParameter(self::DEFAULT_TEMPLATE_CLASSES_PARAMETER, array_values(array_unique($defaultTemplateClasses)));
    }

    /**
     * @param array<string, list<array{string, string|null}>> $owners name => [class, the name it would have had, null when it was not shortened]
     */
    private static function failOnCollision(array $owners): void
    {
        foreach ($owners as $name => $classes) {
            if (\count($classes) < 2 || [] === array_filter(array_column($classes, 1))) {
                continue;
            }

            $described = array_map(
                static fn (array $owner): string => null === $owner[1]
                    ? \sprintf('"%s"', $owner[0])
                    : \sprintf('"%s" (its directory repeats the class name, so "%s" became "%s")', $owner[0], $owner[1], $name),
                $classes,
            );

            throw new LogicException(\sprintf('The component classes %s are all named "%s", so only one of them could be rendered. Give one of them an explicit name with #[AsSdcComponent(\'…\')] or #[AsTwigComponent(\'…\')], or move or rename one of the classes.', implode(' and ', $described), $name));
        }
    }

    /**
     * The entry of `twig_component.defaults` TwigComponentPass names the class
     * after: the first whose namespace the class is in.
     *
     * @param array<mixed> $componentDefaults
     *
     * @return array{namespace: string, template_directory?: string|null, name_prefix?: string|null}|null
     */
    private static function findMatchingDefaults(string $class, array $componentDefaults): ?array
    {
        foreach ($componentDefaults as $namespace => $defaults) {
            if (\is_string($namespace) && str_starts_with($class, $namespace)) {
                return ['namespace' => $namespace] + (\is_array($defaults) ? $defaults : []);
            }
        }

        return null;
    }

    /**
     * @param array{name_prefix?: string|null} $defaults
     */
    private static function prefix(string $name, array $defaults): string
    {
        $prefix = $defaults['name_prefix'] ?? null;

        return null !== $prefix && '' !== $prefix ? $prefix . ComponentName::SEPARATOR . $name : $name;
    }

    /**
     * The template TwigComponentPass gives a class by default, from its name
     * without the prefix: `<template_directory>/UI/Alert/Alert.html.twig`.
     *
     * @param list<string>                             $segments
     * @param array{template_directory?: string|null} $defaults
     */
    private static function defaultTemplate(array $segments, array $defaults): string
    {
        $directory = $defaults['template_directory'] ?? 'components';

        return \sprintf('%s/%s.html.twig', rtrim($directory, '/'), implode('/', $segments));
    }
}
