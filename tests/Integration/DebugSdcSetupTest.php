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
use Symfony\UX\StimulusBundle\StimulusBundle;

/**
 * The header of `debug:sdc`: the setup of the bundle, and what keeps it from
 * doing anything — which used to end in "[OK] No problems found." although no
 * component class was registered and no page got the assets of its components.
 */
final class DebugSdcSetupTest extends IntegrationTestCase
{
    private const COMPONENTS_DIR = 'tests/Integration/Fixtures/DebugSdc';

    public function testShowsTheSetupOfAWorkingApplication(): void
    {
        $setup = $this->json([
            'component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdc',
        ], 'DebugSdcTemplates')['setup'];

        $this->assertSame('Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdc\\', $setup['component_namespace']);
        $this->assertSame('config', $setup['component_namespace_source']);
        $this->assertSame(\dirname(__DIR__, 2) . '/' . self::COMPONENTS_DIR, $setup['ux_components_dir']);
        $this->assertTrue($setup['ux_components_dir_exists']);
        $this->assertSame(['tests/Integration/Fixtures/DebugSdcTemplates/base.html.twig'], $setup['render_component_assets']);
        $this->assertSame([], $setup['problems']);

        if (class_exists(StimulusBundle::class)) {
            // The bundle adds the component directory to the paths of the
            // generator, not to the configuration `debug:config stimulus` shows.
            $this->assertContains(\dirname(__DIR__, 2) . '/' . self::COMPONENTS_DIR, $setup['stimulus_controller_paths']);
        } else {
            $this->assertNull($setup['stimulus_controller_paths']);
        }
    }

    public function testShowsTheStimulusControllerPathsInTheHeader(): void
    {
        if (!class_exists(StimulusBundle::class)) {
            self::markTestSkipped('The paths are those of StimulusBundle.');
        }

        $display = $this->execute(['component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdc'], 'DebugSdcTemplates', [])->getDisplay();

        $this->assertMatchesRegularExpression('~^\s+Component namespace\s+Tito10047\\\\UX\\\\Sdc\\\\Tests\\\\Integration\\\\Fixtures\\\\DebugSdc\\\\\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+Component directory\s+tests/Integration/Fixtures/DebugSdc\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+Stimulus controller paths\s+(.*\n)*\s+tests/Integration/Fixtures/DebugSdc\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+render_component_assets\(\)\s+tests/Integration/Fixtures/DebugSdcTemplates/base\.html\.twig\s*$~m', $display);
    }

    public function testWarnsWhenTheBundleDoesNothing(): void
    {
        // The repository's composer.json maps the fixtures in autoload-dev
        // only: no namespace is derived.
        $tester = $this->execute(['component_namespace' => null], 'DebugSdcNoLayout', []);

        $tester->assertCommandIsSuccessful('Like every debug:* command, problems do not fail it without --strict.');
        $display = $tester->getDisplay();

        $this->assertStringNotContainsString('[OK] No problems found.', $display);
        $this->assertMatchesRegularExpression('~^\s+Component namespace\s+⚠ none\s*$~m', $display);
        $this->assertMatchesRegularExpression('~^\s+render_component_assets\(\)\s+⚠ none\s*$~m', $display);
        $this->assertStringContainsString('No "ux_sdc.component_namespace": the classes of "' . self::COMPONENTS_DIR . '" are not registered as services', $display);
        $this->assertStringContainsString('No template calls render_component_assets()', $display);

        $setup = $this->json(['component_namespace' => null], 'DebugSdcNoLayout')['setup'];
        $this->assertNull($setup['component_namespace']);
        $this->assertNull($setup['component_namespace_source']);
        $this->assertSame([], $setup['render_component_assets'], 'A template that only names the function does not call it.');
        $this->assertCount(2, $setup['problems']);
    }

    public function testStrictFailsOnASetupProblem(): void
    {
        $this->assertSame(Command::FAILURE, $this->execute(['component_namespace' => null], 'DebugSdcTemplates', ['--strict' => true])->getStatusCode());
        $this->assertSame(Command::FAILURE, $this->execute(['component_namespace' => null], 'DebugSdcTemplates', ['--strict' => true, '--format' => 'json'])->getStatusCode());

        // Even for a component that has none of its own.
        $tester = $this->execute(['component_namespace' => null], 'DebugSdcTemplates', ['name' => 'Notice:Notice', '--strict' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('[WARNING] 1 problem found.', $tester->getDisplay());
    }

    public function testFalseTurnsTheNamespaceOffWithoutAWarning(): void
    {
        $setup = $this->json(['component_namespace' => false], 'DebugSdcTemplates')['setup'];

        $this->assertNull($setup['component_namespace']);
        $this->assertSame('config', $setup['component_namespace_source']);
        $this->assertSame([], $setup['problems']);
    }

    public function testWarnsWhenTheComponentDirectoryDoesNotExist(): void
    {
        $setup = $this->json([
            'component_namespace' => 'App\\Component',
            'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/DoesNotExist',
        ], 'DebugSdcTemplates')['setup'];

        $this->assertFalse($setup['ux_components_dir_exists']);
        $this->assertSame(['The component directory "tests/Integration/Fixtures/DoesNotExist" ("ux_sdc.ux_components_dir") does not exist: it is not a Twig, AssetMapper or Stimulus path, and holds no component. Create it, e.g. with "bin/console make:sdc-component".'], $setup['problems']);
    }

    /**
     * @param array<string, mixed> $configs
     *
     * @return array<string, mixed>
     */
    private function json(array $configs, string $templates): array
    {
        $tester = $this->execute($configs, $templates, ['--format' => 'json']);
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);

        return $output;
    }

    /**
     * @param array<string, mixed> $configs
     * @param array<string, mixed> $input
     */
    private function execute(array $configs, string $templates, array $input): CommandTester
    {
        self::ensureKernelShutdown();
        self::bootKernel([
            'configs' => $configs + [
                'ux_components_dir' => '%kernel.project_dir%/' . self::COMPONENTS_DIR,
            ],
            'twig' => ['default_path' => '%kernel.project_dir%/tests/Integration/Fixtures/' . $templates],
            // Twig Components 3 requires `defaults`, which the bundle prepends
            // only for a component namespace; an application has its own.
            'twig_component' => ['defaults' => ['App\\Twig\\Components\\' => 'components/']],
        ]);
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('debug:sdc'));
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }
}
