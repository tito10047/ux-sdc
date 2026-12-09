<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\CompilerPass;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Tito10047\UX\Sdc\CompilerPass\ComponentNamePass;

/**
 * The tags as TwigComponentPass reads them next: a `key` for the classes of
 * `component_namespace` named like their directory, and the template it would
 * have given them by default.
 */
final class ComponentNamePassTest extends TestCase
{
    private const NAMESPACE = 'App\\Component\\';

    public function testDropsTheRepeatedLastSegment(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\UI\\IBoxTable\\IBoxTable');
        $this->addComponent($container, 'App\\Component\\Alert\\Alert');

        (new ComponentNamePass())->process($container);

        $this->assertSame([['key' => 'UI:IBoxTable', 'template' => '/UI/IBoxTable/IBoxTable.html.twig']], $this->tags($container, 'App\\Component\\UI\\IBoxTable\\IBoxTable'));
        $this->assertSame([['key' => 'Alert', 'template' => '/Alert/Alert.html.twig']], $this->tags($container, 'App\\Component\\Alert\\Alert'));
        $this->assertSame(['App\\Component\\UI\\IBoxTable\\IBoxTable', 'App\\Component\\Alert\\Alert'], $container->getParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER));
    }

    /**
     * Left to Twig Components, which names them as it always has.
     */
    public function testLeavesTheOtherComponentsAlone(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\Forum\\Scheduler\\ForumBox');
        $this->addComponent($container, 'App\\Component\\Admin\\MyTask\\TaskFilter');
        $this->addComponent($container, 'App\\Component\\Foo');
        $this->addComponent($container, 'App\\Component\\Named\\Named', ['key' => 'Named:Named']);
        $this->addComponent($container, 'App\\Component\\Renamed\\Renamed', ['key' => 'Other']);
        $this->addComponent($container, 'App\\Twig\\Card\\Card');

        (new ComponentNamePass())->process($container);

        foreach (['App\\Component\\Forum\\Scheduler\\ForumBox', 'App\\Component\\Admin\\MyTask\\TaskFilter', 'App\\Component\\Foo', 'App\\Twig\\Card\\Card'] as $class) {
            $this->assertSame([[]], $this->tags($container, $class), $class);
        }
        $this->assertSame([['key' => 'Named:Named']], $this->tags($container, 'App\\Component\\Named\\Named'));
        $this->assertSame([['key' => 'Other']], $this->tags($container, 'App\\Component\\Renamed\\Renamed'));
        $this->assertSame([], $container->getParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER));
    }

    /**
     * A template the registration names stays the one the application chose.
     */
    public function testKeepsAnExplicitTemplate(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\Alert\\Alert', ['template' => 'alert.html.twig']);

        (new ComponentNamePass())->process($container);

        $this->assertSame([['template' => 'alert.html.twig', 'key' => 'Alert']], $this->tags($container, 'App\\Component\\Alert\\Alert'));
        $this->assertSame([], $container->getParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER));
    }

    /**
     * As TwigComponentPass does: the prefix comes before the name and stays
     * out of the template, and the template directory leads it.
     */
    public function testFollowsTheDefaultsOfTheNamespace(): void
    {
        $container = $this->createContainer(['template_directory' => 'components/', 'name_prefix' => 'App']);
        $this->addComponent($container, 'App\\Component\\UI\\Alert\\Alert');

        (new ComponentNamePass())->process($container);

        $this->assertSame([['key' => 'App:UI:Alert', 'template' => 'components/UI/Alert/Alert.html.twig']], $this->tags($container, 'App\\Component\\UI\\Alert\\Alert'));
    }

    public function testKeepsTheOtherTagsOfTheService(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\Alert\\Alert', ['key' => 'Banner']);
        $container->getDefinition('App\\Component\\Alert\\Alert')->addTag('twig.component', ['live' => true])->addTag('other');

        (new ComponentNamePass())->process($container);

        $this->assertSame([['key' => 'Banner'], ['live' => true, 'key' => 'Alert', 'template' => '/Alert/Alert.html.twig']], $this->tags($container, 'App\\Component\\Alert\\Alert'));
        $this->assertTrue($container->getDefinition('App\\Component\\Alert\\Alert')->hasTag('other'));
    }

    public function testFailsWhenAShortenedNameIsTaken(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\UI\\IBoxTable');
        $this->addComponent($container, 'App\\Component\\UI\\IBoxTable\\IBoxTable');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The component classes "App\\Component\\UI\\IBoxTable" and "App\\Component\\UI\\IBoxTable\\IBoxTable" (its directory repeats the class name, so "UI:IBoxTable:IBoxTable" became "UI:IBoxTable") are all named "UI:IBoxTable", so only one of them could be rendered. Give one of them an explicit name with #[AsSdcComponent(\'…\')] or #[AsTwigComponent(\'…\')], or move or rename one of the classes.');

        (new ComponentNamePass())->process($container);
    }

    /**
     * An explicit name replaces a component of the same name in Twig
     * Components without a word: here it would take a name the application
     * did not choose.
     */
    public function testFailsWhenAnExplicitNameIsAShortenedOne(): void
    {
        $container = $this->createContainer();
        $this->addComponent($container, 'App\\Component\\Alert\\Alert');
        $this->addComponent($container, 'App\\Twig\\Banner', ['key' => 'Alert']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"App\\Component\\Alert\\Alert" (its directory repeats the class name, so "Alert:Alert" became "Alert") and "App\\Twig\\Banner" are all named "Alert"');

        (new ComponentNamePass())->process($container);
    }

    public function testDoesNothingWithoutAComponentNamespace(): void
    {
        $container = $this->createContainer();
        $container->setParameter('ux_sdc.component_namespace', null);
        $this->addComponent($container, 'App\\Component\\Alert\\Alert');

        (new ComponentNamePass())->process($container);

        $this->assertSame([[]], $this->tags($container, 'App\\Component\\Alert\\Alert'));
        $this->assertSame([], $container->getParameter(ComponentNamePass::DEFAULT_TEMPLATE_CLASSES_PARAMETER));
    }

    /**
     * Twig Components 2.x without `twig_component.defaults` names a class by
     * its short name.
     */
    public function testDoesNothingWithLegacyNaming(): void
    {
        $container = $this->createContainer();
        $container->setParameter('ux.twig_component.legacy_autonaming', true);
        $this->addComponent($container, 'App\\Component\\Alert\\Alert');

        (new ComponentNamePass())->process($container);

        $this->assertSame([[]], $this->tags($container, 'App\\Component\\Alert\\Alert'));
    }

    /**
     * @param array<string, string> $defaults
     */
    private function createContainer(array $defaults = ['template_directory' => '']): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('ux_sdc.component_namespace', self::NAMESPACE);
        $container->setParameter('ux.twig_component.component_defaults', [
            self::NAMESPACE => $defaults + ['name_prefix' => ''],
            'App\\Twig\\' => ['template_directory' => 'components', 'name_prefix' => ''],
        ]);

        return $container;
    }

    /**
     * @param array<string, mixed> $tag
     */
    private function addComponent(ContainerBuilder $container, string $class, array $tag = []): void
    {
        $container->register($class, $class)->addTag('twig.component', $tag);
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function tags(ContainerBuilder $container, string $class): array
    {
        return $container->getDefinition($class)->getTag('twig.component');
    }
}
