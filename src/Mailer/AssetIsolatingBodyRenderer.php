<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Mailer;

use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Message;
use Tito10047\UX\Sdc\Service\AssetRegistry;

/**
 * Renders the body of a `TemplatedEmail` without adding the assets of its
 * components to the response.
 *
 * Decorates `twig.mime_body_renderer`, which Symfony Mailer's MessageListener
 * renders an e-mail with when it is sent — within the request, unless the
 * message goes through Messenger. The components of the e-mail register
 * their assets like any other, and the page the request responds with would
 * link to them otherwise.
 *
 * Registered only where TwigBundle defines that service, i.e. with
 * symfony/mailer installed.
 *
 * @internal
 */
final class AssetIsolatingBodyRenderer implements BodyRendererInterface
{
    public function __construct(
        private readonly BodyRendererInterface $inner,
        private readonly AssetRegistry $assetRegistry,
    ) {
    }

    public function render(Message $message): void
    {
        $this->assetRegistry->isolate(fn () => $this->inner->render($message));
    }
}
