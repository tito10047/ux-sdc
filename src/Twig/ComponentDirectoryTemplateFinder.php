<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Twig;

use Symfony\UX\TwigComponent\ComponentTemplateFinderInterface;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;
use Tito10047\UX\Sdc\Service\ComponentName;
use Twig\Loader\LoaderInterface;

/**
 * Finds anonymous components in `ux_sdc.ux_components_dir` too, named the way
 * a component class there is (see ComponentName): `UI/Badge/Badge.html.twig`
 * is `<twig:UI:Badge>`, like `App\Component\UI\Badge\Badge` with
 * `App\Component\` as the component namespace, and `UI/Badge.html.twig` is
 * `<twig:UI:Badge>` too. There is no name with the repeated segment:
 * `<twig:UI:Badge:Badge>` finds no `UI/Badge/Badge.html.twig`.
 *
 * Decorates the template finder of Twig Components, which looks anonymous
 * components up in `twig_component.anonymous_template_directory` (and in the
 * `components/` directory of a bundle) only. Those keep precedence: a template
 * is looked up here only when Twig Components finds none, and a component
 * class of the same name wins over both, as it always does.
 *
 * `Alert.html.twig` is tried first, then `Alert/Alert.html.twig` and, as Twig
 * Components does from 2.32 on, `Alert/index.html.twig`. When more than one
 * exists, the others are never rendered; `debug:sdc` reports them.
 *
 * A template next to a PHP file of the same name is not an anonymous component:
 * it belongs to that class, the way a component's template belongs to its
 * class. That is how the template of a controller is told apart, such as the
 * page `make:sdc-component --action` generates next to `HomepageAction.php`,
 * which extends a layout and is rendered by the controller, not by
 * `<twig:Page:Homepage:HomepageAction>`. AssetComponentCompilerPass applies
 * the same rule, so neither `debug:sdc` nor the metadata cache lists it.
 *
 * Nor is a template whose file name starts with `_`, the convention of Twig and
 * Sass for a partial: `Feed/_stream.html.twig` sits next to the component it
 * belongs to — a Turbo Stream, an e-mail, a part the component's template
 * includes — and stays an ordinary template, rendered with `include()` or
 * `render()`, not with `<twig:Feed:_stream>`. AssetComponentCompilerPass skips
 * those too.
 *
 * The template is looked up in the component directory alone, through the
 * namespace SdcExtension registers it under, and named without that namespace,
 * as a template next to a component class is: the component directory is the
 * first Twig path of the main namespace, so the name leads Twig to the same file.
 *
 * @internal
 */
final class ComponentDirectoryTemplateFinder implements ComponentTemplateFinderInterface
{
    private const TEMPLATE_SUFFIX = '.html.twig';

    /**
     * @param string $componentsDir `ux_sdc.ux_components_dir`, the directory SdcExtension registers as the `@component` Twig namespace
     */
    public function __construct(
        private readonly ComponentTemplateFinderInterface $inner,
        private readonly LoaderInterface $loader,
        private readonly string $componentsDir,
    ) {
    }

    /**
     * Whether a template file is the template of a class rather than of an
     * anonymous component: `Foo.html.twig` next to `Foo.php`. The PHP file is
     * enough, the class is not loaded: in the component directory, Composer's
     * PSR-4 autoloading makes the file the class of that name, component,
     * controller or anything else.
     */
    public static function belongsToClass(string $templateFile): bool
    {
        if (!str_ends_with($templateFile, self::TEMPLATE_SUFFIX)) {
            return false;
        }

        return is_file(substr($templateFile, 0, -\strlen(self::TEMPLATE_SUFFIX)) . '.php');
    }

    /**
     * Whether a template file is a partial rather than an anonymous component:
     * its file name starts with `_` (`Feed/_stream.html.twig`). The names of
     * the directories it is in do not count.
     */
    public static function isPartial(string $templateFile): bool
    {
        $position = strrpos(str_replace('\\', '/', $templateFile), '/');
        $fileName = false === $position ? $templateFile : substr($templateFile, $position + 1);

        return str_starts_with($fileName, '_');
    }

    public function findAnonymousComponentTemplate(string $name): ?string
    {
        $template = $this->inner->findAnonymousComponentTemplate($name);
        if (null !== $template) {
            return $template;
        }

        $segments = explode(ComponentName::SEPARATOR, rtrim($name));
        $path = implode('/', $segments);

        $candidates = [$path . '/' . end($segments) . '.html.twig', $path . '/index.html.twig'];
        // `UI/Badge/Badge.html.twig` is named `UI:Badge`, not `UI:Badge:Badge`.
        if (!ComponentName::endsWithRepeatedSegment($segments)) {
            array_unshift($candidates, $path . '.html.twig');
        }

        foreach ($candidates as $candidate) {
            if (!self::isPartial($candidate)
                && $this->loader->exists('@' . SdcExtension::TWIG_NAMESPACE . '/' . $candidate)
                && !self::belongsToClass(rtrim($this->componentsDir, '/\\') . '/' . $candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
