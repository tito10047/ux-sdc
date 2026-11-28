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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Stimulus\Page\PageAction;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Stimulus\Plain\Plain;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\OutsideNamespace\OutsideComponent;
use Twig\Environment;
use Twig\Error\SyntaxError;

/**
 * The `controller` template variable, set by the render listeners for every
 * component in component_namespace. The fixture templates print it, or
 * "(undefined)", inside the root element of the component.
 */
class StimulusIntegrationTest extends IntegrationTestCase
{
    /**
     * Each value selects a different render listener; both set the variable.
     *
     * @return iterable<string, array{bool}>
     */
    public static function provideMetadataCache(): iterable
    {
        yield 'metadata resolved on render' => [false];
        yield 'metadata cached at build time' => [true];
    }

    #[DataProvider('provideMetadataCache')]
    public function testStimulusTraitReceivesNamespace(bool $metadataCache): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);

        // The fixture template prints {{ controller }}: the class name relative to
        // the namespace the listener sets on PostMountEvent. Without it the trait
        // throws; with a wrong one the name keeps a namespace prefix.
        $this->assertSame('StimulusComponent', $this->render('stimulus_component'));
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function provideComponentsWithoutTrait(): iterable
    {
        foreach (self::provideMetadataCache() as $pipeline => [$metadataCache]) {
            yield $pipeline.', embedding another' => [$metadataCache, 'stimulus_host', 'Stimulus--Host|Stimulus--Plain--Plain'];
            yield $pipeline.', in a sub-namespace' => [$metadataCache, 'stimulus_plain', 'Stimulus--Plain--Plain'];
            yield $pipeline.', underscores' => [$metadataCache, 'stimulus_date_picker', 'Stimulus--Date-Picker--Date-Picker'];
        }
    }

    #[DataProvider('provideComponentsWithoutTrait')]
    public function testComponentWithoutTraitOrInterfaceGetsController(bool $metadataCache, string $component, string $expected): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);

        $this->assertSame($expected, $this->render($component));
    }

    /**
     * `{{ controller }}` is meant for stimulus_controller() and for
     * `data-controller` written by hand, so it has to be the very name
     * StimulusBundle registers for the `_controller.js` next to the class.
     */
    public function testControllerIsTheNameStimulusBundleRegisters(): void
    {
        if (!class_exists(ControllersMapGenerator::class)) {
            self::markTestSkipped('symfony/stimulus-bundle is not installed.');
        }

        self::bootKernel();

        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        $this->assertInstanceOf(ControllersMapGenerator::class, $generator);
        $registered = array_keys($generator->getControllersMap());

        foreach (['stimulus_plain', 'stimulus_date_picker'] as $component) {
            $this->assertContains($this->render($component), $registered);
        }
    }

    /**
     * `ux_sdc.stimulus.lowercase_names`: StimulusBundle registers the component
     * controllers under the lowercase name, and `{{ controller }}` is that name,
     * for every way it is set (the compiled loader: StimulusControllerPathsIntegrationTest).
     */
    #[DataProvider('provideMetadataCache')]
    public function testLowercaseNamesOnBothSides(bool $metadataCache): void
    {
        if (!class_exists(ControllersMapGenerator::class)) {
            self::markTestSkipped('symfony/stimulus-bundle is not installed.');
        }

        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache, 'stimulus' => ['lowercase_names' => true]]]);

        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        $this->assertInstanceOf(ControllersMapGenerator::class, $generator);
        $registered = array_keys($generator->getControllersMap());

        $this->assertContains('stimulus--plain--plain', $registered);
        $this->assertContains('stimulus--date-picker--date-picker', $registered);
        $this->assertNotContains('Stimulus--Plain--Plain', $registered);

        $this->assertSame('stimulus--plain--plain', $this->render('stimulus_plain'));
        $this->assertSame('stimulus--date-picker--date-picker', $this->render('stimulus_date_picker'));
        $this->assertSame('stimulus--host|stimulus--plain--plain', $this->render('stimulus_host'));
        // The Stimulus trait names it the same way.
        $this->assertSame('stimuluscomponent', $this->render('stimulus_component'));
    }

    public function testLowercaseNamesForAPageController(): void
    {
        self::bootKernel(['configs' => ['stimulus' => ['lowercase_names' => true]]]);

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $controller = new PageAction();

        $dispatcher->dispatch(
            new ControllerEvent(self::$kernel, $controller, new Request(), HttpKernelInterface::MAIN_REQUEST),
            KernelEvents::CONTROLLER,
        );

        $this->assertSame(
            class_exists(ControllersMapGenerator::class) ? 'stimulus--page--pageaction' : 'Stimulus--Page--PageAction',
            $controller->getController(),
        );
    }

    /**
     * A target or an action on a nested component: `data-{{ controller }}-target`
     * is no attribute name in the `<twig:…>` syntax, the spread Stimulus
     * helpers are (docs/components.md).
     */
    public function testNestedComponentGetsTargetAndActionThroughSpread(): void
    {
        if (!class_exists(ControllersMapGenerator::class)) {
            self::markTestSkipped('symfony/stimulus-bundle is not installed.');
        }

        self::bootKernel();

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');
        $html = $renderer->createAndRender('stimulus_controls');

        $this->assertMatchesRegularExpression('~<div\s+data-controller="Stimulus--Controls">~', $html);
        $this->assertMatchesRegularExpression('~<button\s+data-Stimulus--Controls-target="resign" data-action="Stimulus--Controls#arm" type="button">Resign</button>~', $html);

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Expected attribute name when parsing the "<twig:stimulus_button" syntax');

        $twig->createTemplate('<twig:stimulus_button data-{{ controller }}-target="resign">Resign</twig:stimulus_button>');
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function provideComponentsWithOwnController(): iterable
    {
        foreach (self::provideMetadataCache() as $pipeline => [$metadataCache]) {
            yield $pipeline.', public property' => [$metadataCache, 'stimulus_own_property', 'own-property'];
            yield $pipeline.', #[ExposeInTemplate] method' => [$metadataCache, 'stimulus_own_method', 'own-method'];
            yield $pipeline.', #[ExposeInTemplate] private property' => [$metadataCache, 'stimulus_own_private_property', 'own-private-property'];
        }
    }

    #[DataProvider('provideComponentsWithOwnController')]
    public function testControllerExposedByTheComponentIsKept(bool $metadataCache, string $component, string $expected): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);

        $this->assertSame($expected, $this->render($component));
    }

    /**
     * An embedded component receives the context of the template around it,
     * `controller` included. Its own name has to replace that one.
     */
    #[DataProvider('provideMetadataCache')]
    public function testEmbeddedComponentDoesNotInheritController(bool $metadataCache): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $this->assertSame('Stimulus--Plain--Plain', trim(strip_tags($twig->render('stimulus_embedded_in_page.html.twig'))));
    }

    #[DataProvider('provideMetadataCache')]
    public function testComponentOutsideNamespaceGetsNothing(bool $metadataCache): void
    {
        self::bootKernel([
            'configs' => ['metadata_cache' => $metadataCache],
            'services' => [OutsideComponent::class],
        ]);

        $this->assertSame('(undefined)', $this->render('stimulus_outside'));
    }

    #[DataProvider('provideMetadataCache')]
    public function testWithoutNamespaceNoComponentGetsController(bool $metadataCache): void
    {
        self::bootKernel([
            'configs' => ['metadata_cache' => $metadataCache, 'component_namespace' => null],
            'services' => [Plain::class],
            // Required by TwigComponent 2.13+, prepended by the bundle only for component_namespace.
            'twig_component' => ['defaults' => ['App\\Twig\\Components\\' => 'components/']],
        ]);

        $this->assertSame('(undefined)', $this->render('stimulus_plain'));
    }

    /**
     * A LiveComponent is mounted for its first render and hydrated, not
     * mounted, for every request of its own; the variable is set in both.
     */
    #[DataProvider('provideMetadataCache')]
    public function testLiveComponentGetsController(bool $metadataCache): void
    {
        if (!trait_exists(InteractsWithLiveComponents::class)) {
            self::markTestSkipped('symfony/ux-live-component is not installed.');
        }

        $testCase = new class ('test') extends IntegrationTestCase {
            use InteractsWithLiveComponents;

            public function test(): void
            {
            }

            /**
             * @param array<string, mixed> $configs
             *
             * @return array{string, string}
             */
            public function renderMountedAndHydrated(bool $metadataCache, array $configs = []): array
            {
                self::ensureKernelShutdown();
                self::bootKernel(['configs' => ['metadata_cache' => $metadataCache] + $configs]);

                /** @var ComponentRendererInterface $renderer */
                $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

                return [
                    trim(strip_tags($renderer->createAndRender('stimulus_live_plain', ['id' => 'stimulus-live-plain']))),
                    trim(strip_tags((string) $this->createLiveComponent('stimulus_live_plain')->render())),
                ];
            }
        };

        $this->assertSame(['Stimulus--LivePlain', 'Stimulus--LivePlain'], $testCase->renderMountedAndHydrated($metadataCache));
        $this->assertSame(['stimulus--liveplain', 'stimulus--liveplain'], $testCase->renderMountedAndHydrated($metadataCache, ['stimulus' => ['lowercase_names' => true]]));
    }

    /**
     * A page controller using the Stimulus trait gets the namespace on
     * kernel.controller, with or without LiveComponent installed.
     */
    #[DataProvider('provideMetadataCache')]
    public function testControllerImplementingInterfaceReceivesNamespace(bool $metadataCache): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => $metadataCache]]);

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $controller = new PageAction();

        $dispatcher->dispatch(
            new ControllerEvent(self::$kernel, $controller, new Request(), HttpKernelInterface::MAIN_REQUEST),
            KernelEvents::CONTROLLER,
        );

        $this->assertSame('Stimulus--Page--PageAction', $controller->getController());
    }

    private function render(string $component): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return trim(strip_tags($renderer->createAndRender($component)));
    }
}
