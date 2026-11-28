<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Response;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\WebLink\GenericLinkProvider;
use Symfony\Component\WebLink\Link;
use Tito10047\UX\Sdc\Attribute\Asset;
use Tito10047\UX\Sdc\Csp\NonceProviderInterface;
use Tito10047\UX\Sdc\DataCollector\RequestTrace;

/**
 * Puts the tags of the assets into a page, where its placeholder is, and the
 * preload links of the stylesheets, classic scripts, fonts and images into the
 * `_links` request attribute, which WebLink turns into the `Link` header.
 *
 * A font or an image gets both: the `Link` header lets the browser start
 * early, but a proxy or a CDN may drop it, and an HTML cache stores the page
 * without it; the `<link rel="preload">` tag goes wherever the page goes.
 *
 * It also attaches the loader controller to the `<body>` of the page, which
 * adds the assets of the components that arrive later with a Live Component
 * re-render or a Turbo Frame/Stream. An attribute rather than a script: it
 * needs no CSP nonce, and `<body>` connects before the Live Components inside
 * it, on the first load as after each Turbo visit.
 *
 * @internal
 */
final class PageAssetInjector
{
    /**
     * @param non-empty-string  $placeholder
     * @param bool              $debug       an import map that comes after the tags is reported
     *                                       only in debug: it is a mistake in a template, and in
     *                                       production it would be logged on every request that
     *                                       renders the page
     * @param RequestTrace|null $trace       records an import map that comes after the tags, for
     *                                       the profiler; null without it
     * @param string|null       $loaderController the identifier of the loader controller to attach
     *                                            to `<body>`; null to leave that to the application
     *                                            (`ux_sdc.stimulus.attach_loader: false`, no StimulusBundle)
     */
    public function __construct(
        private readonly AssetTagRenderer $tagRenderer,
        private readonly string $placeholder = '<!-- __UX_TWIG_COMPONENT_ASSETS__ -->',
        private readonly ?NonceProviderInterface $nonceProvider = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $debug = false,
        private readonly ?RequestTrace $trace = null,
        private readonly ?string $loaderController = null,
    ) {
    }

    /**
     * @param string              $content the content of the response, which holds the placeholder
     * @param list<ResolvedAsset> $assets
     */
    public function inject(Request $request, Response $response, string $content, array $assets): void
    {
        $types = array_column($assets, 'type');

        // Asked for only when a tag of that kind is injected: a provider such as
        // NelmioSecurityBundle adds a nonce to the policy as soon as it hands it out.
        $styleNonce = \in_array(Asset::CSS, $types, true) ? $this->nonceProvider?->getStyleNonce() : null;
        $scriptNonce = \in_array(Asset::JS, $types, true) ? $this->nonceProvider?->getScriptNonce() : null;

        $html = '';
        $links = [];
        $modules = false;

        foreach ($assets as $asset) {
            if ($asset->isStylesheet()) {
                $html .= $this->tagRenderer->render($asset, $styleNonce) . "\n";
                $links[] = (new Link('preload', $asset->path))->withAttribute('as', 'style');

                continue;
            }

            if ($asset->isPreload()) {
                $html .= $this->tagRenderer->render($asset, null) . "\n";
                $links[] = $this->preloadLink($asset);

                continue;
            }

            $html .= $this->tagRenderer->render($asset, $scriptNonce) . "\n";

            // A module script gets no preload header; it is fetched as soon as its
            // tag is parsed. `rel="preload"; as="script"` would fetch it in the
            // wrong mode for a module, so the browser downloads it twice.
            // `rel="modulepreload"` in a header starts loading modules before the
            // page's import map is parsed, after which a browser that does not merge
            // import maps ignores it (whatwg/html#9274, Firefox bug 1774414);
            // `importmap()` does not send one either.
            if ($asset->isModule()) {
                $modules = true;
            } else {
                $links[] = (new Link('preload', $asset->path))->withAttribute('as', 'script');
            }
        }

        if ($modules) {
            $this->reportImportMapAfterModules($request, $content);
        }

        // The tags go where the first placeholder is. Any further placeholder (a
        // layout and a partial both calling render_component_assets()) is only
        // removed: injecting there too would load every stylesheet twice and run
        // every script twice.
        $parts = explode($this->placeholder, $content);
        $content = $this->attachLoader(array_shift($parts) . $html . implode('', $parts));

        $response->setContent($content);

        // A Content-Length set by the controller describes the content before the
        // injection; left alone, clients would truncate the page.
        if ($response->headers->has('Content-Length')) {
            $response->headers->set('Content-Length', (string) \strlen($content));
        }

        $this->addPreloadLinks($request, $links);
    }

    /**
     * Adds the loader controller to the `data-controller` of the `<body>` tag,
     * creating the attribute when there is none. A page that names the loader
     * anywhere already — `<body {{ stimulus_controller(sdc_loader_controller) }}>`,
     * or on `<html>` — is left as it is. A page without a `<body>` tag (the
     * HTML parser adds the element by itself) gets nothing: the application
     * attaches the loader itself.
     */
    private function attachLoader(string $content): string
    {
        if (null === $this->loaderController || str_contains($content, $this->loaderController)) {
            return $content;
        }

        // After </head>: a script in <head> may well contain "<body".
        $headEnd = stripos($content, '</head>');
        if (1 !== preg_match('/<body(?=[\s\/>])[^>]*>/i', $content, $match, \PREG_OFFSET_CAPTURE, false === $headEnd ? 0 : $headEnd)) {
            return $content;
        }

        [$tag, $offset] = $match[0];

        // The value of an existing data-controller, quoted or not; written back
        // double-quoted, with the loader after the controllers already there.
        if (1 === preg_match('/(\sdata-controller)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $tag, $attribute, \PREG_OFFSET_CAPTURE)) {
            $value = '';
            foreach ([2, 3, 4] as $group) {
                if (isset($attribute[$group]) && -1 !== $attribute[$group][1]) {
                    $value = $attribute[$group][0];
                }
            }

            $value = trim(str_replace('"', '&quot;', $value));
            $replacement = \sprintf('%s="%s"', $attribute[1][0], '' === $value ? $this->loaderController : $value.' '.$this->loaderController);
            $newTag = substr_replace($tag, $replacement, $attribute[0][1], \strlen($attribute[0][0]));
        } else {
            $newTag = substr_replace($tag, \sprintf(' data-controller="%s"', $this->loaderController), 5, 0);
        }

        return substr_replace($content, $newTag, $offset, \strlen($tag));
    }

    /**
     * The `Link` of a font or an image: the attributes of its tag, with the
     * convention of the tag — `true` a bare parameter, `false` and `null` none.
     */
    private function preloadLink(ResolvedAsset $asset): Link
    {
        $link = new Link('preload', $asset->path);

        foreach ($asset->tagAttributes(null) as $name => $value) {
            if (false !== $value && null !== $value) {
                $link = $link->withAttribute($name, true === $value ? true : (string) $value);
            }
        }

        return $link;
    }

    /**
     * @param list<Link> $links
     */
    private function addPreloadLinks(Request $request, array $links): void
    {
        if ([] === $links) {
            return;
        }

        // Read by WebLink's AddLinkHeaderListener, which turns it into the `Link` header.
        $linkProvider = $request->attributes->get('_links', new GenericLinkProvider());
        foreach ($links as $link) {
            $linkProvider = $linkProvider->withLink($link);
        }
        $request->attributes->set('_links', $linkProvider);
    }

    /**
     * An import map has to come before every module script of the document: a
     * browser that does not merge import maps ignores one parsed after it has
     * started loading modules, and every bare import of the page
     * (`import '@hotwired/stimulus'`) — those of the application's own entrypoint
     * included — then fails to resolve.
     *
     * The tags go where the first placeholder is, so an import map found further
     * down the page is reported. A page without an import map is not: its modules
     * may only use relative imports.
     */
    private function reportImportMapAfterModules(Request $request, string $content): void
    {
        if (!$this->debug || (null === $this->logger && null === $this->trace)) {
            return;
        }

        if (1 !== preg_match('/<script\b[^>]*\stype\s*=\s*["\']?importmap\b/i', $content, $match, \PREG_OFFSET_CAPTURE)) {
            return;
        }

        if ($match[0][1] < strpos($content, $this->placeholder)) {
            return;
        }

        $this->trace?->importMapAfterModules($request);

        $this->logger?->warning(
            'The page "{uri}" injects component scripts, which are ES modules, before its import map: an import map that comes after a module script is ignored by browsers that do not merge import maps, and the bare imports of the page then fail to resolve. Call {{ render_component_assets() }} after {{ importmap() }}.',
            ['uri' => $request->getRequestUri()]
        );
    }
}
