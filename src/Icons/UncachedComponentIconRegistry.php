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

use Symfony\UX\Icons\Icon;
use Symfony\UX\Icons\IconRegistryInterface;

/**
 * In debug mode, takes `sdc:…` icons past the icon cache of ux-icons.
 *
 * ux-icons caches every icon it renders in `.ux_icons.cache` and never checks
 * the file again, so an edited `arrow.svg` would show only after
 * `cache:pool:clear .ux_icons.cache`. Given to the icon renderer in place of
 * the cached registry when kernel.debug is on, it reads component icons from
 * their file on every rendering; every other name still goes through the
 * cache. The cache warmer keeps using the cached registry.
 */
final class UncachedComponentIconRegistry implements IconRegistryInterface
{
    public function __construct(
        private readonly IconRegistryInterface $cached,
        private readonly IconRegistryInterface $components,
    ) {
    }

    public function get(string $name): Icon
    {
        if (null !== ComponentIconName::parse($name) && Icon::isValidName($name)) {
            return $this->components->get($name);
        }

        return $this->cached->get($name);
    }
}
