<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Mailer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Message;
use Tito10047\UX\Sdc\Mailer\AssetIsolatingBodyRenderer;
use Tito10047\UX\Sdc\Service\AssetRegistry;

final class AssetIsolatingBodyRendererTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(BodyRendererInterface::class)) {
            $this->markTestSkipped('symfony/mime is not installed.');
        }
    }

    public function testTheComponentsOfTheBodyAddNoAssets(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('page.css', 'css');

        $inner = new class ($registry) implements BodyRendererInterface {
            public ?Message $rendered = null;

            public function __construct(private readonly AssetRegistry $registry)
            {
            }

            public function render(Message $message): void
            {
                $this->registry->addAsset('Mail/LoginLink/LoginLink.css', 'css');
                $this->rendered = $message;
            }
        };

        $message = new Message();
        (new AssetIsolatingBodyRenderer($inner, $registry))->render($message);

        $this->assertSame($message, $inner->rendered);
        $this->assertSame(['page.css'], array_column($registry->getSortedAssets(), 'path'));
    }
}
