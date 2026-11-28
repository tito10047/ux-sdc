<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Tito10047\UX\Sdc\Service\AssetRegistry;
use Twig\Environment;

/**
 * Components rendered into something else than the response — an e-mail, a
 * PDF, a string a service keeps — within AssetRegistry::isolate() leave the
 * assets of the response as they were.
 */
final class IsolatedRenderIntegrationTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function metadataCache(): iterable
    {
        yield 'metadata cache' => [true];
        yield 'no metadata cache' => [false];
    }

    #[DataProvider('metadataCache')]
    public function testAnIsolatedRenderAddsNoAssets(bool $metadataCache): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);
        $container = self::getContainer();

        $twig = $container->get(Environment::class);
        $this->assertInstanceOf(Environment::class, $twig);
        $registry = $container->get(AssetRegistry::class);
        $this->assertInstanceOf(AssetRegistry::class, $registry);

        $twig->render('auto_discovery.html.twig');
        $page = $registry->getSortedAssets();
        $this->assertNotSame([], $page, 'The page renders components with assets.');

        $html = $registry->isolate(static fn (): string => $twig->render('anonymous.html.twig'));

        $this->assertStringContainsString('<div class="notice"><i class="icon"></i>Saved</div>', $html);
        $this->assertSame($page, $registry->getSortedAssets());
    }

    /**
     * Symfony Mailer renders a `TemplatedEmail` when it is sent, within the
     * request unless Messenger sends it: its components register nothing for
     * the page.
     */
    public function testAnEmailSentWhileHandlingTheRequestAddsNoAssets(): void
    {
        if (!class_exists(Mailer::class)) {
            $this->markTestSkipped('symfony/mailer is not installed.');
        }

        self::bootKernel(['framework' => ['mailer' => ['dsn' => 'null://null']]]);
        $container = self::getContainer();

        $registry = $container->get(AssetRegistry::class);
        $this->assertInstanceOf(AssetRegistry::class, $registry);
        $mailer = $container->get(MailerInterface::class);
        $this->assertInstanceOf(MailerInterface::class, $mailer);

        $email = (new TemplatedEmail())
            ->from('app@example.com')
            ->to('user@example.com')
            ->subject('Saved')
            ->htmlTemplate('anonymous.html.twig');
        $mailer->send($email);

        // The mailer sends a copy, which the message logger keeps once rendered.
        $sent = self::getMailerMessage();
        $this->assertInstanceOf(Email::class, $sent);
        $this->assertStringContainsString('<div class="notice"><i class="icon"></i>Saved</div>', (string) $sent->getHtmlBody());
        $this->assertSame([], $registry->getSortedAssets());
    }
}
