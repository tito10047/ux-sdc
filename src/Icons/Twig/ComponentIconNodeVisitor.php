<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Icons\Twig;

use Symfony\UX\TwigComponent\Twig\ComponentNode;
use Tito10047\UX\Sdc\Icons\ComponentIconName;
use Twig\Environment;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Points bare icon names in a component's templates at that component.
 *
 * While Twig compiles a template that lives in a component directory, every
 * `ux_icon('arrow')` and `<twig:ux:icon name="arrow" />` (which the component
 * pre-lexer has already turned into `component('ux:icon', {name: 'arrow'})`)
 * gets its constant name rewritten to `sdc:<component>:arrow`. It is done once,
 * at compile time: the compiled template holds the final name, and rendering
 * pays nothing for it.
 *
 * `sdc_icon('arrow')` is replaced with the constant `'sdc:<component>:arrow'`,
 * so that the name can be handed to another component as a prop. When its
 * argument is not a constant, the call gets the component's name prefix as an
 * extra argument and builds the name when it runs.
 *
 * With $propNames configured, a constant prop of that name passed to another
 * component (`<twig:Button icon="undo">`) is rewritten too, but only when the
 * component has the file, `undo.svg`: a prop naming a global icon, or no icon
 * at all, keeps its value.
 *
 * Left alone: names with a prefix (`mdi:home`), configured aliases, names that
 * are not constants (`ux_icon(iconName)`), and every template outside the
 * components directory.
 *
 * The rewrite is lexical: an icon written in Alert.html.twig belongs to Alert,
 * even inside the content block it hands to another component.
 */
final class ComponentIconNodeVisitor implements NodeVisitorInterface
{
    /** @var array<string, string|null> template path → directory inside the components dir */
    private array $directories = [];

    private ?string $root = null;

    /**
     * @param list<string> $aliases   icon aliases configured in ux_icons.aliases
     * @param list<string> $propNames props of other components rewritten when they name an icon file of the component
     */
    public function __construct(
        private readonly string $componentsDir,
        private readonly array $aliases = [],
        private readonly string $subdir = '',
        private readonly array $propNames = [],
    ) {
    }

    /**
     * The name a ComponentNode renders, when it is known at compile time: an
     * attribute up to Twig Components 2.x, an expression node from 3.0 on
     * (a constant, or a bare name such as `<twig:Alert>`).
     */
    private static function componentName(ComponentNode $node): ?string
    {
        if ($node->hasAttribute('component')) {
            $name = $node->getAttribute('component');

            return \is_string($name) ? $name : null;
        }

        if (!$node->hasNode('component')) {
            return null;
        }

        $expression = $node->getNode('component');
        if ($expression instanceof ConstantExpression) {
            $value = $expression->getAttribute('value');

            return \is_string($value) ? $value : null;
        }

        return $expression->hasAttribute('name') && \is_string($expression->getAttribute('name')) ? $expression->getAttribute('name') : null;
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        // {% component 'Button' with {icon: 'undo'} %}, or <twig:Button icon="undo">…</twig:Button>
        if ($node instanceof ComponentNode) {
            $props = $node->hasNode('props') ? $node->getNode('props') : null;
            if ($props instanceof ArrayExpression && 'ux:icon' !== strtolower((string) self::componentName($node))) {
                $this->rewriteProps($node, $props);
            }

            return $node;
        }

        if (!$node instanceof FunctionExpression || !$node->hasNode('arguments')) {
            return $node;
        }

        $arguments = $node->getNode('arguments');

        if ('sdc_icon' === strtolower($node->getAttribute('name'))) {
            return $this->sdcIcon($node, $arguments);
        }

        $nameNode = match (strtolower($node->getAttribute('name'))) {
            'ux_icon' => $this->argument($arguments, 0, 'name'),
            'component' => $this->componentProps($node, $arguments),
            default => null,
        };

        if (null === $nameNode || !$this->isBare($icon = $nameNode->getAttribute('value'))) {
            return $node;
        }

        if (null !== $prefix = $this->prefixOf($node)) {
            $nameNode->setAttribute('value', $prefix . ':' . $icon);
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }

    /**
     * `sdc_icon('arrow')` becomes the constant full name; `sdc_icon(name)`
     * gets the component's prefix as its "component" argument. Outside the
     * components directory the call is left alone and returns the name as is.
     */
    private function sdcIcon(FunctionExpression $node, Node $arguments): Node
    {
        $nameNode = $this->argumentNode($arguments, 0, 'name');
        if (null === $nameNode || $arguments->hasNode('1') || $arguments->hasNode('component')) {
            return $node;
        }

        if (null === $prefix = $this->prefixOf($node)) {
            return $node;
        }

        if ($nameNode instanceof ConstantExpression) {
            $icon = $nameNode->getAttribute('value');
            if ($this->isBare($icon)) {
                return new ConstantExpression($prefix . ':' . $icon, $node->getTemplateLine());
            }
            if (\is_string($icon)) {
                return new ConstantExpression($icon, $node->getTemplateLine());
            }
        }

        $arguments->setNode('component', new ConstantExpression($prefix, $node->getTemplateLine()));

        return $node;
    }

    /**
     * The constant `name` of `component('ux:icon', {name: '…'})`. The icon
     * props of any other component are rewritten in place.
     */
    private function componentProps(FunctionExpression $node, Node $arguments): ?ConstantExpression
    {
        $component = $this->argument($arguments, 0, 'name');
        if (null === $component || !\is_string($component->getAttribute('value'))) {
            return null;
        }

        $props = $this->argumentNode($arguments, 1, 'props');
        if (!$props instanceof ArrayExpression) {
            return null;
        }

        if ('ux:icon' !== strtolower($component->getAttribute('value'))) {
            $this->rewriteProps($node, $props);

            return null;
        }

        foreach ($props->getKeyValuePairs() as $pair) {
            if ($pair['key'] instanceof ConstantExpression && 'name' === $pair['key']->getAttribute('value')) {
                return $pair['value'] instanceof ConstantExpression ? $pair['value'] : null;
            }
        }

        return null;
    }

    /**
     * Rewrites the constant props listed in $propNames whose value is a bare
     * name the component has an SVG file for.
     */
    private function rewriteProps(Node $node, ArrayExpression $props): void
    {
        if ([] === $this->propNames || null === $directory = $this->directoryOf($node)) {
            return;
        }

        $iconDirectory = $directory . ('' !== trim($this->subdir, '/') ? '/' . trim($this->subdir, '/') : '');

        foreach ($props->getKeyValuePairs() as $pair) {
            if (!$pair['key'] instanceof ConstantExpression || !\in_array($pair['key']->getAttribute('value'), $this->propNames, true)) {
                continue;
            }

            $value = $pair['value'];
            if (!$value instanceof ConstantExpression || !$this->isBare($icon = $value->getAttribute('value'))) {
                continue;
            }

            if (is_file($iconDirectory . '/' . $icon . '.svg') && null !== $name = ComponentIconName::forDirectory($this->root(), $directory, $icon)) {
                $value->setAttribute('value', $name);
            }
        }
    }

    /**
     * @phpstan-assert-if-true =string $icon
     */
    private function isBare(mixed $icon): bool
    {
        return \is_string($icon) && !str_contains($icon, ':') && !\in_array($icon, $this->aliases, true) && ComponentIconName::isValidIcon($icon);
    }

    /**
     * The name prefix of the component whose template $node is written in.
     */
    private function prefixOf(Node $node): ?string
    {
        if (null === $directory = $this->directoryOf($node)) {
            return null;
        }

        return ComponentIconName::prefixForDirectory($this->root(), $directory);
    }

    private function argument(Node $arguments, int $position, string $name): ?ConstantExpression
    {
        $node = $this->argumentNode($arguments, $position, $name);

        return $node instanceof ConstantExpression ? $node : null;
    }

    private function argumentNode(Node $arguments, int $position, string $name): ?Node
    {
        foreach ([$position, $name] as $key) {
            if ($arguments->hasNode((string) $key)) {
                return $arguments->getNode((string) $key);
            }
        }

        return null;
    }

    private function directoryOf(Node $node): ?string
    {
        $path = $node->getSourceContext()?->getPath();
        if (!$path) {
            return null;
        }

        if (\array_key_exists($path, $this->directories)) {
            return $this->directories[$path];
        }

        $directory = \dirname(realpath($path) ?: $path);
        $root = $this->root();

        $inside = '' !== $root && ($directory === $root || str_starts_with($directory, $root . DIRECTORY_SEPARATOR));

        return $this->directories[$path] = $inside ? $directory : null;
    }

    private function root(): string
    {
        return $this->root ??= rtrim(realpath($this->componentsDir) ?: '', DIRECTORY_SEPARATOR);
    }
}
