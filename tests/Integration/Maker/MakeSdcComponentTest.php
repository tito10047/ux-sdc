<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration\Maker;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\MakerBundle\Exception\RuntimeCommandException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Tito10047\UX\Sdc\Tests\Integration\IntegrationTestCase;

class MakeSdcComponentTest extends IntegrationTestCase
{
    private const NEW_COMPONENTS_DIR = __DIR__.'/../Fixtures/maker/components';

    protected function setUp(): void
    {
        if (!class_exists(\Symfony\Bundle\MakerBundle\MakerBundle::class)) {
            $this->markTestSkipped('MakerBundle is not installed.');
        }

        parent::setUp();
        $this->removeGeneratedComponents();
    }

    protected function tearDown(): void
    {
        $this->removeGeneratedComponents();
        parent::tearDown();
    }

    /**
     * Fixed paths rather than the ux_components_dir of the kernel: some tests
     * boot one with another directory, and a failing one may have written files.
     */
    private function removeGeneratedComponents(): void
    {
        $fixtures = \dirname(__DIR__).'/Fixtures';

        (new Filesystem())->remove([
            $fixtures.'/Component/UI',
            $fixtures.'/Component/Alert',
            $fixtures.'/Component/Page',
            $fixtures.'/Library/UI',
            self::NEW_COMPONENTS_DIR,
        ]);
    }

    public function testMakeSdcComponent(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel);

        $command = $application->find('make:sdc-component');
        $tester = new CommandTester($command);

        $tester->setInputs([
            'UI\Alert', // Component name
            // Generate stimulus controller? Only asked with StimulusBundle.
            ...(self::hasStimulusBundle() ? ['y'] : []),
        ]);

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.php');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.html.twig');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.css');
        if (self::hasStimulusBundle()) {
            $this->assertFileExists($baseDir . '/UI/Alert/Alert_controller.js');
        } else {
            $this->assertFileDoesNotExist($baseDir . '/UI/Alert/Alert_controller.js');
            $this->assertStringContainsString('No Stimulus controller is offered', $display);
        }

        // {{ controller }} needs neither a trait nor an interface: the bundle sets it for every component in the namespace.
        $this->assertSame(<<<'PHP'
            <?php

            namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\UI\Alert;

            use Tito10047\UX\Sdc\Attribute\AsSdcComponent;

            #[AsSdcComponent]
            final class Alert
            {
            }

            PHP, file_get_contents($baseDir . '/UI/Alert/Alert.php'));

        $stimulus = self::hasStimulusBundle() ? '.defaults(stimulus_controller(controller))' : '';
        $this->assertSame(<<<TWIG
            <div {{ attributes.defaults({class: 'alert'})$stimulus }}>
                {# The markup of Alert #}
            </div>

            TWIG, file_get_contents($baseDir . '/UI/Alert/Alert.html.twig'));

        // Unlayered: a rule in @layer loses to every unlayered rule of the application, whatever its specificity.
        $this->assertSame(<<<'CSS'
            .alert {
                /* Loaded only on the pages that render Alert. */
            }

            CSS, file_get_contents($baseDir . '/UI/Alert/Alert.css'));

        if (self::hasStimulusBundle()) {
            $this->assertSame(<<<'JS'
                import { Controller } from '@hotwired/stimulus';

                /*
                 * The controller of Alert, attached to it by
                 * {{ stimulus_controller(controller) }} in Alert.html.twig.
                 *
                 * Its name keeps the capitals of the file path. Targets, actions, classes and
                 * values work, but Stimulus does not call fooValueChanged() callbacks for such a
                 * name: read this.fooValue where it is needed instead.
                 */

                /* stimulusFetch: 'lazy' */
                export default class extends Controller {
                    connect() {
                        // Called each time the element of the component is added to the page.
                    }
                }

                JS, file_get_contents($baseDir . '/UI/Alert/Alert_controller.js'));
        }

        $this->assertStringContainsString('tests/Integration/Fixtures/Component/UI/Alert/Alert.php', $display);
    }

    /**
     * The generated template passes {{ controller }} to stimulus_controller();
     * it has to name the generated Alert_controller.js the way StimulusBundle does.
     */
    public function testGeneratedComponentRendersItsStimulusController(): void
    {
        if (!self::hasStimulusBundle()) {
            self::markTestSkipped('symfony/stimulus-bundle is not installed; testStimulusOptionNeedsStimulusBundle covers its absence.');
        }

        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->execute(['name' => 'UI:Alert', '--stimulus' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        // A new container, which registers the generated class.
        self::ensureKernelShutdown();
        self::bootKernel();

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');
        $html = $renderer->createAndRender('UI:Alert:Alert');

        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        $this->assertInstanceOf(ControllersMapGenerator::class, $generator);
        $this->assertArrayHasKey('UI--Alert--Alert', $generator->getControllersMap());

        $this->assertStringContainsString('data-controller="UI--Alert--Alert"', $html);
    }

    /**
     * With `ux_sdc.stimulus.lowercase_names` the name is lowercase on both
     * sides, and the comment about capitals is left out.
     */
    public function testGeneratedComponentWithLowercaseControllerNames(): void
    {
        if (!self::hasStimulusBundle()) {
            self::markTestSkipped('symfony/stimulus-bundle is not installed; testStimulusOptionNeedsStimulusBundle covers its absence.');
        }

        $configs = ['configs' => ['stimulus' => ['lowercase_names' => true]]];
        self::bootKernel($configs);
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->execute(['name' => 'UI:Alert', '--stimulus' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertIsString($baseDir);
        $this->assertStringStartsWith(<<<'JS'
            import { Controller } from '@hotwired/stimulus';

            /*
             * The controller of Alert, attached to it by
             * {{ stimulus_controller(controller) }} in Alert.html.twig.
             */

            /* stimulusFetch: 'lazy' */

            JS, (string) file_get_contents($baseDir . '/UI/Alert/Alert_controller.js'));

        self::ensureKernelShutdown();
        self::bootKernel($configs);

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');
        $html = $renderer->createAndRender('UI:Alert:Alert');

        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        $this->assertInstanceOf(ControllersMapGenerator::class, $generator);
        $this->assertArrayHasKey('ui--alert--alert', $generator->getControllersMap());

        $this->assertStringContainsString('data-controller="ui--alert--alert"', $html);
    }

    /**
     * Without StimulusBundle the template of the controller would call a Twig
     * function that does not exist, and the component would not render.
     */
    public function testStimulusOptionNeedsStimulusBundle(): void
    {
        if (self::hasStimulusBundle()) {
            self::markTestSkipped('Only without symfony/stimulus-bundle installed, as in the "Tests without LiveComponent" CI job.');
        }

        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));

        try {
            $tester->execute(['name' => 'UI:Alert', '--stimulus' => true], ['interactive' => false]);
            $this->fail('The maker generated a Stimulus controller without StimulusBundle.');
        } catch (RuntimeCommandException $e) {
            $this->assertStringContainsString('Run "composer require symfony/stimulus-bundle" first, or leave --stimulus out.', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(\dirname(__DIR__).'/Fixtures/Component/UI');
    }

    public function testMakeSdcComponentWithColonSeparator(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel);

        $command = $application->find('make:sdc-component');
        $tester = new CommandTester($command);

        $tester->setInputs([
            'UI:Alert', // Component name with colon
            // Generate stimulus controller? Only asked with StimulusBundle.
            ...(self::hasStimulusBundle() ? ['n'] : []),
        ]);

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.php');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.html.twig');
        $this->assertFileExists($baseDir . '/UI/Alert/Alert.css');

        $phpContent = file_get_contents($baseDir . '/UI/Alert/Alert.php');
        $this->assertStringContainsString('namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\UI\Alert;', $phpContent);
    }

    public function testMakeSdcComponentNoInteractionNoStimulus(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel);

        $command = $application->find('make:sdc-component');
        $tester = new CommandTester($command);

        // Name is passed as argument, no stimulus option
        $tester->execute([
            'name' => 'Alert',
        ], [
            'interactive' => false,
        ]);

        $tester->assertCommandIsSuccessful();

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertFileExists($baseDir . '/Alert/Alert.php');
        $this->assertFileExists($baseDir . '/Alert/Alert.html.twig');
        $this->assertFileDoesNotExist($baseDir . '/Alert/Alert_controller.js');

        $twigContent = file_get_contents($baseDir . '/Alert/Alert.html.twig');
        $this->assertStringNotContainsString('stimulus_controller', $twigContent);
    }

    /**
     * The class of the root element, and the selector of the stylesheet, are
     * kebab-cased like CSS class names, as the path of a generated page is.
     */
    public function testCssClassIsKebabCased(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->execute(['name' => 'UI:date_picker'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertStringStartsWith("<div {{ attributes.defaults({class: 'date-picker'}) }}>\n", (string) file_get_contents($baseDir . '/UI/DatePicker/DatePicker.html.twig'));
        $this->assertStringStartsWith(".date-picker {\n", (string) file_get_contents($baseDir . '/UI/DatePicker/DatePicker.css'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideReservedWords(): iterable
    {
        yield 'Switch' => ['UI:Switch', 'Switch'];
        yield 'lowercase, PascalCased by the maker' => ['UI/list', 'List'];
        yield 'without a namespace' => ['Match', 'Match'];
    }

    /**
     * Every class in ux_components_dir is a service: a class PHP cannot parse
     * would break every command and page of the application, until removed.
     */
    #[DataProvider('provideReservedWords')]
    public function testReservedWordFailsBeforeAnythingIsWritten(string $name, string $className): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));

        try {
            $tester->execute(['name' => $name, '--action' => true], ['interactive' => false]);
            $this->fail('The maker generated a class named after a reserved word.');
        } catch (RuntimeCommandException $e) {
            $this->assertStringContainsString(\sprintf('"%s" is a reserved keyword', $className), $e->getMessage());
            $this->assertStringContainsString(\sprintf('The class of a component is named like its directory and its files (%1$s/%1$s.php, %1$s.html.twig, %1$s.css), so the component needs another name.', $className), $e->getMessage());
        }

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertIsString($baseDir);
        $this->assertDirectoryDoesNotExist($baseDir.'/UI');
        $this->assertDirectoryDoesNotExist($baseDir.'/Match');
    }

    /**
     * A reserved word in a namespace is valid PHP since 8.0: only the class is not.
     */
    public function testReservedWordInANamespaceIsAccepted(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->execute(['name' => 'UI:List:Item'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertStringContainsString('namespace Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\UI\List\Item;', (string) file_get_contents($baseDir.'/UI/List/Item/Item.php'));
    }

    public function testInteractiveReservedWordIsAskedAgain(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->setInputs([
            'UI:Switch', // Refused
            'UI:Toggle',
            ...(self::hasStimulusBundle() ? ['n'] : []),
            'n',         // Action?
        ]);

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('"Switch" is a reserved keyword', $tester->getDisplay());
        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertFileExists($baseDir.'/UI/Toggle/Toggle.php');
        $this->assertDirectoryDoesNotExist($baseDir.'/UI/Switch');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, string|null}>
     */
    public static function provideCssLayers(): iterable
    {
        yield 'option' => [[], ['--css-layer' => 'components'], 'components'];
        yield 'sublayer' => [[], ['--css-layer' => 'components.ui'], 'components.ui'];
        yield 'configuration' => [['maker' => ['css_layer' => 'components']], [], 'components'];
        yield 'option over configuration' => [['maker' => ['css_layer' => 'components']], ['--css-layer' => 'ui'], 'ui'];
        yield 'empty option turns the configuration off' => [['maker' => ['css_layer' => 'components']], ['--css-layer' => ''], null];
    }

    /**
     * @param array<string, mixed>  $configs
     * @param array<string, string> $options
     */
    #[DataProvider('provideCssLayers')]
    public function testStylesheetInACascadeLayer(array $configs, array $options, ?string $layer): void
    {
        self::bootKernel(['configs' => $configs]);
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));
        $tester->execute(['name' => 'UI:Alert', ...$options], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $expected = null === $layer ? <<<'CSS'
            .alert {
                /* Loaded only on the pages that render Alert. */
            }

            CSS : <<<CSS
            @layer $layer {
                .alert {
                    /* Loaded only on the pages that render Alert. */
                }
            }

            CSS;

        $baseDir = self::getContainer()->getParameter('ux_sdc.ux_components_dir');
        $this->assertSame($expected, file_get_contents($baseDir.'/UI/Alert/Alert.css'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, string}>
     */
    public static function provideInvalidCssLayers(): iterable
    {
        yield 'option' => [[], ['--css-layer' => 'my layer'], 'The cascade layer "my layer" given with --css-layer is not a layer name'];
        yield 'configuration' => [['maker' => ['css_layer' => '1st']], [], 'The cascade layer "1st" of "ux_sdc.maker.css_layer" is not a layer name'];
    }

    /**
     * @param array<string, mixed>  $configs
     * @param array<string, string> $options
     */
    #[DataProvider('provideInvalidCssLayers')]
    public function testInvalidCssLayerFailsBeforeAnythingIsWritten(array $configs, array $options, string $message): void
    {
        self::bootKernel(['configs' => $configs]);
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));

        try {
            $tester->execute(['name' => 'UI:Alert', ...$options], ['interactive' => false]);
            $this->fail('The maker generated a stylesheet in an invalid layer.');
        } catch (RuntimeCommandException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(\dirname(__DIR__).'/Fixtures/Component/UI');
    }

    private static function hasStimulusBundle(): bool
    {
        return class_exists(StimulusBundle::class);
    }

    /**
     * Kernel options, and the message. ux_components_dir does not exist yet, as
     * in an application about to get its first component: once it holds classes,
     * a namespace that does not match makes the container fail to build.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideMismatchedConfiguration(): iterable
    {
        $fixtures = \dirname(__DIR__).'/Fixtures';

        yield 'namespace of another directory' => [
            ['configs' => ['component_namespace' => 'Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Library', 'ux_components_dir' => self::NEW_COMPONENTS_DIR]],
            'would be written to "'.$fixtures.'/Library/UI/Alert", but its template and assets to "'.$fixtures.'/maker/components/UI/Alert". "ux_sdc.component_namespace" (Tito10047\\UX\\Sdc\\Tests\\Integration\\Fixtures\\Library\\) has to be the namespace Composer\'s PSR-4 autoloading maps to "ux_sdc.ux_components_dir"',
        ];
        yield 'namespace Composer does not autoload' => [
            ['configs' => ['component_namespace' => 'Acme\\NotAutoloaded', 'ux_components_dir' => self::NEW_COMPONENTS_DIR]],
            'Composer\'s autoloading does not know where to put the class "Acme\\NotAutoloaded\\UI\\Alert\\Alert".',
        ];
        yield 'no namespace' => [
            // Without component_namespace, TwigComponent 3 wants defaults of the application.
            ['configs' => ['component_namespace' => null], 'twig_component' => ['defaults' => ['App\\Twig\\Components\\' => 'components/']]],
            'make:sdc-component needs "ux_sdc.component_namespace"',
        ];
    }

    /**
     * Instead of a class in one directory and its template and assets in another.
     *
     * @param array<string, mixed> $kernelOptions
     */
    #[DataProvider('provideMismatchedConfiguration')]
    public function testMismatchedConfigurationFailsBeforeAnythingIsWritten(array $kernelOptions, string $message): void
    {
        self::bootKernel($kernelOptions);
        $tester = new CommandTester((new Application(self::$kernel))->find('make:sdc-component'));

        try {
            $tester->execute(['name' => 'UI:Alert'], ['interactive' => false]);
            $this->fail('The maker generated a component with a configuration that scatters it.');
        } catch (RuntimeCommandException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(self::NEW_COMPONENTS_DIR);
        $this->assertDirectoryDoesNotExist(\dirname(__DIR__).'/Fixtures/Library/UI');
        $this->assertDirectoryDoesNotExist(\dirname(__DIR__).'/Fixtures/Component/UI');
    }
}
