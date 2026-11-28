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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\UX\Icons\IconFactory;
use Symfony\UX\Icons\UXIconsBundle;

/**
 * The component icons in `debug:sdc`: the files next to the template with
 * their `sdc:` names, and the bare names of the template without a file.
 *
 * Toolbar (Fixtures/DebugSdcIcons) has undo.svg, which it uses, unused.svg,
 * which it does not, and Bad_Name.svg, which no icon name can name; it uses
 * "star", a global icon only, and "nope", which exists nowhere. A prefixed
 * name and a name that is not a constant are none of its icons.
 */
final class DebugSdcIconsTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        if (!class_exists(IconFactory::class)) {
            self::markTestSkipped('symfony/ux-icons 2.36.1+ is not installed.');
        }
    }

    public function testListsTheIconsOfAComponent(): void
    {
        $toolbar = $this->toolbar(true);

        $this->assertSame([
            ['name' => 'Bad_Name', 'full_name' => null, 'file' => 'Toolbar/Bad_Name.svg', 'used' => false, 'global' => null],
            ['name' => 'nope', 'full_name' => 'sdc:toolbar:nope', 'file' => null, 'used' => true, 'global' => false],
            ['name' => 'star', 'full_name' => 'sdc:toolbar:star', 'file' => null, 'used' => true, 'global' => true],
            ['name' => 'undo', 'full_name' => 'sdc:toolbar:undo', 'file' => 'Toolbar/undo.svg', 'used' => true, 'global' => null],
            ['name' => 'unused', 'full_name' => 'sdc:toolbar:unused', 'file' => 'Toolbar/unused.svg', 'used' => false, 'global' => null],
        ], $toolbar['icons']);

        $this->assertCount(2, $toolbar['problems']);
        $this->assertStringStartsWith('The icon file "Toolbar/Bad_Name.svg" has no icon name', $toolbar['problems'][0]);
        $this->assertSame('The template "Toolbar/Toolbar.html.twig" uses the icon "nope", which is neither in the component directory ("Toolbar/nope.svg" does not exist) nor a global icon of ux-icons: it renders as "Icon not found". Add the file, or import it with "bin/console ux:sdc:icons:import".', $toolbar['problems'][1]);
    }

    public function testWithoutTheFallbackEveryNameNeedsAFile(): void
    {
        $toolbar = $this->toolbar(false);

        $this->assertSame(['name' => 'star', 'full_name' => 'sdc:toolbar:star', 'file' => null, 'used' => true, 'global' => false], $toolbar['icons'][2]);
        $this->assertCount(3, $toolbar['problems']);
        $this->assertStringContainsString('uses the icon "star", which is not in the component directory ("Toolbar/star.svg" does not exist), and "ux_sdc.icons.fallback_to_global" is off', $toolbar['problems'][1]);
    }

    public function testShowsTheIconsInDetail(): void
    {
        $tester = $this->execute(true, ['name' => 'Toolbar:Toolbar', '--strict' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();

        $this->assertMatchesRegularExpression('~^\s+Icons\s+⚠ Bad_Name \(not used by the template\)\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+⚠ nope → sdc:toolbar:nope \(no file\)\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+star → sdc:toolbar:star \(no file: the global icon\)\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+undo → sdc:toolbar:undo\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+unused → sdc:toolbar:unused \(not used by the template\)\s*$~m', $display);
    }

    public function testThereAreNoIconsWithoutTheUxIconsBundle(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel($this->options(true, false));
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('debug:sdc'));
        $tester->execute(['--format' => 'json'], ['decorated' => false]);

        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);
        $toolbar = array_column($output['components'], null, 'name')['Toolbar:Toolbar'];
        $this->assertNull($toolbar['icons']);
        $this->assertSame([], $toolbar['problems']);
    }

    /**
     * @return array<string, mixed>
     */
    private function toolbar(bool $fallbackToGlobal): array
    {
        $tester = $this->execute($fallbackToGlobal, ['--format' => 'json']);
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);

        $components = array_column($output['components'], null, 'name');
        $this->assertArrayHasKey('Toolbar:Toolbar', $components);

        return $components['Toolbar:Toolbar'];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(bool $fallbackToGlobal, array $input): CommandTester
    {
        self::ensureKernelShutdown();
        self::bootKernel($this->options($fallbackToGlobal, true));
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('debug:sdc'));
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(bool $fallbackToGlobal, bool $uxIcons): array
    {
        $options = [
            'configs' => [
                'component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdcIcons',
                'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/DebugSdcIcons',
                'icons' => ['fallback_to_global' => $fallbackToGlobal],
            ],
            'twig' => ['default_path' => '%kernel.project_dir%/tests/Integration/Fixtures/DebugSdcTemplates'],
        ];

        if ($uxIcons) {
            $options['bundles'] = [new UXIconsBundle()];
            $options['extensions'] = ['ux_icons' => [
                'icon_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/icons',
                // the tests never reach iconify.design
                'iconify' => ['on_demand' => false],
            ]];
        }

        return $options;
    }
}
