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

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\UX\Icons\IconFactory;
use Symfony\UX\Icons\IconFinderInterface;
use Symfony\UX\Icons\UXIconsBundle;
use Twig\Environment;

class ComponentIconsIntegrationTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        if (!class_exists(IconFactory::class)) {
            $this->markTestSkipped('symfony/ux-icons 2.36.1+ is not installed.');
        }
    }

    public function testComponentTemplateUsesItsOwnIcons(): void
    {
        $html = $this->render();

        foreach (['tag', 'func', 'named'] as $testId) {
            $this->assertStringContainsString('LOCAL-ARROW', $this->part($html, $testId), $testId);
        }

        // attributes passed in the template still apply
        $this->assertStringContainsString('class="big"', $this->part($html, 'tag'));
        $this->assertStringContainsString('class="small"', $this->part($html, 'func'));
        $this->assertStringContainsString('aria-hidden="true"', $this->part($html, 'func'));
    }

    public function testComponentFallsBackToTheGlobalIcon(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('GLOBAL-STAR', $this->part($html, 'fallback'));
    }

    public function testPrefixedAliasedAndDynamicNamesStayGlobal(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('GLOBAL-MDI-HOME', $this->part($html, 'prefixed'));
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'alias'));
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'dynamic'));
    }

    public function testTemplatesOutsideTheComponentsDirectoryAreLeftAlone(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'outside'));
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'outside-tag'));
    }

    public function testAnotherComponentOrTemplateCanUseTheFullName(): void
    {
        $html = $this->render('component_icons_full_name.html.twig');

        $this->assertStringContainsString('LOCAL-ARROW', $this->part($html, 'borrowed-tag'));
        $this->assertStringContainsString('LOCAL-ARROW', $this->part($html, 'borrowed-func'));
        $this->assertStringContainsString('LOCAL-ARROW', $this->part($html, 'outside-full'));
    }

    public function testNameIsRewrittenInTheCompiledTemplate(): void
    {
        self::bootKernel(self::withIcons([]));
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $source = $twig->getLoader()->getSourceContext('IconDemo/CardWithIcon.html.twig');
        $compiled = $twig->compileSource($source);

        $this->assertStringContainsString('"sdc:icon-demo:arrow"', $compiled);
        $this->assertStringContainsString('"sdc:icon-demo:star"', $compiled);
        $this->assertStringContainsString('"mdi:home"', $compiled);
        $this->assertStringContainsString('"go"', $compiled);
    }

    public function testEditedComponentIconShowsInDebugMode(): void
    {
        $this->assertIconFileIsReadAgain(true);
    }

    public function testComponentIconIsCachedWithoutDebug(): void
    {
        $this->assertIconFileIsReadAgain(false);
    }

    public function testWorksInTheDevEnvironment(): void
    {
        self::bootKernel(self::withIcons(['environment' => 'dev']));
        $html = self::getContainer()->get('twig')->render('component_icons.html.twig');

        $this->assertStringContainsString('LOCAL-ARROW', $this->part($html, 'tag'));
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'outside'));
    }

    public function testImportCommandFindsTheComponentDirectoryByName(): void
    {
        self::bootKernel(self::withIcons([]));
        $container = self::getContainer();
        $this->assertTrue($container->has('ux_sdc.icons.command.import'));

        $command = $container->get('ux_sdc.icons.command.import');
        $directory = (fn (string $component) => $this->componentDirectory($component))->call($command, 'CardWithIcon');

        $this->assertSame(realpath(__DIR__ . '/Fixtures/Component/IconDemo'), $directory);
    }

    public function testIsOffByDefault(): void
    {
        self::bootKernel(self::withIcons(['configs' => []]));
        $container = self::getContainer();

        $this->assertFalse($container->has('ux_sdc.icons.registry'));

        $html = $container->get('twig')->render('component_icons.html.twig');
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'func'));
    }

    public function testCanBeDisabled(): void
    {
        self::bootKernel(self::withIcons(['configs' => ['icons' => false]]));
        $container = self::getContainer();

        $this->assertFalse($container->has('ux_sdc.icons.registry'));

        $html = $container->get('twig')->render('component_icons.html.twig');
        $this->assertStringContainsString('GLOBAL-ARROW', $this->part($html, 'func'));
    }

    public function testCacheWarmerFindsComponentIcons(): void
    {
        if (!interface_exists(IconFinderInterface::class)) {
            $this->markTestSkipped('Icon finders are pluggable from ux-icons 3 on.');
        }

        $application = new Application(self::bootKernel(self::withIcons([])));
        $tester = new CommandTester($application->find('ux:icons:warm-cache'));
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertStringContainsString('Warmed icon sdc:icon-demo:arrow.', $tester->getDisplay());
    }

    /**
     * The options of a kernel with UXIconsBundle, which the other tests do without.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function withIcons(array $options): array
    {
        return $options + [
            'configs' => ['icons' => true],
            'bundles' => [new UXIconsBundle()],
            'extensions' => ['ux_icons' => [
                'icon_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/icons',
                'aliases' => ['go' => 'arrow'],
                // the tests never reach iconify.design
                'iconify' => ['on_demand' => false],
            ]],
        ];
    }

    private function render(string $template = 'component_icons.html.twig'): string
    {
        self::bootKernel(self::withIcons([]));

        return self::getContainer()->get('twig')->render($template);
    }

    private function part(string $html, string $testId): string
    {
        $this->assertMatchesRegularExpression('#data-testid="'.$testId.'">(.*?)</span>#s', $html);
        preg_match('#data-testid="'.$testId.'">(.*?)</span>#s', $html, $m);

        return $m[1];
    }

    /**
     * Renders a component icon, edits its file and renders it again with the
     * same container: in debug mode the change shows, otherwise the cache of
     * ux-icons keeps the first version.
     */
    private function assertIconFileIsReadAgain(bool $debug): void
    {
        $icon = 'edited-'.bin2hex(random_bytes(4));
        $file = __DIR__.'/Fixtures/Component/IconDemo/'.$icon.'.svg';

        try {
            file_put_contents($file, '<svg viewBox="0 0 24 24"><path d="VERSION-1"/></svg>');

            self::bootKernel(self::withIcons(['debug' => $debug]));
            $twig = self::getContainer()->get('twig');
            $template = $twig->createTemplate('{{ ux_icon("sdc:icon-demo:'.$icon.'") }}');

            $this->assertStringContainsString('VERSION-1', $template->render());

            file_put_contents($file, '<svg viewBox="0 0 24 24"><path d="VERSION-2"/></svg>');

            // The next request: ux-icons 3 keeps the icons it rendered until the
            // services are reset, as they are between requests.
            self::getContainer()->get('services_resetter')->reset();

            $this->assertStringContainsString($debug ? 'VERSION-2' : 'VERSION-1', $template->render());
        } finally {
            @unlink($file);
        }
    }
}
