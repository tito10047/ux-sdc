<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Response;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\WebLink\GenericLinkProvider;
use Symfony\Component\WebLink\Link;
use Tito10047\UX\Sdc\Csp\NonceProviderInterface;
use Tito10047\UX\Sdc\DataCollector\RequestTrace;
use Tito10047\UX\Sdc\Response\AssetTagRenderer;
use Tito10047\UX\Sdc\Response\PageAssetInjector;
use Tito10047\UX\Sdc\Response\ResolvedAsset;
use Tito10047\UX\Sdc\Tests\TestLogger;

final class PageAssetInjectorTest extends TestCase
{
    private const PAGE = '<html><head>[[ASSETS]]</head><body>[[ASSETS]]</body></html>';

    public function testInjectsTheTagsAtTheFirstPlaceholderAndRemovesTheOthers(): void
    {
        $response = new Response(self::PAGE);

        $this->createInjector()->inject(new Request(), $response, self::PAGE, [
            new ResolvedAsset('/a.css', 'css'),
            new ResolvedAsset('/a.js', 'js'),
        ]);

        $this->assertSame(
            '<html><head><link rel="stylesheet" href="/a.css" data-turbo-track="dynamic">' . "\n" . '<script src="/a.js" type="module"></script>' . "\n" . '</head><body></body></html>',
            $response->getContent(),
        );
    }

    public function testPreloadsStylesheetsAndClassicScriptsOnly(): void
    {
        $request = new Request();
        $request->attributes->set('_links', (new GenericLinkProvider())->withLink(new Link('preload', '/app.css')));

        $this->createInjector()->inject($request, new Response(self::PAGE), self::PAGE, [
            new ResolvedAsset('/a.css', 'css'),
            new ResolvedAsset('/a.js', 'js'),
            new ResolvedAsset('/legacy.js', 'js', ['type' => false]),
        ]);

        $links = $request->attributes->get('_links');
        $this->assertInstanceOf(GenericLinkProvider::class, $links);
        $this->assertSame(
            ['/app.css' => null, '/a.css' => 'style', '/legacy.js' => 'script'],
            array_combine(
                array_map(static fn (Link $link): string => $link->getHref(), $links->getLinks()),
                array_map(static fn (Link $link): ?string => $link->getAttributes()['as'] ?? null, $links->getLinks()),
            ),
            'The links already there are kept.',
        );
    }

    /**
     * A font or an image gets a preload tag and the same `Link`: the header
     * may be dropped on the way (a proxy, an HTML cache), the tag may not.
     */
    public function testPreloadsFontsAndImagesWithATagAndALink(): void
    {
        $request = new Request();
        $response = new Response(self::PAGE);

        $this->createInjector()->inject($request, $response, self::PAGE, [
            new ResolvedAsset('/inter.woff2', 'font'),
            new ResolvedAsset('/hero.avif', 'image', ['fetchpriority' => 'high', 'imagesizes' => false]),
            new ResolvedAsset('/a.css', 'css'),
        ]);

        $this->assertSame(
            '<html><head>'
            . '<link rel="preload" href="/inter.woff2" as="font" type="font/woff2" crossorigin>' . "\n"
            . '<link rel="preload" href="/hero.avif" as="image" type="image/avif" fetchpriority="high">' . "\n"
            . '<link rel="stylesheet" href="/a.css" data-turbo-track="dynamic">' . "\n"
            . '</head><body></body></html>',
            $response->getContent(),
        );

        $links = $request->attributes->get('_links');
        $this->assertInstanceOf(GenericLinkProvider::class, $links);
        $this->assertSame(
            [
                ['/inter.woff2', ['as' => 'font', 'type' => 'font/woff2', 'crossorigin' => true]],
                ['/hero.avif', ['as' => 'image', 'type' => 'image/avif', 'fetchpriority' => 'high']],
                ['/a.css', ['as' => 'style']],
            ],
            array_map(static fn (Link $link): array => [$link->getHref(), $link->getAttributes()], $links->getLinks()),
        );
    }

    /**
     * Neither the policy nor the provider has a say in a preload: `font-src`
     * and `img-src` govern it.
     */
    public function testAsksForNoNonceForAPreload(): void
    {
        $nonceProvider = $this->createMock(NonceProviderInterface::class);
        $nonceProvider->expects($this->never())->method('getStyleNonce');
        $nonceProvider->expects($this->never())->method('getScriptNonce');
        $response = new Response(self::PAGE);

        $this->createInjector($nonceProvider)->inject(new Request(), $response, self::PAGE, [new ResolvedAsset('/inter.woff2', 'font')]);

        $this->assertStringNotContainsString('nonce', (string) $response->getContent());
    }

    public function testSetsNoLinksWithoutAssets(): void
    {
        $request = new Request();
        $response = new Response(self::PAGE);

        $this->createInjector()->inject($request, $response, self::PAGE, []);

        $this->assertSame('<html><head></head><body></body></html>', $response->getContent());
        $this->assertFalse($request->attributes->has('_links'));
    }

    public function testUpdatesAContentLengthSetBeforeTheInjection(): void
    {
        $response = new Response(self::PAGE, 200, ['Content-Length' => (string) \strlen(self::PAGE)]);

        $this->createInjector()->inject(new Request(), $response, self::PAGE, [new ResolvedAsset('/a.css', 'css')]);

        $this->assertSame((string) \strlen((string) $response->getContent()), $response->headers->get('Content-Length'));
    }

    public function testAsksOnlyForTheNoncesOfTheTagsInjected(): void
    {
        $nonceProvider = $this->createMock(NonceProviderInterface::class);
        $nonceProvider->expects($this->once())->method('getStyleNonce')->willReturn('style-n0nce');
        $nonceProvider->expects($this->never())->method('getScriptNonce');
        $response = new Response(self::PAGE);

        $this->createInjector($nonceProvider)->inject(new Request(), $response, self::PAGE, [
            new ResolvedAsset('/a.css', 'css'),
            new ResolvedAsset('/b.css', 'css'),
        ]);

        $this->assertStringContainsString('<link rel="stylesheet" href="/b.css" nonce="style-n0nce" data-turbo-track="dynamic">', (string) $response->getContent());
    }

    public function testWarnsInDebugWhenTheImportMapComesAfterModuleScripts(): void
    {
        $page = '<head>[[ASSETS]]<script type="importmap">{}</script></head>';
        $logger = new TestLogger();

        $this->createInjector(null, $logger)->inject(Request::create('/cart'), new Response($page), $page, [new ResolvedAsset('/a.js', 'js')]);

        $this->assertCount(1, $logger->records);
        $this->assertSame(['uri' => '/cart'], $logger->records[0]['context']);

        $logger->records = [];
        $this->createInjector(null, $logger)->inject(new Request(), new Response($page), $page, [new ResolvedAsset('/a.js', 'js', ['type' => false])]);
        $this->assertSame([], $logger->records, 'A classic script does not need the import map.');
    }

    /**
     * The profiler gets the problem with or without a logger, and only for the request it concerns.
     */
    public function testRecordsTheImportMapAfterModuleScriptsInTheTrace(): void
    {
        $page = '<head>[[ASSETS]]<script type="importmap">{}</script></head>';
        $trace = new RequestTrace();
        $request = new Request();
        $other = new Request();

        $injector = new PageAssetInjector(new AssetTagRenderer(), '[[ASSETS]]', debug: true, trace: $trace);
        $injector->inject($request, new Response($page), $page, [new ResolvedAsset('/a.js', 'js')]);

        $this->assertTrue($trace->hasImportMapAfterModules($request));
        $this->assertFalse($trace->hasImportMapAfterModules($other));

        $injector->inject($other, new Response($page), $page, [new ResolvedAsset('/a.js', 'js', ['type' => false])]);
        $this->assertFalse($trace->hasImportMapAfterModules($other), 'A classic script does not need the import map.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBodyTags(): iterable
    {
        yield 'no attribute' => ['<body>', '<body data-controller="loader">'];
        yield 'other attributes' => ['<BODY class="page">', '<BODY data-controller="loader" class="page">'];
        yield 'a controller of the application' => ['<body class="page" data-controller="app">', '<body class="page" data-controller="app loader">'];
        yield 'several controllers, single quotes' => ["<body data-controller='app  theme '>", '<body data-controller="app  theme loader">'];
        yield 'unquoted' => ['<body data-controller=app id=x>', '<body data-controller="app loader" id=x>'];
        yield 'empty' => ['<body data-controller="">', '<body data-controller="loader">'];
        yield 'a double quote in a single-quoted value' => ["<body data-controller='a\"b'>", '<body data-controller="a&quot;b loader">'];
        yield 'a line break before the attributes' => ["<body\n    class=\"page\">", "<body data-controller=\"loader\"\n    class=\"page\">"];
    }

    #[DataProvider('provideBodyTags')]
    public function testAttachesTheLoaderToTheBody(string $body, string $expected): void
    {
        $page = '<html><head>[[ASSETS]]</head>' . $body . '</body></html>';
        $response = new Response($page);

        $this->createInjector(loaderController: 'loader')->inject(new Request(), $response, $page, []);

        $this->assertSame('<html><head></head>' . $expected . '</body></html>', $response->getContent());
    }

    /**
     * Attached by hand already — on <body> or anywhere else — it is not
     * attached again. A <body> inside a script of <head> is not the page's.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function providePagesKeptAsTheyAre(): iterable
    {
        yield 'attached by hand to <body>' => ['<html><head>[[ASSETS]]</head><body data-controller="app loader">', '<html><head></head><body data-controller="app loader">'];
        yield 'attached by hand to <html>' => ['<html data-controller="loader"><head>[[ASSETS]]</head><body>', '<html data-controller="loader"><head></head><body>'];
        yield 'no <body> tag' => ['<html><head>[[ASSETS]]</head><p>Hi</p>', '<html><head></head><p>Hi</p>'];
        yield 'not a <body> tag' => ['<html><head>[[ASSETS]]</head><bodyguard>', '<html><head></head><bodyguard>'];
    }

    #[DataProvider('providePagesKeptAsTheyAre')]
    public function testLeavesThePageAsItIs(string $page, string $expected): void
    {
        $response = new Response($page);

        $this->createInjector(loaderController: 'loader')->inject(new Request(), $response, $page, []);

        $this->assertSame($expected, $response->getContent());
    }

    public function testLooksForTheBodyAfterTheHead(): void
    {
        $page = '<html><head><script>el.innerHTML = "<body>";</script>[[ASSETS]]</head><body></body></html>';
        $response = new Response($page);

        $this->createInjector(loaderController: 'loader')->inject(new Request(), $response, $page, []);

        $this->assertSame('<html><head><script>el.innerHTML = "<body>";</script></head><body data-controller="loader"></body></html>', $response->getContent());
    }

    public function testDoesNotAttachTheLoaderWithoutIt(): void
    {
        $response = new Response(self::PAGE);

        $this->createInjector()->inject(new Request(), $response, self::PAGE, []);

        $this->assertSame('<html><head></head><body></body></html>', $response->getContent());
    }

    private function createInjector(?NonceProviderInterface $nonceProvider = null, ?TestLogger $logger = null, ?string $loaderController = null): PageAssetInjector
    {
        return new PageAssetInjector(new AssetTagRenderer(), '[[ASSETS]]', $nonceProvider, $logger, true, loaderController: $loaderController);
    }
}
