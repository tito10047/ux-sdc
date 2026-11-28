<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Stimulus;

use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;
use Symfony\UX\StimulusBundle\AssetMapper\MappedControllerAsset;
use Tito10047\UX\Sdc\Service\StimulusControllerNameResolver;

/**
 * Registers the controllers of the component directory under a lowercase
 * name, with `ux_sdc.stimulus.lowercase_names` on.
 *
 * StimulusBundle names a controller after its path and keeps the case, so
 * `UI/Alert/Alert_controller.js` is `UI--Alert--Alert`. Stimulus builds the
 * names of the attributes it watches from the identifier as it is, while the
 * browser lowercases attribute names: it never matches
 * `data-UI--Alert--Alert-count-value` with `data-ui--alert--alert-count-value`,
 * and calls no `countValueChanged()`. Under the lowercase name it does.
 *
 * The map of controllers is all StimulusBundle names them by: the loader
 * (`@symfony/stimulus-bundle/controllers.js`, eager and lazy controllers
 * alike) registers each under its key, and `stimulus_controller()` writes the
 * name it is given — `{{ controller }}`, which StimulusControllerNameResolver
 * lowercases the same way. Controllers outside the component directory, and
 * those of UX packages (controllers.json), keep their names.
 *
 * StimulusBundle's consumers ask for the ControllersMapGenerator class, which
 * has no interface, hence a subclass. It decorates the generator rather than
 * calling the constructor of its parent, whose arguments change between
 * StimulusBundle versions: every public method is delegated to the generator
 * it wraps.
 *
 * @internal
 */
final class ComponentControllersMapGenerator extends ControllersMapGenerator
{
    /** The component directory with a trailing slash, as StimulusControllerPathsCompilerPass resolves it. */
    private readonly string $componentsDir;

    /**
     * @param string $componentsDir the absolute, real path of the component directory, with forward slashes
     */
    public function __construct(
        private readonly ControllersMapGenerator $inner,
        string $componentsDir,
    ) {
        $this->componentsDir = rtrim($componentsDir, '/').'/';
    }

    /**
     * @return array<string, MappedControllerAsset>
     */
    public function getControllersMap(): array
    {
        $controllers = [];
        $registeredAs = [];

        foreach ($this->inner->getControllersMap() as $name => $controller) {
            $name = (string) $name;
            $key = $this->isComponentController($controller) ? StimulusControllerNameResolver::lowercase($name) : $name;

            if (isset($controllers[$key])) {
                throw new \LogicException(\sprintf('Two Stimulus controllers are registered as "%s": "%s" and "%s". "ux_sdc.stimulus.lowercase_names" lowercases the name of every controller in the component directory; rename one of the files.', $key, $registeredAs[$key], $controller->asset->sourcePath));
            }

            $controllers[$key] = $controller;
            $registeredAs[$key] = $controller->asset->sourcePath;
        }

        return $controllers;
    }

    public function getControllersJsonPath(): string
    {
        return $this->inner->getControllersJsonPath();
    }

    /**
     * @return array<mixed>
     */
    public function getControllerPaths(): array
    {
        return $this->inner->getControllerPaths();
    }

    private function isComponentController(MappedControllerAsset $controller): bool
    {
        return str_starts_with(str_replace('\\', '/', $controller->asset->sourcePath), $this->componentsDir);
    }
}
