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

use Tito10047\UX\Sdc\Icons\ComponentIcons;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ComponentIconExtension extends AbstractExtension
{
    public function __construct(
        private readonly ComponentIconNodeVisitor $visitor,
        private readonly ComponentIcons $icons,
    ) {
    }

    public function getNodeVisitors(): array
    {
        return [$this->visitor];
    }

    public function getFunctions(): array
    {
        return [
            // In a component's template, the node visitor turns a constant
            // sdc_icon('undo') into its full name; this runs only for the others.
            new TwigFunction('sdc_icon', [$this, 'iconName']),
        ];
    }

    /**
     * @internal
     */
    public function iconName(string $name, ?string $component = null): string
    {
        return $this->icons->inComponent($name, $component);
    }
}
