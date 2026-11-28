# Diagnostics

Components degrade gracefully: a missing asset never breaks a page. To see what
each component gets, and what keeps any of it from loading, ask the bundle.

## `debug:sdc`

```bash
php bin/console debug:sdc
```

```
 --------------------------- -------------------------
  Component namespace         App\Component\
  Component directory         src_component
  Stimulus controller paths   assets/controllers
                              src_component
  render_component_assets()   templates/base.html.twig
 --------------------------- -------------------------

 ---------------- --------------------------------------- -------------------------- ------------------- ---------------------------------- ---------------------
  Component        Template                                CSS                        JS                  Preload                            Stimulus controller
 ---------------- --------------------------------------- -------------------------- ------------------- ---------------------------------- ---------------------
  UI:Alert:Alert   UI/Alert/Alert.html.twig (co-located)   UI/Alert/Alert.css         UI/Alert/Alert.js   UI/Alert/Inter.woff2 (#[Asset])    UI--Alert--Alert
  ⚠ Legacy:Old     ⚠ /Legacy/Old.html.twig (default)       ⚠ css/old.css (#[Asset])   -                   -                                  -
 ---------------- --------------------------------------- -------------------------- ------------------- ---------------------------------- ---------------------

Legacy:Old (App\Component\Legacy\Old)
-------------------------------------

 * The component has no template: none next to the class can be used, and "/Legacy/Old.html.twig", which Twig Components looks up by default, does not exist. […]
 * The asset "css/old.css" (#[Asset]) is not in the asset map, so the page links to it as it is and it will most likely not load. […]
```

It flags (⚠) a file next to a class that is outside every Twig or AssetMapper
path, an asset path the asset map does not know, a missing template, and a
template that uses `{{ controller }}` when StimulusBundle has no controller of
that name (without StimulusBundle the controller is shown as not checked).
Preloaded fonts and images have a column of their own. It reads the metadata from
where the pages do — the build-time cache with `metadata_cache: true` — so it
also shows a cache that predates a file you just added.

- `debug:sdc Alert` — only the components whose name or class contains `Alert`
  (any case); a single match is shown in detail: public paths, where each asset
  was declared, the routes of the controllers next to the class, and its
  [icons](#icons). No match exits with 1.
- `--format=json` — the same, for scripts and tools (see below).
- `--strict` — exits with 1 when there is a problem, for a CI step. Without it,
  like every `debug:*` command, it exits with 0. A later release may add checks,
  so `--strict` may find problems it did not find before.

Anonymous components are listed too, marked `(anonymous)`. So are the components
of bundles, such as `Turbo:Frame` of symfony/ux-turbo, as `debug:twig-component`
lists them; give a name to see only some. A component that Twig Components
renders with a service instead of a template, such as `UX:Icon` of
symfony/ux-icons, shows that service, marked `(renderer)`, and has no template
to miss. `debug:twig-component` complements the command with the props and hooks
of a component.

### The setup

The header shows what the bundle works with, which no component shows:

- **Component namespace** — `component_namespace`, marked `(from composer.json)`
  when it was [derived](configuration.md#component_namespace), `none (turned off)`
  for `component_namespace: false`;
- **Component directory** — `ux_components_dir`;
- **Stimulus controller paths** — the directories StimulusBundle finds controllers
  in, the component directory among them;
- **`render_component_assets()`** — the templates that call it.

It flags (⚠), as problems of the setup — listed under *Setup*, counted with the
others and failing `--strict` like them, whatever component is asked for:

- no component namespace: the classes of the component directory are not
  registered as services, their templates get no `controller` variable, and their
  routes are not loaded — the bundle then only serves anonymous components;
- a component directory that does not exist;
- no template that calls `render_component_assets()`, so no page gets the CSS and
  JS of its components. The check is static: the templates of every Twig path
  inside the project (not in `vendor/`) are read, and a template counts when it
  calls the function, not when it only names it in a comment or a string. A
  layout that comes from a bundle is not seen; at runtime, the bundle also logs
  a page that renders components without the placeholder (see [Logs](#logs));
- a component directory that holds `*_controller.js` files but is not a Stimulus
  controller path (with `stimulus: false`).

#### Are the Stimulus controllers of the components registered?

`debug:config stimulus` lists `assets/controllers` only, also when everything
works: the bundle adds the component directory to the paths of StimulusBundle's
controllers map, not to the `stimulus` configuration, so that it does not replace
the default `controller_paths` of an application without
`config/packages/stimulus.yaml`. To check the registration:

- *Stimulus controller paths* in the header of `debug:sdc`, or
  `setup.stimulus_controller_paths` of `--format=json`, lists the component
  directory;
- the *Stimulus controller* column shows the controller of each component, flagged
  (⚠) when the template uses `{{ controller }}` and StimulusBundle has no
  controller of that name; `stimulus_controller.registered` of `--format=json` is
  `true` for a controller StimulusBundle has;
- `php bin/console debug:asset-map` lists the `*_controller.js` files of the
  component directory.

### Icons

With [component icons](icons.md) on, the detail of a component lists, under
*Icons*, the SVG files next to its template with the `sdc:` name each goes by in
ux-icons (the name to use where a bare name does not work, such as a prop), the
files its template does not use, and the bare names its template uses without a
file:

```
  Icons   arrow → sdc:ui:alert:arrow
          star → sdc:ui:alert:star (no file: the global icon)
          ⚠ warning → sdc:ui:alert:warning (no file)
          old → sdc:ui:alert:old (not used by the template)
```

A bare name without a file renders the global icon of that name with
`fallback_to_global` on; it is flagged only when there is none (or the fallback
is off), since it would render as "Icon not found". So is a file whose name is
no valid icon name (`Arrow.svg`). The names are those of the compiled template:
a name that is not a constant — `ux_icon(icon)`, an icon passed to another
component as a prop — is only known on render, and is not checked.

### JSON output

```json
{
    "metadata_cache": true,
    "setup": {
        "component_namespace": "App\\Component\\",
        "component_namespace_source": "composer.json",
        "ux_components_dir": "/app/src_component",
        "ux_components_dir_exists": true,
        "stimulus_controller_paths": ["/app/assets/controllers", "/app/src_component"],
        "render_component_assets": ["templates/base.html.twig"],
        "problems": []
    },
    "components": [
        {
            "name": "UI:Alert:Alert",
            "class": "App\\Component\\UI\\Alert\\Alert",
            "template": {"name": "UI/Alert/Alert.html.twig", "origin": "co-located", "found": true},
            "assets": [
                {"path": "UI/Alert/Alert.css", "public_path": "/assets/UI/Alert/Alert-9c2e1d0.css", "type": "css", "source": "discovered", "priority": 0, "attributes": {}, "mapped": true}
            ],
            "stimulus_controller": {"name": "UI--Alert--Alert", "set_by_component": false, "used": true, "registered": true},
            "routes": [],
            "icons": [
                {"name": "arrow", "full_name": "sdc:ui:alert:arrow", "file": "UI/Alert/arrow.svg", "used": true, "global": null}
            ],
            "problems": []
        }
    ]
}
```

- `metadata_cache` — whether the metadata comes from the build-time cache.
- `setup` — [the setup](#the-setup): `component_namespace_source` is `config`,
  `composer.json` or `null` (no namespace); `stimulus_controller_paths` is `null`
  without StimulusBundle; `render_component_assets` lists the templates that call
  it, relative to the project; `problems` those of the setup.
- `class` — `null` for an anonymous component.
- `template.origin` — `co-located`, `explicit` (named by the registration),
  `method` (`template_from_method`; `name` is the method), `default` (the one
  Twig Components looks up), `anonymous` or `renderer` (no template: a service
  tagged `ux.twig_component.twig_renderer` renders the component; `name` is its
  class); `found` is `null` when the template is only known on render, and for
  `renderer`.
- `assets[].type` — `css`, `js`, `font` or `image`; `source` — `discovered`,
  `#[Asset]`, `#[AsSdcComponent]` or `#[Asset(component)]` (an asset of a
  [component it names](assets.md#assets-of-components-inserted-later)); `public_path` — `null` when the asset map does
  not know the path; `mapped` — `null` for a URL, linked as it is.
- `stimulus_controller` — the `controller` variable: its derived `name` (`null`
  outside `component_namespace`, for an anonymous component, or when the component
  sets it itself, `set_by_component`), whether the template `used` it, and whether
  StimulusBundle `registered` a controller of that name (`null` without
  StimulusBundle).
- `routes` — `{name, path}` of the controllers in the namespace of the class.
- `icons` — `null` for a template outside the component directory, or without
  component icons; otherwise each icon: `name` as the template writes it,
  `full_name` its `sdc:` name (`null` for a file whose name is no icon name),
  `file` relative to `ux_components_dir` (`null` for a name used without a
  file), whether the template `used` it (`null` when it does not compile), and
  for a name without a file whether it is a `global` icon.
- `problems` — one message per problem, as in the text output.

## Logs

The bundle logs what goes wrong while rendering, through the application's
`logger` (on the `ux_sdc` channel with MonologBundle):

| Level | When | Logged |
|-------|------|--------|
| warning | A co-located template is outside every Twig path, or a co-located CSS/JS file outside every AssetMapper path, so it is left out (see [Where components can live](components.md#where-components-can-live)). | in debug only; at build time (`metadata_cache: true`) into the container compiler log, shown in the profiler's *Logs* panel under *Container* |
| warning | An HTML page with a `<head>` renders components with assets but does not call `render_component_assets()`. Fragments without a `<head>` (partials) and Live Component and Turbo responses are not reported. | in debug only |
| warning | The `X-SDC-Assets` header of a fragment is longer than 2 KB, which a reverse proxy may reject (see [the header](live-and-turbo.md#the-x-sdc-assets-header)). | in debug only |
| warning | The page has its import map after `render_component_assets()`, so component modules come before it. | in debug only |
| warning | A component asset path is not in the asset map (a typo in `#[Asset]`, a file AssetMapper does not serve), so it is linked as it is. URLs (`https://…`, `//…`, `/…`) are linked as they are on purpose and not reported. | in debug only |
| error | `metadata_cache` is on but `%kernel.cache_dir%/sdc_metadata.php` does not exist — the cache was not warmed where the application runs, or the runtime cache directory differs from the build one. Pages still render, without component CSS and JS. | always |

Every message says what to change.

## Web profiler

With WebProfilerBundle (or just the FrameworkBundle profiler) in a debug
environment, the *UX SDC* panel shows what one request did:

- every component it rendered — name, class (or *anonymous component*), template,
  how many times — with the assets each asked for and where each was declared
  (`discovered`, `#[Asset]`, `#[AsSdcComponent]`);
- the assets of the response and how they got there: tags at the placeholder
  (with or without a `Link: preload`), a preload tag for a font or an image, an
  `X-SDC-Assets` entry for a Live Component, Turbo or partial response — or
  nothing, for a response that is not HTML, a streamed response or a
  sub-request (whose components are listed with the main request);
- which component asked for each asset, so an asset asked for by several renders
  shows up once, with all of them;
- the problems of that request: a page without the placeholder, an import map
  after the component modules, an asset path the asset map does not know, an
  asset of a type the bundle does not load, an `X-SDC-Assets` header too long for
  a proxy, the files next to a rendered component that had to be left out, and a
  component with assets rendered after the response got them (in the body of a
  streamed response).

The toolbar shows the number of components and loaded assets, in yellow when
there is a problem. The panel exists only in a debug container with the
profiler enabled; anywhere else nothing is recorded.
