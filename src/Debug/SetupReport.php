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

/**
 * What `debug:sdc` shows about the bundle as a whole, before the components:
 * the component namespace and directory, the Stimulus controller paths, the
 * templates that print the asset placeholder, and what keeps the bundle from
 * doing anything at all.
 *
 * @internal
 */
final class SetupReport
{
    /** `ux_sdc.component_namespace` is set (or set to false, which turns it off). */
    public const NAMESPACE_FROM_CONFIG = 'config';
    /** Derived from the PSR-4 autoloading of the project's composer.json. */
    public const NAMESPACE_FROM_COMPOSER = 'composer.json';

    /**
     * @param self::NAMESPACE_FROM_*|null $componentNamespaceSource null when there is no namespace
     * @param list<string>|null           $stimulusControllerPaths  the paths StimulusBundle finds controllers in, null without StimulusBundle (or without AssetMapper)
     * @param list<string>|null           $placeholderTemplates     the templates that call render_component_assets(), null when the templates could not be looked at
     * @param list<string>                $scannedTemplateDirs      the directories looked at for those templates
     * @param list<string>                $problems
     */
    public function __construct(
        public readonly ?string $componentNamespace,
        public readonly ?string $componentNamespaceSource,
        public readonly string $componentsDir,
        public readonly bool $componentsDirExists,
        public readonly ?array $stimulusControllerPaths,
        public readonly ?array $placeholderTemplates,
        public readonly array $scannedTemplateDirs,
        public readonly array $problems,
    ) {
    }

    /**
     * @return array<string, mixed> the `setup` key of `debug:sdc --format=json`
     */
    public function toArray(): array
    {
        return [
            'component_namespace' => $this->componentNamespace,
            'component_namespace_source' => $this->componentNamespaceSource,
            'ux_components_dir' => $this->componentsDir,
            'ux_components_dir_exists' => $this->componentsDirExists,
            'stimulus_controller_paths' => $this->stimulusControllerPaths,
            'render_component_assets' => $this->placeholderTemplates,
            'problems' => $this->problems,
        ];
    }
}
