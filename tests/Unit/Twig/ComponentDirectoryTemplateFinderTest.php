<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\UX\TwigComponent\ComponentTemplateFinderInterface;
use Tito10047\UX\Sdc\Twig\ComponentDirectoryTemplateFinder;
use Twig\Loader\FilesystemLoader;

final class ComponentDirectoryTemplateFinderTest extends TestCase
{
    /** The component directory: Twig path of the main namespace and of @component, as SdcExtension registers it. */
    private const COMPONENTS_DIR = __DIR__ . '/../Service/Fixtures';

    /** A component directory with templates named like their directory: `UI/Badge/Badge.html.twig`, and `Card/Card.html.twig` of the class next to it. */
    private const COLLAPSED_COMPONENTS_DIR = __DIR__ . '/Fixtures';

    /** Another Twig path of the main namespace, which is not the component directory. */
    private const TEMPLATES_DIR = __DIR__ . '/../../Integration/Fixtures/templates';

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function names(): iterable
    {
        yield 'named after its path' => ['components:Notice', 'components/Notice.html.twig'];
        yield 'index of a directory' => ['components:Panel', 'components/Panel/index.html.twig'];
        yield 'trailing whitespace' => ['components:Notice ', 'components/Notice.html.twig'];
        // A component class takes its name before the finder is asked; a class that is none does not.
        yield 'template of a component class, next to it' => ['Alert', null];
        yield 'template of a component class, by the path of its file' => ['Alert:Alert', null];
        yield 'page of a controller, next to it' => ['Homepage:HomepageAction', null];
        yield 'partial, named with a leading underscore' => ['Alert:_row', null];
        yield 'only in another Twig path' => ['base', null];
        yield 'nowhere' => ['Missing', null];
    }

    #[DataProvider('names')]
    public function testFindsTemplatesOfTheComponentDirectory(string $name, ?string $expected): void
    {
        $this->assertSame($expected, $this->createFinder(null)->findAnonymousComponentTemplate($name));
    }

    /**
     * A template named like its directory goes by the name of the directory,
     * as a component class there does (see ComponentName), and by no other.
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function collapsedNames(): iterable
    {
        yield 'named like its directory' => ['UI:Badge', 'UI/Badge/Badge.html.twig'];
        yield 'not by the path of its file' => ['UI:Badge:Badge', null];
        yield 'of a directory at the top' => ['Card', null];
        yield 'a template of the same name in the parent directory first' => ['Tip', 'Tip.html.twig'];
        yield 'which is not found by the path of the other' => ['Tip:Tip', null];
    }

    #[DataProvider('collapsedNames')]
    public function testFindsATemplateNamedLikeItsDirectoryByTheNameOfTheDirectory(string $name, ?string $expected): void
    {
        $this->assertSame($expected, $this->createFinder(null, self::COLLAPSED_COMPONENTS_DIR)->findAnonymousComponentTemplate($name));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function partials(): iterable
    {
        yield 'file name with a leading underscore' => ['Feed/_stream.html.twig', true];
        yield 'at the top' => ['_row.html.twig', true];
        yield 'Windows separators' => ['Feed\\_stream.html.twig', true];
        yield 'component' => ['Feed/Feed.html.twig', false];
        yield 'underscore in the middle' => ['Feed/Feed_stream.html.twig', false];
        yield 'only a directory with a leading underscore' => ['_Feed/Feed.html.twig', false];
    }

    #[DataProvider('partials')]
    public function testTellsPartials(string $templateFile, bool $expected): void
    {
        $this->assertSame($expected, ComponentDirectoryTemplateFinder::isPartial($templateFile));
    }

    public function testTwigComponentsKeepsPrecedence(): void
    {
        $this->assertSame('components/Alert.html.twig', $this->createFinder('components/Alert.html.twig')->findAnonymousComponentTemplate('Alert'));
    }

    private function createFinder(?string $innerTemplate, string $componentsDir = self::COMPONENTS_DIR): ComponentDirectoryTemplateFinder
    {
        $loader = new FilesystemLoader();
        $loader->addPath($componentsDir);
        $loader->addPath(self::TEMPLATES_DIR);
        $loader->addPath($componentsDir, 'component');

        $inner = new class ($innerTemplate) implements ComponentTemplateFinderInterface {
            public function __construct(private readonly ?string $template)
            {
            }

            public function findAnonymousComponentTemplate(string $name): ?string
            {
                return $this->template;
            }
        };

        return new ComponentDirectoryTemplateFinder($inner, $loader, $componentsDir);
    }
}
