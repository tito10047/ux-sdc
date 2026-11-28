<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Service\Fixtures\Feed;

use Tito10047\UX\Sdc\Attribute\Asset;

/**
 * Inserts FeedItem and Notice (anonymous) later, through a Turbo Stream: it
 * loads their assets with its own.
 */
#[Asset('vendor/explicit.css', priority: 1)]
#[Asset(component: FeedItem::class)]
#[Asset(component: 'Notice')]
final class Feed
{
}
