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
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The components of Fixtures/Sass without symfonycasts/sass-bundle enabled —
 * not installed (the CI job "Tests without sass-bundle"), or installed and not
 * registered: nothing compiles a .scss, so none is loaded, the page still
 * renders, and debug:sdc says what to install. SassIntegrationTest covers the
 * bundle enabled.
 */
final class SassWithoutSassBundleTest extends FunctionalTestCase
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
    public function testASassStylesheetIsNotLoaded(bool $metadataCache): void
    {
        $client = self::createClient($this->options($metadataCache));
        $client->request('GET', '/page/sass.html.twig');

        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        $this->assertStringContainsString('<div class="card">Card</div>', $html);
        $this->assertStringNotContainsString('<link rel="stylesheet"', $html);
    }

    #[DataProvider('metadataCache')]
    public function testDebugSdcSaysWhatToInstall(bool $metadataCache): void
    {
        self::bootKernel($this->options($metadataCache));
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('debug:sdc'));
        $tester->execute(['--format' => 'json'], ['decorated' => false]);
        $tester->assertCommandIsSuccessful();
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);
        $components = array_column($output['components'], null, 'name');

        foreach (['Card:Card', 'Notice:Notice'] as $name) {
            $this->assertSame([], $components[$name]['assets'], $name);
            $this->assertCount(1, $components[$name]['problems'], $name);
            $this->assertStringContainsString('composer require symfonycasts/sass-bundle', $components[$name]['problems'][0], $name);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function options(bool $metadataCache): array
    {
        return [
            'configs' => [
                'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/Sass',
                'component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Sass',
                'metadata_cache' => $metadataCache,
            ],
        ];
    }
}
