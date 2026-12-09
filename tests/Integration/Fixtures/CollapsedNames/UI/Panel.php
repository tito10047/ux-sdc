<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\UI;

use Tito10047\UX\Sdc\Attribute\AsSdcComponent;

/**
 * UI:Panel, the name UI/Panel/Panel.html.twig goes by too: that template is
 * never rendered, which debug:sdc reports.
 */
#[AsSdcComponent]
final class Panel
{
}
