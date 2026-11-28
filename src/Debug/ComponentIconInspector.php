<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Debug;

use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRegistryInterface;
use Tito10047\UX\Sdc\Icons\ComponentIconName;
use Tito10047\UX\Sdc\Icons\Twig\ComponentIconNodeVisitor;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;

/**
 * Describes the component-local icons of a component for `debug:sdc`: the SVG
 * files next to its template, the `sdc:…` name each goes by, and the bare
 * names its template uses.
 *
 * The names a template uses are found the way the template is compiled: it is
 * parsed with the Twig environment of the application, so that
 * ComponentIconNodeVisitor rewrites its constant bare names, and the
 * rewritten `ux_icon('…')` and `<twig:ux:icon name="…">` calls are read off
 * the tree. A name that is not a constant (`ux_icon(icon)`, an icon passed as
 * a prop) is only known on render, and is not seen. A bare name without a file
 * next to the template renders the global icon of that name with
 * `ux_sdc.icons.fallback_to_global` on: it is flagged only when there is none.
 *
 * @phpstan-import-type ReportedIcon from ComponentReport
 *
 * @internal
 */
final class ComponentIconInspector
{
    /**
     * @param ComponentIconNodeVisitor|null $nodeVisitor    absent when the ux-icons bundle is not enabled: there are no component icons then
     * @param IconRegistryInterface|null    $globalRegistry the local registry of ux-icons (assets/icons) with `fallback_to_global` on, null with it off
     */
    public function __construct(
        private readonly Environment $twig,
        private readonly string $componentsDir,
        private readonly string $subdir,
        private readonly ?ComponentIconNodeVisitor $nodeVisitor,
        private readonly ?IconRegistryInterface $globalRegistry,
    ) {
    }

    /**
     * @param list<string> $problems
     *
     * @return list<ReportedIcon>|null null when the template is not in the component directory, or component icons are off
     */
    public function inspect(string $template, array &$problems): ?array
    {
        if (null === $this->nodeVisitor) {
            return null;
        }

        try {
            $source = $this->twig->getLoader()->getSourceContext($template);
        } catch (TwigError) {
            return null;
        }

        $root = realpath($this->componentsDir);
        $path = realpath($source->getPath());
        if (false === $root || false === $path) {
            return null;
        }

        $root = rtrim($root, \DIRECTORY_SEPARATOR);
        $directory = \dirname($path);
        if ($directory !== $root && !str_starts_with($directory, $root . \DIRECTORY_SEPARATOR)) {
            return null;
        }

        $iconDirectory = $directory . ('' !== trim($this->subdir, '/') ? \DIRECTORY_SEPARATOR . trim($this->subdir, '/') : '');
        $relativeIconDirectory = substr($iconDirectory, \strlen($root) + 1);

        $icons = [];
        foreach (glob($iconDirectory . \DIRECTORY_SEPARATOR . '*.svg') ?: [] as $file) {
            $name = basename($file, '.svg');
            $fullName = ComponentIconName::forDirectory($root, $directory, $name);
            $relativeFile = ('' === $relativeIconDirectory ? '' : $relativeIconDirectory . '/') . basename($file);

            if (null === $fullName) {
                $problems[] = \sprintf('The icon file "%s" has no icon name: a name is lowercase letters and digits in words joined by "-" (rename it, e.g. to "%s.svg"), and so is each directory of its path.', str_replace('\\', '/', $relativeFile), ComponentIconName::segment($name));
            }

            $icons[$name] = ['name' => $name, 'full_name' => $fullName, 'file' => str_replace('\\', '/', $relativeFile), 'used' => false, 'global' => null];
        }

        $used = $this->usedIcons($source);
        if (null === $used) {
            foreach ($icons as $name => $icon) {
                $icons[$name]['used'] = null;
            }

            return array_values($icons);
        }

        foreach ($used as $fullName) {
            $parsed = ComponentIconName::parse($fullName);
            // Only the bare names written in this template: any other "sdc:…"
            // name was written in full, and points at another component.
            if (null === $parsed || ComponentIconName::forDirectory($root, $directory, $parsed[1]) !== $fullName) {
                continue;
            }
            $name = $parsed[1];

            if (isset($icons[$name])) {
                $icons[$name]['used'] = true;

                continue;
            }

            $global = null !== $this->globalRegistry && $this->hasGlobalIcon($name);
            $icons[$name] = ['name' => $name, 'full_name' => $fullName, 'file' => null, 'used' => true, 'global' => $global];

            if (!$global) {
                $problems[] = null === $this->globalRegistry
                    ? \sprintf('The template "%s" uses the icon "%s", which is not in the component directory ("%s/%s.svg" does not exist), and "ux_sdc.icons.fallback_to_global" is off: it renders as "Icon not found".', $template, $name, str_replace('\\', '/', $relativeIconDirectory), $name)
                    : \sprintf('The template "%s" uses the icon "%s", which is neither in the component directory ("%s/%s.svg" does not exist) nor a global icon of ux-icons: it renders as "Icon not found". Add the file, or import it with "bin/console ux:sdc:icons:import".', $template, $name, str_replace('\\', '/', $relativeIconDirectory), $name);
            }
        }

        ksort($icons);

        return array_values($icons);
    }

    private function hasGlobalIcon(string $name): bool
    {
        try {
            $this->globalRegistry?->get($name);

            return true;
        } catch (IconNotFoundException) {
            return false;
        }
    }

    /**
     * The constant icon names of the template, once compiled.
     *
     * @return list<string>|null null when the template does not compile
     */
    private function usedIcons(\Twig\Source $source): ?array
    {
        try {
            $module = $this->twig->parse($this->twig->tokenize($source));
        } catch (TwigError) {
            return null;
        }

        $names = [];
        $this->collect($module, $names);

        return array_keys($names);
    }

    /**
     * @param array<string, true> $names
     */
    private function collect(Node $node, array &$names): void
    {
        if ($node instanceof FunctionExpression && $node->hasNode('arguments')) {
            $name = match (strtolower((string) $node->getAttribute('name'))) {
                'ux_icon' => self::argument($node->getNode('arguments'), 0, 'name'),
                'component' => self::iconComponentName($node->getNode('arguments')),
                default => null,
            };

            if (\is_string($value = $name?->getAttribute('value'))) {
                $names[$value] = true;
            }
        }

        foreach ($node as $child) {
            $this->collect($child, $names);
        }
    }

    private static function iconComponentName(Node $arguments): ?ConstantExpression
    {
        $component = self::argument($arguments, 0, 'name');
        if (null === $component || !\is_string($component->getAttribute('value')) || 'ux:icon' !== strtolower($component->getAttribute('value'))) {
            return null;
        }

        $props = self::argumentNode($arguments, 1, 'props');
        if (!$props instanceof ArrayExpression) {
            return null;
        }

        foreach ($props->getKeyValuePairs() as $pair) {
            if ($pair['key'] instanceof ConstantExpression && 'name' === $pair['key']->getAttribute('value')) {
                return $pair['value'] instanceof ConstantExpression ? $pair['value'] : null;
            }
        }

        return null;
    }

    private static function argument(Node $arguments, int $position, string $name): ?ConstantExpression
    {
        $node = self::argumentNode($arguments, $position, $name);

        return $node instanceof ConstantExpression ? $node : null;
    }

    private static function argumentNode(Node $arguments, int $position, string $name): ?Node
    {
        foreach ([$position, $name] as $key) {
            if ($arguments->hasNode((string) $key)) {
                return $arguments->getNode((string) $key);
            }
        }

        return null;
    }
}
