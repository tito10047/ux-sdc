<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Debug;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;
use Twig\Source;
use Twig\Token;

/**
 * Describes the bundle as a whole for `debug:sdc`: what it was configured
 * with, and what keeps it from doing anything — no component namespace, no
 * component directory, no template printing the asset placeholder — which no
 * single component shows.
 *
 * Whether a template calls render_component_assets() is a static check: the
 * Twig templates of the project (every path of Twig's filesystem loader inside
 * kernel.project_dir, outside its vendor/ directory) are read, and those that
 * name the function are tokenized to make sure they call it. A layout that
 * comes from a bundle in vendor/, or from another loader, is not seen.
 *
 * The Stimulus controller paths are those of StimulusBundle's controllers map
 * generator, which StimulusControllerPathsCompilerPass adds the component
 * directory to: `debug:config stimulus` shows the configuration, which does
 * not have it.
 *
 * @internal
 */
final class SetupInspector
{
    private const RENDER_FUNCTION = 'render_component_assets';

    private ?SetupReport $report = null;

    /**
     * @param string|null                  $componentNamespace       `ux_sdc.component_namespace`, as configured or derived
     * @param SetupReport::NAMESPACE_FROM_*|null $componentNamespaceSource
     * @param list<string>                 $composerNamespaces       the namespaces composer.json maps to the component directory, when it could not pick one
     * @param ControllersMapGenerator|null $controllersMapGenerator  absent without StimulusBundle or without AssetMapper
     * @param bool                         $stimulusEnabled          whether `ux_sdc.stimulus` is on
     */
    public function __construct(
        private readonly ?string $componentNamespace,
        private readonly ?string $componentNamespaceSource,
        private readonly array $composerNamespaces,
        private readonly string $componentsDir,
        private readonly string $projectDir,
        private readonly Environment $twig,
        private readonly ?FilesystemLoader $twigLoader,
        private readonly string $placeholder,
        private readonly ?ControllersMapGenerator $controllersMapGenerator,
        private readonly bool $stimulusEnabled,
    ) {
    }

    public function inspect(): SetupReport
    {
        if (null !== $this->report) {
            return $this->report;
        }

        $problems = [];

        $componentsDir = $this->absolute($this->componentsDir);
        $componentsDirExists = is_dir($componentsDir);
        $relativeComponentsDir = $this->relative($componentsDir);

        if (!$componentsDirExists) {
            $problems[] = \sprintf('The component directory "%s" ("ux_sdc.ux_components_dir") does not exist: it is not a Twig, AssetMapper or Stimulus path, and holds no component. Create it, e.g. with "bin/console make:sdc-component".', $relativeComponentsDir);
        }

        if (null === $this->componentNamespace && null === $this->componentNamespaceSource) {
            $problems[] = \sprintf(
                'No "ux_sdc.component_namespace": the classes of "%s" are not registered as services, their templates get no "controller" variable and their routes are not loaded. %s',
                $relativeComponentsDir,
                \count($this->composerNamespaces) > 1
                    ? \sprintf('The "autoload.psr-4" of composer.json maps several namespaces to the directory (%s): set the option to one of them.', implode(', ', array_map(static fn (string $namespace): string => '"' . $namespace . '"', $this->composerNamespaces)))
                    : \sprintf('Set the option, or map the directory in the "autoload.psr-4" of composer.json (e.g. "App\\\\Component\\\\": "%s/") to have it derived.', $relativeComponentsDir),
            );
        }

        $stimulusControllerPaths = $this->stimulusControllerPaths();
        if (null !== $stimulusControllerPaths && $componentsDirExists && !$this->isStimulusPath($componentsDir, $stimulusControllerPaths) && $this->hasStimulusControllers($componentsDir)) {
            $problems[] = $this->stimulusEnabled
                ? \sprintf('The component directory "%s" holds Stimulus controllers, but is not a Stimulus controller path. Run "bin/console cache:clear".', $relativeComponentsDir)
                : \sprintf('The component directory "%s" holds Stimulus controllers, but is not a Stimulus controller path: "ux_sdc.stimulus" is off. Turn it on, or add the directory to "stimulus.controller_paths".', $relativeComponentsDir);
        }

        [$placeholderTemplates, $scannedDirs] = $this->findPlaceholderTemplates();
        if ([] === $placeholderTemplates) {
            $problems[] = \sprintf(
                'No template calls render_component_assets(), so no page gets the CSS and JS of its components. Call it in the <head> of the layout ({{ render_component_assets() }} in templates/base.html.twig). Templates looked at: %s; a layout outside of them (in a bundle) is not seen.',
                [] === $scannedDirs ? 'none' : implode(', ', array_map(fn (string $dir): string => '"' . $this->relative($dir) . '"', $scannedDirs)),
            );
        }

        return $this->report = new SetupReport(
            $this->componentNamespace,
            $this->componentNamespaceSource,
            $componentsDir,
            $componentsDirExists,
            $stimulusControllerPaths,
            $placeholderTemplates,
            $scannedDirs,
            $problems,
        );
    }

    /**
     * A path as shown in text: relative to the project directory when inside it.
     */
    public function relative(string $path): string
    {
        $projectDir = rtrim(Path::canonicalize($this->projectDir), '/');
        $path = Path::canonicalize($path);

        if ($path === $projectDir) {
            return '.';
        }

        return str_starts_with($path, $projectDir . '/') ? substr($path, \strlen($projectDir) + 1) : $path;
    }

    /**
     * @return list<string>|null
     */
    private function stimulusControllerPaths(): ?array
    {
        // getControllerPaths() arrived in StimulusBundle 2.x; its paths are
        // those the controllers are looked for in.
        // @phpstan-ignore function.alreadyNarrowedType (analysed against the newest StimulusBundle)
        if (null === $this->controllersMapGenerator || !method_exists($this->controllersMapGenerator, 'getControllerPaths')) {
            return null;
        }

        $paths = [];
        foreach ($this->controllersMapGenerator->getControllerPaths() as $path) {
            if (\is_string($path)) {
                $paths[] = $this->absolute($path);
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     */
    private function isStimulusPath(string $directory, array $paths): bool
    {
        $directory = self::comparable($directory);
        foreach ($paths as $path) {
            if (self::comparable($path) === $directory) {
                return true;
            }
        }

        return false;
    }

    private function hasStimulusControllers(string $directory): bool
    {
        $finder = (new Finder())->files()->in($directory)->name(['*_controller.js', '*-controller.js', '*_controller.ts', '*-controller.ts']);

        return $finder->hasResults();
    }

    /**
     * The templates of the project that call render_component_assets() (or
     * print the placeholder itself), relative to the project directory, and
     * the directories looked at; null instead of the templates without Twig's
     * filesystem loader.
     *
     * @return array{list<string>|null, list<string>}
     */
    private function findPlaceholderTemplates(): array
    {
        if (null === $this->twigLoader) {
            return [null, []];
        }

        $projectDir = self::comparable($this->projectDir);
        $vendorDir = $projectDir . '/vendor';

        $dirs = [];
        foreach ($this->twigLoader->getNamespaces() as $namespace) {
            foreach ($this->twigLoader->getPaths($namespace) as $path) {
                $dir = self::comparable($this->absolute($path));
                if (!is_dir($dir) || !str_starts_with($dir . '/', $projectDir . '/') || str_starts_with($dir . '/', $vendorDir . '/')) {
                    continue;
                }
                $dirs[$dir] = true;
            }
        }

        // A directory inside another one is looked at with it.
        $dirs = array_keys($dirs);
        sort($dirs);
        $roots = [];
        foreach ($dirs as $dir) {
            $last = end($roots);
            if (false === $last || !str_starts_with($dir . '/', $last . '/')) {
                $roots[] = $dir;
            }
        }

        if ([] === $roots) {
            return [[], []];
        }

        $templates = [];
        foreach ((new Finder())->files()->in($roots)->name('*.twig')->sortByName() as $file) {
            $contents = @file_get_contents($file->getPathname());
            if (false === $contents || (!str_contains($contents, self::RENDER_FUNCTION) && !str_contains($contents, $this->placeholder))) {
                continue;
            }

            if (str_contains($contents, $this->placeholder) || $this->callsFunction($contents, $file->getPathname())) {
                $templates[] = $this->relative($file->getPathname());
            }
        }

        return [$templates, $roots];
    }

    /**
     * Whether the template calls the function, rather than only naming it in a
     * comment or a string. A template that does not tokenize is given the
     * benefit of the doubt: its error is reported when it is rendered.
     */
    private function callsFunction(string $contents, string $path): bool
    {
        try {
            $stream = $this->twig->tokenize(new Source($contents, $path, $path));
        } catch (TwigError) {
            return true;
        }

        while (!$stream->isEOF()) {
            $token = $stream->next();
            // The parenthesis is a punctuation token up to Twig 3.20, an
            // operator from 3.21 on.
            $next = $stream->getCurrent();
            if ($token->test(Token::NAME_TYPE, self::RENDER_FUNCTION) && ($next->test(Token::PUNCTUATION_TYPE, '(') || $next->test(Token::OPERATOR_TYPE, '('))) {
                return true;
            }
        }

        return false;
    }

    private function absolute(string $path): string
    {
        return Path::makeAbsolute($path, $this->projectDir);
    }

    /**
     * An absolute path comparable with another one: symlinks and "../"
     * resolved when it exists, forward slashes, no trailing slash.
     */
    private static function comparable(string $path): string
    {
        $real = realpath($path);

        return rtrim(Path::canonicalize(false !== $real ? $real : $path), '/');
    }
}
