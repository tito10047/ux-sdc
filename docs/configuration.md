# Configuration

## Reference

The `ux_sdc` options with their defaults, as
`php bin/console config:dump-reference ux_sdc` prints them. Copied as is, this
registers the components only when composer.json maps a namespace to
`src_component/` (see [`component_namespace`](#component_namespace)).
[Installation](installation.md) has the whole setup.

```yaml
ux_sdc:

    # Root directory of the components: each component class sits in it next to its template, CSS and JS. Registered as a Twig path and as an AssetMapper path.
    ux_components_dir:    '%kernel.project_dir%/src_component'

    # PHP namespace mapped to ux_components_dir (PSR-4), e.g. "App\Component". When set, the classes in that directory are registered as autowired and autoconfigured services, and Stimulus controller names are derived relative to it. Null derives it from the PSR-4 "autoload" mapping of the project's composer.json that points to ux_components_dir (or to a directory containing it); when there is none, nothing is registered. False registers nothing and derives nothing: the application registers its components itself.
    component_namespace:  null

    # Integration with StimulusBundle. Accepts false as a shorthand for "enabled: false".
    stimulus:

        # Add ux_components_dir to the Stimulus controller paths, next to those of the application (assets/controllers by default), so that a *_controller.js next to a component is registered as a controller.
        enabled:              true

        # Register the controllers of ux_components_dir under a lowercase name (UI/Alert/Alert_controller.js as "ui--alert--alert" instead of "UI--Alert--Alert") and set {{ controller }} to it, so that Stimulus calls their ...ValueChanged() callbacks and names their outlet properties as usual. Takes effect only with StimulusBundle on AssetMapper. Changes the name of every component controller: update the names written by hand (anonymous components, outlets, CSS selectors), and run cache:clear after changing it.
        lowercase_names:      false

        # Attach the loader controller, which adds the assets of components arriving with a Live Component re-render or a Turbo Frame/Stream, to the <body> of every page with the render_component_assets() placeholder. Off: attach it yourself, <body {{ stimulus_controller(sdc_loader_controller) }}>. Takes effect only with StimulusBundle installed.
        attach_loader:        true

    # Routes of the #[Route] controllers in ux_components_dir, such as those make:sdc-component --action generates. Accepts false as a shorthand for "enabled: false". Takes effect only with component_namespace set.
    routing:

        # Load those routes through the "ux_sdc" route import (resource: ., type: ux_sdc) and, on Symfony 7.4+, through "resource: routing.controllers". Off: the import loads nothing and the classes are left out of routing.controllers; an import of the directory the application writes itself still works.
        enabled:              true

    # Defaults of make:sdc-component. Takes effect only with symfony/maker-bundle installed.
    maker:

        # Cascade layer the generated stylesheet wraps its rule in, e.g. "components" for @layer components { … }; the --css-layer option overrides it. Null: the rule is not in a layer.
        css_layer:            null

    # Experimental. Icons kept in the component's own folder: a bare name in the component's template, ux_icon('arrow') or <twig:ux:icon name="arrow" />, renders the arrow.svg next to it. Takes effect only with symfony/ux-icons 2.36.1+ installed and its bundle enabled. Accepts false as a shorthand for "enabled: false".
    icons:
        enabled:              true

        # Folder inside the component for its icons, e.g. "icons" for Alert/icons/arrow.svg. Empty: the component folder itself.
        subdir:               ''

        # When the component has no icon of that name, use the global icon (ux_icons.icon_dir).
        fallback_to_global:   true

        # Props of other components that a component's template passes icon names in, e.g. ["icon"]: a constant value such as <twig:Button icon="undo"> is rewritten to the full name of the component's icon, but only when the component has undo.svg. Empty: only ux_icon(), <twig:ux:icon> and sdc_icon() are rewritten.
        prop_names:           []

    # Load the CSS, JS and Twig template named after a component class and sitting next to it (Alert.php: Alert.css, Alert.js, Alert.html.twig) without declaring them. Assets declared with #[AsSdcComponent] or #[Asset] are loaded either way.
    auto_discovery:       true

    # How component metadata (assets and template) is found. true: once, when the container is built, into %kernel.cache_dir%/sdc_metadata.php; asset files added or removed later need a cache:clear. false: on render, from the files next to the component class, so new files are picked up without clearing the cache. auto: false when kernel.debug is on, true otherwise.
    metadata_cache:       auto # One of "auto"; true; false

    # Keep the Twig templates (*.twig) of ux_components_dir out of the AssetMapper, so that asset-map:compile does not publish them to public/assets/. The directory itself stays mapped for the component CSS and JS.
    exclude_templates_from_asset_map: true

    # The marker that render_component_assets() prints and that is replaced, in an HTML response, with the <link> and <script> tags of the components rendered on the page. Choose a string that cannot occur in the page otherwise.
    placeholder:          '<!-- __UX_TWIG_COMPONENT_ASSETS__ -->'

    # Service ID of a Tito10047\UX\Sdc\Csp\NonceProviderInterface supplying the Content Security Policy nonces of the current request, put on the injected <script> and <link> tags. "Tito10047\UX\Sdc\Csp\NelmioNonceProvider" uses those of NelmioSecurityBundle (its "csp" feature has to be on). Null injects the tags without a nonce.
    csp_nonce_provider:   null
```

A minimal configuration, the one the Flex recipe creates:

```yaml
# config/packages/ux_sdc.yaml
ux_sdc:
    ux_components_dir: '%kernel.project_dir%/src_component'
    component_namespace: 'App\Component'
```

`ux_components_dir` and `component_namespace` must describe the same Composer
PSR-4 mapping (see [Installation](installation.md#without-the-recipe)).

## `component_namespace`

Composer already knows which namespace the component directory holds, so
`component_namespace` can be left out: the bundle then reads the `autoload.psr-4`
section of the project's `composer.json` (in `%kernel.project_dir%`) and takes the
namespace mapped to `ux_components_dir`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/",
            "App\\Component\\": "src_component/"
        }
    }
}
```

gives `App\Component\` for the default `src_component/`. Trailing slashes, `./`,
an array of directories for one namespace and an absolute `ux_components_dir` are
all understood. Without a mapping of the directory itself, the deepest mapping of
a directory that contains it is used: `"App\\": "src/"` gives `App\Component\` for
`ux_components_dir: '%kernel.project_dir%/src/Component'`. Nothing is derived
when several namespaces are mapped to the directory (set the option to one of
them), from `autoload-dev` (it is not there once the application is installed
without its dev dependencies), or from the empty fallback prefix `""`.

The container tracks `composer.json`: in debug, a mapping added or changed later
is picked up on the next request. `debug:sdc` shows the namespace and whether it
was configured or derived (see [Diagnostics](diagnostics.md#the-setup)).

A configured `component_namespace` always wins. `component_namespace: false`
turns both the derivation and the registration off, for an application that
registers its components itself.

## `metadata_cache`

`metadata_cache` follows the debug flag, not the environment name: a `staging`
environment running with `APP_DEBUG=1` resolves metadata on render, and `prod` or
`test` without debug use the cache. The choice is made when the container is built,
so the option cannot come from an environment variable. With `true`, the cache is
rebuilt with the container: adding or removing an asset file next to a component
then needs a `cache:clear` (editing an existing file does not). With `false`, a
long-running worker (FrankenPHP, RoadRunner) remembers what it resolved for a
component until the worker restarts.

Both settings render the same pages; see [How it works](how-it-works.md) for what
each does and [Performance](how-it-works.md#performance) for what it costs.

## Parameters

| Parameter | Value |
|-----------|-------|
| `ux_sdc.ux_components_dir` | the configured `ux_components_dir`, for configuration of your own that points at the same directory |
| `app.ui_components.dir` | the same; **deprecated** since 1.0 and removed in 2.0 — `app.*` parameters belong to the application. Use `ux_sdc.ux_components_dir`. |

Every other parameter the bundle sets is internal.
