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

/**
 * `debug:sdc` without `component_namespace`: no class of the component
 * directory is registered, which used to end in "[OK] No problems found.".
 */
final class DebugSdcSetupTest extends IntegrationTestCase
{
    private const COMPONENTS_DIR = 'tests/Integration/Fixtures/DebugSdc';

    public function testNoProblemWithAComponentNamespace(): void
    {
        $setup = $this->json(['component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdc'])['setup'];

        $this->assertSame('Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\DebugSdc\\', $setup['component_namespace']);
        $this->assertSame(\dirname(__DIR__, 2) . '/' . self::COMPONENTS_DIR, $setup['ux_components_dir']);
        $this->assertSame([], $setup['problems']);
    }

    public function testWarnsWithoutAComponentNamespace(): void
    {
        $tester = $this->execute(['component_namespace' => null], []);

        $tester->assertCommandIsSuccessful('Like every debug:* command, problems do not fail it without --strict.');
        $display = $tester->getDisplay();

        $this->assertStringNotContainsString('[OK] No problems found.', $display);
        $this->assertStringContainsString('No "ux_sdc.component_namespace": the classes of', $display);

        $setup = $this->json(['component_namespace' => null])['setup'];
        $this->assertNull($setup['component_namespace']);
        $this->assertCount(1, $setup['problems']);
    }

    public function testStrictFailsWithoutAComponentNamespace(): void
    {
        $this->assertSame(Command::FAILURE, $this->execute(['component_namespace' => null], ['--strict' => true])->getStatusCode());
        $this->assertSame(Command::FAILURE, $this->execute(['component_namespace' => null], ['--strict' => true, '--format' => 'json'])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $configs
     *
     * @return array<string, mixed>
     */
    private function json(array $configs): array
    {
        $tester = $this->execute($configs, ['--format' => 'json']);
        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);

        return $output;
    }

    /**
     * @param array<string, mixed> $configs
     * @param array<string, mixed> $input
     */
    private function execute(array $configs, array $input): CommandTester
    {
        self::ensureKernelShutdown();
        self::bootKernel([
            'configs' => $configs + [
                'ux_components_dir' => '%kernel.project_dir%/' . self::COMPONENTS_DIR,
            ],
            'twig' => ['default_path' => '%kernel.project_dir%/' . self::COMPONENTS_DIR],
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
