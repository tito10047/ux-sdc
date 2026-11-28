<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Icons;

/**
 * Builds the full name of a component's icon outside of its template.
 *
 * In a component's template a bare name is enough: `ux_icon('undo')` and
 * `sdc_icon('undo')` are rewritten when the template is compiled. In PHP, a
 * menu built in the component class for example, ask this service instead of
 * writing `sdc:page:play:undo` by hand:
 *
 *     $icons->name(self::class, 'undo') // "sdc:page:play:undo"
 *
 * The same rules as in a template apply: a prefixed name (`mdi:home`), an
 * alias from `ux_icons.aliases` or a name that cannot be an icon file is
 * returned unchanged, and the name does not depend on the file being there;
 * with `fallback_to_global`, a component without `undo.svg` renders the
 * global `undo`.
 */
final class ComponentIcons
{
    private ?string $root = null;

    /** @var array<class-string, string> */
    private array $prefixes = [];

    /**
     * @param list<string> $aliases icon aliases configured in ux_icons.aliases
     */
    public function __construct(
        private readonly string $componentsDir,
        private readonly array $aliases = [],
    ) {
    }

    /**
     * The full name of $icon of the component whose class is $component, the
     * icon file being in the folder of the class.
     *
     * @param class-string|object $component
     *
     * @throws \InvalidArgumentException when the class is not in ux_components_dir
     */
    public function name(string|object $component, string $icon): string
    {
        if (!$this->isBare($icon)) {
            return $icon;
        }

        return $this->prefixOf(\is_object($component) ? $component::class : $component) . ':' . $icon;
    }

    /**
     * The runtime of `sdc_icon()`. Its $component is the name prefix that the
     * compiler adds to a call in a component's template whose argument is not
     * a constant; elsewhere it is null and the name stays as it is.
     *
     * @internal
     */
    public function inComponent(string $icon, ?string $component = null): string
    {
        return null !== $component && $this->isBare($icon) ? $component . ':' . $icon : $icon;
    }

    /**
     * Whether $icon is a bare name that a component's template resolves in the
     * component's folder: no prefix, no alias, a valid file name.
     *
     * @internal
     */
    public function isBare(string $icon): bool
    {
        return !str_contains($icon, ':') && !\in_array($icon, $this->aliases, true) && ComponentIconName::isValidIcon($icon);
    }

    /**
     * @param class-string $class
     */
    private function prefixOf(string $class): string
    {
        if (isset($this->prefixes[$class])) {
            return $this->prefixes[$class];
        }

        try {
            $file = (new \ReflectionClass($class))->getFileName();
        } catch (\ReflectionException $e) {
            throw new \InvalidArgumentException(\sprintf('The component class "%s" does not exist.', $class), 0, $e);
        }

        $directory = false !== $file ? realpath(\dirname($file)) : false;
        $root = $this->root ??= rtrim(realpath($this->componentsDir) ?: '', DIRECTORY_SEPARATOR);

        if (false === $directory || '' === $root || null === $prefix = ComponentIconName::prefixForDirectory($root, $directory)) {
            throw new \InvalidArgumentException(\sprintf('The class "%s" is not in a component folder of "%s", so it has no component icons.', $class, $this->componentsDir));
        }

        return $this->prefixes[$class] = $prefix;
    }
}
