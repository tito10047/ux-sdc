<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Feed;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Tito10047\UX\Sdc\Attribute\Asset;

/**
 * Its items arrive later, through a Turbo Stream over SSE, without the HTTP
 * headers that would bring their assets: the feed loads them.
 */
#[AsTwigComponent]
#[Asset(component: FeedItem::class)]
#[Asset(component: 'Anonymous:Icon:Icon')]
final class Feed
{
}
