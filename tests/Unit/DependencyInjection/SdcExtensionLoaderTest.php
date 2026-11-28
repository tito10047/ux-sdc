<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Tito10047\UX\Sdc\DependencyInjection\SdcExtension;
use Tito10047\UX\Sdc\Response\PageAssetInjector;
use Tito10047\UX\Sdc\SdcBundle;

/**
 * `ux_sdc.stimulus.attach_loader`: the loader names a controller that
 * StimulusBundle registers, so it is attached only with StimulusBundle enabled.
 */
final class SdcExtensionLoaderTest extends TestCase
{
    private const STIMULUS_BUNDLE = 'Symfony\UX\StimulusBundle\StimulusBundle';

    /**
     * @return iterable<string, array{list<string>, array<string, mixed>, string|null}>
     */
    public static function provideLoaderAttachment(): iterable
    {
        yield 'StimulusBundle enabled' => [[self::STIMULUS_BUNDLE], [], SdcBundle::STIMULUS_CONTROLLER];
        yield 'StimulusBundle not enabled' => [[], [], null];
        yield 'turned off' => [[self::STIMULUS_BUNDLE], ['attach_loader' => false], null];
        yield 'with the component directory left out of the controller paths' => [[self::STIMULUS_BUNDLE], ['enabled' => false], SdcBundle::STIMULUS_CONTROLLER];
    }

    /**
     * @param list<string>         $bundles
     * @param array<string, mixed> $stimulusConfig
     */
    #[DataProvider('provideLoaderAttachment')]
    public function testLoaderControllerIsAttachedWithStimulusBundle(array $bundles, array $stimulusConfig, ?string $expected): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', array_combine($bundles, $bundles));

        (new SdcExtension())->load([['stimulus' => $stimulusConfig]], $container);

        $arguments = $container->getDefinition(PageAssetInjector::class)->getArguments();
        $this->assertSame($expected, $arguments['$loaderController'] ?? null);
    }
}
