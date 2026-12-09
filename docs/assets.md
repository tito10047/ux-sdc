# Assets

A component's stylesheets and scripts reach the page only when the component is
rendered on it. They come from two places: the files
[discovered next to the class](components.md#co-located-files) (or the template,
for an [anonymous component](components.md#anonymous-components)), and the ones
[declared](#declaring-assets) with `#[AsSdcComponent]` and `#[Asset]`.

## What a page gets

`{{ render_component_assets() }}` in the `<head>` of the layout
([Installation](installation.md#without-the-recipe), step 4) prints a placeholder.
When the response is sent, the placeholder is replaced with the tags of the
components rendered on the page, sorted by priority. On a page that renders an
`Alert` with `Alert.css` and `Alert.js` next to its class, the `<head>` gets

```html
<link rel="stylesheet" href="/assets/Alert/Alert-9c2e1d0.css" data-turbo-track="dynamic">
<script src="/assets/Alert/Alert-3b1f2a4.js" type="module"></script>
```

(see [Turbo](live-and-turbo.md#turbo) for `data-turbo-track`) and the response a
`Link: </assets/Alert/Alert-9c2e1d0.css>; rel="preload"; as="style"` header. A
page without an Alert gets neither. An asset is loaded once, however many
components ask for it.

A response the browser inserts only a part of — a Live Component re-render, a
Turbo Frame or Stream, a partial — gets the
[`X-SDC-Assets` header](live-and-turbo.md#the-x-sdc-assets-header) instead.

### Components rendered outside the page

The assets are those of every component rendered while the request is handled,
whatever the markup ends up in. A component rendered into an e-mail, a PDF or a
string a service keeps would add its stylesheet to the page the request responds
with. Render it within `AssetRegistry::isolate()`: what the components register
in the callback is dropped when it returns (or throws), the assets registered
before it are kept.

```php
use Tito10047\UX\Sdc\Service\AssetRegistry;

final class InvoicePdf
{
    public function __construct(private Environment $twig, private AssetRegistry $assetRegistry)
    {
    }

    public function render(Invoice $invoice): string
    {
        $html = $this->assetRegistry->isolate(
            fn (): string => $this->twig->render('invoice/pdf.html.twig', ['invoice' => $invoice]),
        );

        return $this->pdf->fromHtml($html);
    }
}
```

`isolate()` returns what the callback returns, and calls nest. It works the same
in a controller: `$assetRegistry->isolate(fn () => $this->renderView(…))`.

An e-mail of Symfony Mailer needs nothing: the bundle renders the body of a
`TemplatedEmail` within `isolate()` — whether it is sent within the request or by
a Messenger worker. A component that has to style an e-mail does it inline; its
`.css` is not linked from the message either.

## Declaring assets

### `#[AsSdcComponent]`

`#[AsSdcComponent]` is `#[AsTwigComponent]` with two extra arguments, for a
stylesheet and a script that do not follow the naming convention. They are loaded
in addition to the discovered files:

```php
#[AsSdcComponent(css: 'Alert/alert.theme.css', js: 'Alert/alert.legacy.js')]
final class Alert {}
```

### `#[Asset]`

`#[Asset]` adds any other stylesheet, script, font or image, from any
AssetMapper path or an absolute URL. It is repeatable and works on every
component class:

```php
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Tito10047\UX\Sdc\Attribute\Asset;

#[AsTwigComponent]
#[Asset('styles/reset.css', priority: 10)]
#[Asset('https://cdn.example.com/chart.umd.js', type: 'js', attributes: ['type' => false, 'defer' => true])]
final class Chart {}
```

| Argument | Meaning |
|----------|---------|
| `path` | AssetMapper logical path (`styles/reset.css`) or a URL. Required — `#[Asset]` without a path is ignored. |
| `type` | `css`, `js`, `font` or `image` (`Asset::CSS`, `Asset::JS`, `Asset::FONT`, `Asset::IMAGE`). When omitted, the extension of the path tells it: `.css`; `.js`, `.mjs`; `.woff2`, `.woff`, `.ttf`, `.otf`; `.avif`, `.webp`, `.png`, `.jpg`, `.jpeg`, `.gif`, `.svg` (the query string of a URL does not count). A path that tells none — `https://fonts.googleapis.com/css2?family=Inter`, a URL without an extension — has to declare it; an unknown type, or a type that cannot be told, fails the container build (or, with `metadata_cache: false`, the render) with the name of the component. |
| `priority` | Higher comes first in `<head>`. Default `0`. |
| `attributes` | Extra HTML attributes for the tag. `true` renders a bare attribute, `false` and `null` leave it out. They override the ones the bundle sets: `'type' => false` loads a classic script (see below), `'nonce' => false` leaves the [CSP nonce](#content-security-policy-nonces) out, `'data-turbo-track' => false` the [Turbo mark](live-and-turbo.md#turbo) of a stylesheet, `'crossorigin' => false` the `crossorigin` of a [font preload](#fonts-and-images). |

| `component` | Instead of a path: the class or the name of another component, whose assets are loaded with this one — see [Assets of components inserted later](#assets-of-components-inserted-later). It takes none of the other arguments. |

`#[Asset]` is for files that are *not* discovered. It does not switch discovery on
or off; `auto_discovery` does.

### Assets of components inserted later

A component that reaches the page without a response of its own — an item a
Turbo Stream over SSE or Mercure appends, a modal a Live action opens for the
first time, markup a `fetch()` inserts — gets no assets: the stream carries no
[`X-SDC-Assets` header](live-and-turbo.md#the-x-sdc-assets-header). The component
that is on the page can bring them, by naming the component with `component`:

```php
use Tito10047\UX\Sdc\Attribute\Asset;

#[AsSdcComponent]
#[Asset(component: FeedItem::class)]
#[Asset(component: 'Page:Leaderboard:Feed:Modal')] // by name, an anonymous component too
final class Feed {}
```

A page that renders the Feed then loads every asset of `FeedItem` as well: the
files next to it, its `#[AsSdcComponent]` and `#[Asset]` ones, with their types,
priorities and attributes, and those of the components it names in turn. Moving or
renaming `FeedItem` needs no change here, as a path would.

- The component is named by its class, or by its name as `<twig:…>` takes it; a
  name a class is registered under wins over an anonymous component of the same
  name.
- An asset is loaded once, whichever component asks for it, with the highest
  priority asked for.
- Components may name each other (a list and its item, a modal and its opener);
  each is followed once.
- Only assets come along: the component named is not rendered, and its template
  and Stimulus controller play no part. A controller of StimulusBundle is loaded by
  the `data-controller` that the inserted markup brings.
- A component no class or name stands for is reported by
  [`debug:sdc`](diagnostics.md) and, in debug, logged; the page renders without
  its assets.
- With `metadata_cache: true` the list is resolved when the container is built,
  with the rest of the metadata.

## Scripts are ES modules

AssetMapper serves JavaScript as ES modules, so every component script — discovered,
from `#[AsSdcComponent(js: …)]` or from `#[Asset]` — is loaded as one:

```html
<script src="/assets/Alert/Alert-3b1f2a4.js" type="module"></script>
```

A component script can therefore `import` what the application's import map
provides (`import { Controller } from '@hotwired/stimulus'`) and files next to it
(`import './format.js'`, see [Imports in a component script](#imports-in-a-component-script)).
Like every module, it runs once the page is parsed, in strict mode, with its own
scope: a top-level `var` or `function` is not a global.

The import map must come first. A browser that does not merge import maps ignores
one that comes after a module script, and then the bare imports of the whole
page fail — the application's own entrypoint included. Keep
`{{ render_component_assets() }}` after `{{ importmap('app') }}`; in debug the
bundle logs a warning when it is not.

A script that is not a module (a UMD build from a CDN, a file that relies on its
top-level variables being global) opts out with the `type` attribute:

```php
#[Asset('https://cdn.example.com/chart.umd.js', attributes: ['type' => false])]
```

`'type' => false` leaves the attribute out, which is a classic script; any other
value is used as it is. Do not reach for `nomodule` instead: browsers that support
modules do not run a `nomodule` script at all.

Stylesheets and classic scripts are announced early with a
`Link: <…>; rel="preload"` response header. Module scripts are not:
`rel="preload"; as="script"` would make the browser download them twice, and
`rel="modulepreload"` in a header starts loading modules before the import map
is parsed. The browser fetches a module as soon as it parses its tag.

### Imports in a component script

```js
// src_component/Card/Card.js
import { format } from './format.js';
```

AssetMapper does not rewrite a relative import to the versioned file: the browser
asks for `/assets/Card/format.js`, an unversioned URL that neither AssetMapper's
debug server nor `asset-map:compile` publishes, and only the import map maps it to
`/assets/Card/format-1a2b3c4.js`. AssetMapper adds such entries for the modules
it walks — those of `importmap.php` and what they import — so the bundle adds the
module script of every component to the import map, under its unversioned URL:

```json
{
    "imports": {
        "app": "/assets/app-9f8e7d6.js",
        "/assets/Card/Card.js": "/assets/Card/Card-3b1f2a4.js",
        "/assets/Card/format.js": "/assets/Card/format-1a2b3c4.js"
    }
}
```

AssetMapper then maps every file the component scripts import, relatively or
through other files, as it does for the application's own modules; nothing is
preloaded that the page does not load. A bare import (`'@hotwired/stimulus'`,
`'chart.js'`) still needs its entry in `importmap.php`
(`bin/console importmap:require chart.js`).

- The entries are the same on every page, those of the components a page does not
  render included: a component a [Live re-render or a Turbo Frame](live-and-turbo.md)
  inserts later needs them in the import map the page already has — a browser
  takes one import map (Firefox does not merge a second one) — and Turbo Drive
  sees no new import map on a visit (the import map of `symfony new --webapp` has
  `data-turbo-track="reload"`: a different one would reload the page).
- Only module scripts of the asset map get an entry: not a classic script
  (`'type' => false`), which cannot `import`, nor a URL.
- `importmap.php` is not changed: `importmap:require`, `remove` and `update` write
  it back without the component entries. An entry of `importmap.php` under the
  same name wins.
- The page needs `{{ importmap() }}`, as for any module. In production, run
  `asset-map:compile` after changing a component script, as for every asset:
  `public/assets/importmap.json` holds the import map then.

## Sass stylesheets

With [symfonycasts/sass-bundle](https://github.com/SymfonyCasts/sass-bundle) 0.10
or later installed, a component's stylesheet can be Sass: `Alert.scss` next to
`Alert.php` (or next to the template of an anonymous component) is loaded like an
`Alert.css`. Nothing to configure:

```bash
composer require symfonycasts/sass-bundle
```

The bundle then

- adds `<ux_components_dir>/**/*.scss` to `symfonycasts_sass.root_sass`, next to
  the application's own roots. An application that sets no `root_sass` keeps
  sass-bundle's default (`assets/styles/app.scss`) as well. One that lists the
  component directory already, in any form, keeps its own entry; that entry is
  redundant, so remove it — a different glob over the directory, such as
  `src_component/*/*.scss`, is not recognised as the same one;
- keeps the partials of `ux_components_dir` (`_*.scss`, the files `@use` pulls in)
  out of the asset map, so `asset-map:compile` does not publish them. The pattern
  also matches every `.scss` under a folder whose name starts with `_`;
- loads `Alert.scss` by its logical path. sass-bundle serves it, compiled, under a
  `.css` public path: the page gets `<link rel="stylesheet" href="/assets/Alert/Alert-3f2a….css">`.

The compiling is sass-bundle's own, as for `app.scss`: run `bin/console sass:build`
(`--watch` while developing). `asset-map:compile` runs it on deployment. A
component file Sass has not compiled yet fails the way an uncompiled `app.scss`
does: sass-bundle asks you to run `sass:build`.

```scss
// Alert/Alert.scss; Alert/_tokens.scss holds `$gap: 12px;`
@use 'tokens';

.alert {
    padding: tokens.$gap;
}
```

- `Alert.scss` wins over an `Alert.css` next to it; `debug:sdc` reports the `.css`
  as not loaded.
- Only the `.scss` files of `ux_components_dir` are compiled for components. One
  next to a component elsewhere is not loaded (`debug:sdc` says why); add it to
  `symfonycasts_sass.root_sass` yourself and declare it with
  `#[Asset('Alert.scss')]`. A path ending in `.scss` is a stylesheet.
- Without sass-bundle, or with `ux_sdc.sass: false`, a `.scss` next to a
  component is not loaded, and `debug:sdc` says what to install. The
  `Alert.css` next to it, if there is one, is loaded as usual.

This is the only supported way to use Sass in components. The bundle runs no Sass
compiler of its own.

## Fonts and images

A font or an image is not loaded by a tag of its own — the component's stylesheet
(`@font-face`, `background-image`) or template (`<img>`) uses it — so `#[Asset]`
only *preloads* it, and the browser fetches it before it gets to that use:

```php
#[AsSdcComponent]
#[Asset('Hero/Inter.woff2')]
#[Asset('Hero/hero.avif', attributes: ['fetchpriority' => 'high'])]
final class Hero {}
```

```html
<link rel="preload" href="/assets/Hero/Inter-5c1d0e2.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/Hero/hero-a01b2c3.avif" as="image" type="image/avif" fetchpriority="high">
```

and the same in the `Link` response header:

```
Link: </assets/Hero/Inter-5c1d0e2.woff2>; rel="preload"; as="font"; type="font/woff2"; crossorigin,</assets/Hero/hero-a01b2c3.avif>; rel="preload"; as="image"; type="image/avif"; fetchpriority="high"
```

The header lets the browser start before it parses the page; the tag is there
because a proxy, a CDN or an HTML cache may drop the header.

- `type` is the MIME type of the extension, so that a browser skips a format it
  does not support. A URL without an extension gets none; set it with
  `attributes: ['type' => 'font/woff2']`.
- A font gets `crossorigin`: browsers fetch fonts in CORS mode, same-origin ones
  included, and a preload made without it is not reused — the font would be
  downloaded twice. A font from another origin needs CORS headers there anyway.
- Preload only what the page uses right away: a browser warns about a preload
  left unused for a few seconds after the page loaded. For an image, a responsive
  `<img>` needs `imagesrcset`/`imagesizes` in `attributes` to match the
  candidate the browser will pick.
- A preload takes no nonce: `font-src` and `img-src` govern it.
- A [fragment](live-and-turbo.md#the-x-sdc-assets-header) does not list fonts and
  images: it inserts the stylesheet or markup that uses them as soon as it arrives,
  so a preload would come no earlier.

Within the CSS of the component, refer to the font relatively
(`src: url('./Inter.woff2')`): AssetMapper rewrites the URL to the same public path
the preload uses.

## Content Security Policy nonces

Under a policy with nonces (`script-src 'nonce-…'`), the injected tags need the
nonce of the response. Point `csp_nonce_provider` at a service that supplies it.
With [NelmioSecurityBundle](https://github.com/nelmio/NelmioSecurityBundle) and
its `csp` feature on, the bundle ships one:

```yaml
# config/packages/ux_sdc.yaml
ux_sdc:
    csp_nonce_provider: Tito10047\UX\Sdc\Csp\NelmioNonceProvider
```

```html
<link rel="stylesheet" href="/assets/Alert/Alert-9c2e1d0.css" nonce="Xr2Lq…" data-turbo-track="dynamic">
<script src="/assets/Alert/Alert-3b1f2a4.js" type="module" nonce="Xr2Lq…"></script>
```

Nelmio adds a nonce to the policy when it is asked for one, which is why this is
not automatic: once a nonce is in `script-src`, browsers ignore `'unsafe-inline'`,
and an application relying on it would have its inline scripts blocked on every
page that renders component JS. The bundle asks only for the nonces of the tags it
injects — no script nonce on a page without component scripts.

Pass the same nonce to the import map, which needs one too:
`{{ importmap('app', {nonce: csp_nonce('script')}) }}`.

For any other source of nonces, implement
`Tito10047\UX\Sdc\Csp\NonceProviderInterface` (`getScriptNonce(): ?string`,
`getStyleNonce(): ?string`) and give its service ID. It is called while the
response is sent, once per kind of tag; return the nonce the response's
`Content-Security-Policy` header allows, or `null` for none. A provider that keeps
the nonce in a property has to forget it between requests (`kernel.reset`), or a
long-running worker would reuse it.

The assets of a Live re-render or a Turbo fragment get the nonce of the page, see
[Live Components and Turbo](live-and-turbo.md).
