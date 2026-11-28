<?php

use Symfony\Bundle\MakerBundle\MakerBundle;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mime\BodyRendererInterface;
use Tito10047\UX\Sdc\Mailer\AssetIsolatingBodyRenderer;
use Symfony\UX\StimulusBundle\StimulusBundle;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;
use Tito10047\UX\Sdc\Service\AssetRegistry;
use Tito10047\UX\Sdc\Service\ComponentMetadataResolver;
use Tito10047\UX\Sdc\Service\StimulusControllerNameResolver;
use Tito10047\UX\Sdc\EventListener\AssetResponseListener;
use Tito10047\UX\Sdc\Response\AssetResolver;
use Tito10047\UX\Sdc\Response\AssetTagRenderer;
use Tito10047\UX\Sdc\Response\FragmentAssetHeader;
use Tito10047\UX\Sdc\Response\PageAssetInjector;
use Tito10047\UX\Sdc\Response\ResponseClassifier;
use Tito10047\UX\Sdc\EventListener\ComponentRenderListener;
use Tito10047\UX\Sdc\EventListener\DevComponentRenderListener;
use Tito10047\UX\Sdc\Twig\AssetExtension;
use Tito10047\UX\Sdc\Twig\ComponentDirectoryTemplateFinder;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Tito10047\UX\Sdc\Maker\MakeSdcComponent;
use Tito10047\UX\Sdc\Routing\ComponentRouteLoader;
use Tito10047\UX\Sdc\Command\DebugSdcCommand;
use Tito10047\UX\Sdc\DataCollector\RequestTrace;
use Tito10047\UX\Sdc\Debug\ComponentInspector;
use Tito10047\UX\Sdc\Debug\SetupInspector;
use Tito10047\UX\Sdc\ImportMap\ComponentImportMapEntries;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * @link https://symfony.com/doc/current/bundles/best_practices.html#services
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // Tagged explicitly: these definitions are not autoconfigured, so implementing
    // ResetInterface alone would not register the service with `services_resetter`.
    $services->set(AssetRegistry::class)
        ->tag('kernel.reset', ['method' => 'reset']);

    // The collaborators of AssetResponseListener. The logger is optional, on the
    // `ux_sdc` channel when MonologBundle is installed (the tag is ignored
    // otherwise); what each reports, and why only in debug, is on its `$debug`.
    $services->set(AssetResolver::class)
        ->args([service(AssetMapperInterface::class)])
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->arg('$debug', '%kernel.debug%')
        ->tag('monolog.logger', ['channel' => 'ux_sdc']);

    $services->set(ResponseClassifier::class);

    $services->set(AssetTagRenderer::class);

    // The placeholder and the CSP nonce provider are set by SdcExtension.
    $services->set(PageAssetInjector::class)
        ->args([service(AssetTagRenderer::class)])
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->arg('$debug', '%kernel.debug%')
        ->arg('$trace', service(RequestTrace::class)->nullOnInvalid())
        ->tag('monolog.logger', ['channel' => 'ux_sdc']);

    $services->set(FragmentAssetHeader::class)
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->arg('$debug', '%kernel.debug%')
        ->tag('monolog.logger', ['channel' => 'ux_sdc']);

    // On `kernel.response`, priority 64: the listener stores the preload links in
    // the `_links` request attribute, which WebLink's AddLinkHeaderListener
    // (priority 0) turns into the `Link` header — so it has to run first. At equal priority the order would
    // depend on how the two services happen to be registered.
    //
    // The other core `kernel.response` listeners run at 0 or below, and after this
    // one is what they should see: ResponseListener (0, `Response::prepare()`,
    // which empties the content of a HEAD response), the web profiler toolbar
    // (-128, injects before `</body>`, independent of the placeholder),
    // DisallowRobotsIndexingListener (-255), SessionListener (-1000) and
    // ProfilerListener (-1024, records the final response). The only one above is
    // ControllerAttributesListener (10000, Symfony 8.1+), which only applies the
    // headers of controller attributes such as #[Cache]. 64 keeps clear of the
    // default priority without claiming the top of the stack.
    //
    // On `kernel.exception` it drops the assets of the page that failed, at
    // priority 128: before ErrorListener (-128) renders the error page, whose
    // components register their own assets, and before an application listener
    // at the default priority renders an error page of its own. A listener
    // above 128 that sets a response stops the event before it: its response
    // gets the assets of the page that failed.
    //
    // The placeholder is set by SdcExtension.
    $services->set(AssetResponseListener::class)
        ->args([
            service(AssetRegistry::class),
            service(AssetResolver::class),
            service(ResponseClassifier::class),
            service(PageAssetInjector::class),
            service(FragmentAssetHeader::class),
        ])
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->arg('$debug', '%kernel.debug%')
        ->arg('$trace', service(RequestTrace::class)->nullOnInvalid())
        ->tag('kernel.event_listener', [
            'event' => 'kernel.response',
            'method' => 'onKernelResponse',
            'priority' => 64,
        ])
        ->tag('kernel.event_listener', [
            'event' => 'kernel.exception',
            'method' => 'onKernelException',
            'priority' => 128,
        ])
        ->tag('monolog.logger', ['channel' => 'ux_sdc']);

    $services->set(StimulusControllerNameResolver::class)
        ->args(['%ux_sdc.component_namespace%']);

    // Besides rendering, both listeners hand the component namespace on
    // `kernel.controller` to a controller implementing ComponentNamespaceInterface:
    // a page controller using the Stimulus trait, or a LiveComponent, which is the
    // controller of its own re-render request and is never mounted in it.
    //
    // RequestTrace, here and above, exists only for the web profiler
    // (config/profiler.php); anywhere else these services get null.
    $services->set(ComponentRenderListener::class)
        ->args([
            service(SdcMetadataRegistry::class),
            service(AssetRegistry::class),
            service(StimulusControllerNameResolver::class),
            '%ux_sdc.component_namespace%',
            service(RequestTrace::class)->nullOnInvalid(),
        ])
        ->tag('kernel.event_listener', [
            'event' => 'Symfony\UX\TwigComponent\Event\PostMountEvent',
            'method' => 'onPostMount',
        ])
        ->tag('kernel.event_listener', [
            'event' => 'Symfony\UX\TwigComponent\Event\PreRenderEvent',
            'method' => 'onPreRender',
        ])
        ->tag('kernel.event_listener', [
            'event' => 'kernel.controller',
            'method' => 'onKernelController',
        ]);

    $services->set(DevComponentRenderListener::class)
        ->args([
            service(ComponentMetadataResolver::class),
            service(AssetRegistry::class),
            service(StimulusControllerNameResolver::class),
            '%ux_sdc.component_namespace%',
            service(RequestTrace::class)->nullOnInvalid(),
        ])
        ->tag('kernel.event_listener', [
            'event' => 'Symfony\UX\TwigComponent\Event\PostMountEvent',
            'method' => 'onPostMount',
        ])
        ->tag('kernel.event_listener', [
            'event' => 'Symfony\UX\TwigComponent\Event\PreRenderEvent',
            'method' => 'onPreRender',
        ])
        ->tag('kernel.event_listener', [
            'event' => 'kernel.controller',
            'method' => 'onKernelController',
        ]);

    // Anonymous components in ux_components_dir, looked up after those of
    // `twig_component.anonymous_template_directory`.
    $services->set(ComponentDirectoryTemplateFinder::class)
        ->decorate('ux.twig_component.component_template_finder')
        ->args([
            service('.inner'),
            service('twig.loader'),
            '%ux_sdc.ux_components_dir%',
        ]);

    // An e-mail renders its components into the message, not into the page the
    // request responds with. `twig.mime_body_renderer` exists only with
    // symfony/mailer installed; without it, the decorator is removed.
    if (interface_exists(BodyRendererInterface::class)) {
        $services->set(AssetIsolatingBodyRenderer::class)
            ->decorate('twig.mime_body_renderer', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->args([
                service('.inner'),
                service(AssetRegistry::class),
            ]);
    }

    $services->set(AssetExtension::class)
        ->args(['$placeholder' => '<!-- __UX_TWIG_COMPONENT_ASSETS__ -->'])
        ->tag('twig.extension');

    // Registered whether or not the bundle contributes routes: an application
    // importing "type: ux_sdc" keeps working with "ux_sdc.routing.enabled: false"
    // or without a component namespace, and the import then loads nothing.
    $services->set(ComponentRouteLoader::class)
        ->args([
            abstract_arg('ux_components_dir, absolute, or null'),
            abstract_arg('component_namespace, or null'),
        ])
        ->tag('routing.loader');

    // The module scripts of the components, as entries of the import map
    // (ImportMapCompilerPass hands them to AssetMapper's config reader, and
    // removes this service without AssetMapper). The resolver, without a
    // logger, and the components are set by AssetComponentCompilerPass.
    $services->set(ComponentImportMapEntries::class)
        ->args([
            service(SdcMetadataRegistry::class),
            abstract_arg('a ComponentMetadataResolver without a logger, or null with the metadata cache on, set by AssetComponentCompilerPass'),
            abstract_arg('whether ux_sdc.metadata_cache resolved to true, set by SdcExtension'),
            service('asset_mapper.repository'),
            service('asset_mapper.public_assets_path_resolver'),
            abstract_arg('the classes of the twig.component services that can have a script, set by AssetComponentCompilerPass'),
            abstract_arg('the templates of anonymous components that can have a script, set by AssetComponentCompilerPass'),
        ]);

    if (class_exists(Command::class)) {
        // Instantiated only when debug:sdc runs: the command is lazy, its name
        // being known from #[AsCommand].
        $services->set(ComponentInspector::class)
            ->args([
                service('ux.twig_component.component_factory'),
                service(SdcMetadataRegistry::class),
                service(ComponentMetadataResolver::class),
                abstract_arg('whether ux_sdc.metadata_cache resolved to true, set by SdcExtension'),
                service('twig'),
                service(AssetMapperInterface::class),
                service(StimulusControllerNameResolver::class),
                // Absent without StimulusBundle, or when it does not use AssetMapper.
                service('stimulus.asset_mapper.controllers_map_generator')->nullOnInvalid(),
                service('router')->nullOnInvalid(),
                abstract_arg('the classes of the twig.component services, set by AssetComponentCompilerPass'),
                abstract_arg('the component classes registered with an explicit template, set by AssetComponentCompilerPass'),
                service('ux.twig_component.component_template_finder'),
                abstract_arg('the templates of anonymous components, set by AssetComponentCompilerPass'),
                abstract_arg('the services rendering a component without a template, set by AssetComponentCompilerPass'),
                // Registered by SdcExtension with symfony/ux-icons installed.
                service('ux_sdc.debug.icon_inspector')->nullOnInvalid(),
            ]);

        $services->set(SetupInspector::class)
            ->args([
                '%ux_sdc.component_namespace%',
                abstract_arg('where ux_sdc.component_namespace comes from, set by SdcExtension'),
                abstract_arg('the namespaces composer.json maps to ux_components_dir, set by SdcExtension'),
                '%ux_sdc.ux_components_dir%',
                '%kernel.project_dir%',
                service('twig'),
                service('twig.loader.native_filesystem')->nullOnInvalid(),
                abstract_arg('the placeholder render_component_assets() prints, set by SdcExtension'),
                service('stimulus.asset_mapper.controllers_map_generator')->nullOnInvalid(),
                abstract_arg('whether ux_sdc.stimulus is on, set by SdcExtension'),
            ]);

        $services->set(DebugSdcCommand::class)
            ->args([service(ComponentInspector::class), service(SetupInspector::class)])
            ->tag('console.command');
    }

    if (class_exists(MakerBundle::class)) {
        $services->set(MakeSdcComponent::class)
            ->args([
                '%ux_sdc.ux_components_dir%',
                '%ux_sdc.component_namespace%',
                // Only --action needs Twig. Built eagerly, a Twig setup that cannot be
                // created (a configured path that does not exist) would take the whole
                // maker down with it.
                service_closure('twig'),
                '%ux_sdc.routing.enabled%',
                class_exists(StimulusBundle::class),
                // Where the Flex recipe puts config/routes/ux_sdc.yaml.
                '%kernel.project_dir%/config',
                '%ux_sdc.maker.css_layer%',
                '%.ux_sdc.stimulus.lowercase_names%',
            ])
            ->tag('maker.command');
    }
};
