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

use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Tito10047\UX\Sdc\Service\StimulusControllerNameResolver;

/**
 * Gives a class the name of its Stimulus controller, in PHP (getController())
 * and in its template ({{ controller }}). The class must also implement
 * ComponentNamespaceInterface, which is how the bundle hands it the namespace.
 *
 * Components do not need it for the template variable: the bundle sets
 * `controller` for every component in `component_namespace`. Use it when the
 * name is needed in PHP, or on a controller class.
 */
trait Stimulus
{
    private ?string $componentNamespace = null;

    private ?StimulusControllerNameResolver $stimulusControllerNameResolver = null;

    public function setComponentNamespace(string $namespace): void
    {
        $this->componentNamespace = $namespace;
    }

    /**
     * Called by the bundle right after setComponentNamespace(), with the
     * resolver that names the controllers of the templates, so that the name
     * follows `ux_sdc.stimulus.lowercase_names` as `{{ controller }}` does.
     *
     * @internal
     */
    public function setStimulusControllerNameResolver(StimulusControllerNameResolver $resolver): void
    {
        $this->stimulusControllerNameResolver = $resolver;
    }

    #[ExposeInTemplate("controller")]
    public function getController(): string
    {
        if (null === $this->componentNamespace) {
            throw new \LogicException('Component namespace is not set. Did you forget to implement ComponentNamespaceInterface?');
        }

        return ($this->stimulusControllerNameResolver ?? new StimulusControllerNameResolver($this->componentNamespace))->resolve(self::class)
            ?? throw new \LogicException(\sprintf('Cannot name the Stimulus controller of "%s": the class is not in the component namespace "%s", so no controller in the component directory is named after it.', self::class, $this->componentNamespace));
    }
}
