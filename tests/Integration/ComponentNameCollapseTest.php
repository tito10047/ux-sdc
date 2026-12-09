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
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentTemplateFinderInterface;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\Forum\Scheduler\ForumBox;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\Named\Named;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\Root;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\UI\IBoxTable\IBoxTable;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\CollapsedNames\UI\Panel;

/**
 * A component named like its directory goes by the name of the directory
 * (Fixtures/CollapsedNames): the class `UI\IBoxTable\IBoxTable` is
 * `UI:IBoxTable`, the anonymous `UI/Badge/Badge.html.twig` is `UI:Badge`. A
 * class of a shared directory (`Forum:Scheduler:ForumBox`), a class at the
 * top (`Root`) and an explicit name (`Named:Named`) keep their names. The
 * Stimulus controller keeps the path of its file: `UI--IBoxTable--IBoxTable`.
 *
 * Two components of one name: the class `UI\Panel` and the template
 * `UI/Panel/Panel.html.twig`, the templates `Tip.html.twig` and
 * `Tip/Tip.html.twig` — reported by debug:sdc; two classes
 * (Fixtures/CollapsedNamesCollision) fail the build.
 */
final class ComponentNameCollapseTest extends FunctionalTestCase
{
    private const NAMESPACE = 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\CollapsedNames';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function metadataCache(): iterable
    {
        yield 'metadata cache' => [true];
        yield 'no metadata cache' => [false];
    }

    #[DataProvider('metadataCache')]
    public function testNamesComponentsWithoutTheRepeatedSegment(bool $metadataCache): void
    {
        self::bootKernel($this->options($metadataCache));

        $factory = self::getContainer()->get('ux.twig_component.component_factory');
        $this->assertInstanceOf(ComponentFactory::class, $factory);

        $this->assertSame('UI:IBoxTable', $factory->metadataFor(IBoxTable::class)->getName());
        $this->assertSame('Forum:Scheduler:ForumBox', $factory->metadataFor(ForumBox::class)->getName());
        $this->assertSame('Root', $factory->metadataFor(Root::class)->getName());
        $this->assertSame('Named:Named', $factory->metadataFor(Named::class)->getName());
        $this->assertSame('UI:Panel', $factory->metadataFor(Panel::class)->getName());

        // The template Twig Components gives the class by default is still the file named after it.
        $this->assertSame('/UI/IBoxTable/IBoxTable.html.twig', $factory->metadataFor('UI:IBoxTable')->getTemplate());

        $finder = self::getContainer()->get('ux.twig_component.component_template_finder');
        $this->assertInstanceOf(ComponentTemplateFinderInterface::class, $finder);
        $this->assertSame('UI/Badge/Badge.html.twig', $finder->findAnonymousComponentTemplate('UI:Badge'));
    }

    /**
     * No alias: the name with the repeated segment is no component.
     */
    #[DataProvider('metadataCache')]
    public function testTheNameWithTheRepeatedSegmentIsGone(bool $metadataCache): void
    {
        self::bootKernel($this->options($metadataCache));

        $factory = self::getContainer()->get('ux.twig_component.component_factory');
        $this->assertInstanceOf(ComponentFactory::class, $factory);

        foreach (['UI:IBoxTable:IBoxTable', 'UI:Badge:Badge'] as $name) {
            try {
                $factory->metadataFor($name);
                $this->fail(\sprintf('"%s" is a component.', $name));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(\sprintf('Unknown component "%s"', $name), $e->getMessage());
            }
        }
    }

    #[DataProvider('metadataCache')]
    public function testRendersTheComponentsWithTheirAssets(bool $metadataCache): void
    {
        $client = self::createClient($this->options($metadataCache));
        $client->request('GET', '/page/collapsed_names.html.twig');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertStringContainsString('<table class="ibox-table" data-controller="UI--IBoxTable--IBoxTable"></table>', $html);
        $this->assertStringContainsString('<div class="forum-box" data-controller="Forum--Scheduler--ForumBox"></div>', $html);
        $this->assertStringContainsString('<div class="root"></div>', $html);
        $this->assertStringContainsString('<div class="named"></div>', $html);
        $this->assertStringContainsString('<span class="badge">Badge</span>', $html);

        preg_match_all('~<link rel="stylesheet" href="([^"]+)" data-turbo-track="dynamic">~', $html, $matches);
        $this->assertSame(array_map($this->publicPath(...), [
            'UI/IBoxTable/IBoxTable.css',
            'Forum/Scheduler/ForumBox.css',
            'Named/Named.css',
            'UI/Badge/Badge.css',
        ]), $matches[1]);
    }

    /**
     * The maintainer's call: StimulusBundle names a controller after the path
     * of its file, so the `controller` variable keeps the class name twice.
     */
    #[DataProvider('metadataCache')]
    public function testTheStimulusControllerKeepsThePathOfItsFile(bool $metadataCache): void
    {
        $components = $this->debugSdc($metadataCache);

        $this->assertSame('UI--IBoxTable--IBoxTable', $components['UI:IBoxTable']['stimulus_controller']['name']);

        if (!class_exists(StimulusBundle::class)) {
            return;
        }

        $this->assertTrue($components['UI:IBoxTable']['stimulus_controller']['registered']);
        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        $this->assertInstanceOf(ControllersMapGenerator::class, $generator);
        $this->assertArrayHasKey('UI--IBoxTable--IBoxTable', $generator->getControllersMap());
    }

    #[DataProvider('metadataCache')]
    public function testDebugSdcListsTheComponentsByTheirNames(bool $metadataCache): void
    {
        $components = $this->debugSdc($metadataCache);

        $this->assertSame(['Forum:Scheduler:ForumBox', 'Named:Named', 'Root', 'Tip', 'UI:Badge', 'UI:IBoxTable', 'UI:Panel'], array_keys($components));

        $this->assertSame(IBoxTable::class, $components['UI:IBoxTable']['class']);
        $this->assertSame(['name' => 'UI/IBoxTable/IBoxTable.html.twig', 'origin' => 'co-located', 'found' => true], $components['UI:IBoxTable']['template']);
        $this->assertSame(['UI/IBoxTable/IBoxTable.css'], array_column($components['UI:IBoxTable']['assets'], 'path'));
        $this->assertSame([], $components['UI:IBoxTable']['problems']);

        $this->assertNull($components['UI:Badge']['class']);
        $this->assertSame(['name' => 'UI/Badge/Badge.html.twig', 'origin' => 'anonymous', 'found' => true], $components['UI:Badge']['template']);
        $this->assertSame(['UI/Badge/Badge.css'], array_column($components['UI:Badge']['assets'], 'path'));
        $this->assertSame([], $components['UI:Badge']['problems']);
    }

    /**
     * Twig Components renders a class over a template of its name, and the
     * first template its finder finds over another: the other is never
     * rendered. Nothing builds a container from a template, so debug:sdc says
     * it, and `--strict` fails.
     */
    #[DataProvider('metadataCache')]
    public function testDebugSdcReportsTwoComponentsOfOneName(bool $metadataCache): void
    {
        $components = $this->debugSdc($metadataCache);

        $this->assertSame(Panel::class, $components['UI:Panel']['class']);
        $this->assertSame(['The anonymous component "UI/Panel/Panel.html.twig" is named "UI:Panel" too, and is never rendered: the component class has the name. Rename or move the template, or give the class another name with #[AsSdcComponent(\'…\')] or #[AsTwigComponent(\'…\')].'], $components['UI:Panel']['problems']);

        $this->assertSame('Tip.html.twig', $components['Tip']['template']['name']);
        $this->assertSame(['The anonymous component "Tip/Tip.html.twig" is named "Tip" too, and is never rendered: "Tip.html.twig" is rendered under that name. Rename or move one of the templates.'], $components['Tip']['problems']);

        $this->assertSame(Command::FAILURE, $this->executeDebugSdc($metadataCache, ['name' => 'Tip', '--strict' => true])->getStatusCode());
        $this->executeDebugSdc($metadataCache, ['name' => 'UI:IBoxTable', '--strict' => true])->assertCommandIsSuccessful();
    }

    #[DataProvider('metadataCache')]
    public function testTwoClassesOfOneNameFailTheBuild(bool $metadataCache): void
    {
        $namespace = 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\CollapsedNamesCollision';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The component classes "%1$s\\UI\\IBoxTable" and "%1$s\\UI\\IBoxTable\\IBoxTable" (its directory repeats the class name, so "UI:IBoxTable:IBoxTable" became "UI:IBoxTable") are all named "UI:IBoxTable"', $namespace));

        self::bootKernel(['configs' => [
            'metadata_cache' => $metadataCache,
            'component_namespace' => $namespace,
            'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/CollapsedNamesCollision',
        ]]);
    }

    /**
     * @return array<string, array<string, mixed>> the components of `debug:sdc --format=json`, by name
     */
    private function debugSdc(bool $metadataCache): array
    {
        $tester = $this->executeDebugSdc($metadataCache, ['--format' => 'json']);
        $tester->assertCommandIsSuccessful();

        $output = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($output);

        // Only the components of the fixture directory and the anonymous
        // ones of the default Twig path, which are not of interest here.
        return array_filter(
            array_column($output['components'], null, 'name'),
            static fn (array $component): bool => null === $component['class'] ? !str_starts_with($component['template']['name'], 'components/') : str_starts_with($component['class'], self::NAMESPACE . '\\'),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeDebugSdc(bool $metadataCache, array $input): CommandTester
    {
        self::ensureKernelShutdown();
        self::bootKernel($this->options($metadataCache));
        $this->assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('debug:sdc'));
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }

    private function publicPath(string $logicalPath): string
    {
        $assetMapper = self::getContainer()->get(AssetMapperInterface::class);
        $this->assertInstanceOf(AssetMapperInterface::class, $assetMapper);

        $publicPath = $assetMapper->getPublicPath($logicalPath);
        $this->assertNotNull($publicPath, \sprintf('"%s" is not in the asset map.', $logicalPath));

        return $publicPath;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(bool $metadataCache): array
    {
        return [
            'configs' => [
                'metadata_cache' => $metadataCache,
                'component_namespace' => self::NAMESPACE,
                'ux_components_dir' => '%kernel.project_dir%/tests/Integration/Fixtures/CollapsedNames',
            ],
        ];
    }
}
