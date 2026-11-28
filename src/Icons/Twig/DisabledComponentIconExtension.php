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

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `sdc_icon()` while component icons are off (disabled, or ux-icons missing):
 * it returns the name as it is, so templates written for the feature still
 * compile and ask for the global icon.
 *
 * A class of its own rather than ComponentIconExtension without its visitor:
 * Twig names compiled templates after the classes of the extensions, so
 * turning the feature on or off compiles the templates again.
 */
final class DisabledComponentIconExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sdc_icon', static fn (string $name, ?string $component = null): string => $name),
        ];
    }
}
