<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\Named;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Named explicitly, with the repeated segment: the explicit name is kept.
 */
#[AsTwigComponent('Named:Named')]
final class Named
{
}
