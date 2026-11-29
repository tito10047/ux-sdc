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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Context\RequestStackContext;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\AssetMapper\MapperAwareAssetPackage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Tito10047\UX\Sdc\Response\AssetResolver;
use Tito10047\UX\Sdc\Response\ResolvedAsset;
use Tito10047\UX\Sdc\Tests\TestLogger;

final class AssetResolverTest extends TestCase
{
    private TestLogger $logger;

    private AssetMapperInterface $assetMapper;

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
    }

    public function testLinksAMappedAssetByItsPublicPath(): void
    {
        $this->assertEquals(
            [
                new ResolvedAsset('/assets/Alert/Alert-1a2b3c.css', 'css', [], 'Alert/Alert.css'),
                new ResolvedAsset('/assets/Alert/Alert-4d5e6f.js', 'js', ['defer' => true], 'Alert/Alert.js'),
            ],
            $this->createResolver(true)->resolve([
                ['path' => 'Alert/Alert.css', 'type' => 'css', 'priority' => 0, 'attributes' => []],
                ['path' => 'Alert/Alert.js', 'type' => 'js', 'priority' => 0, 'attributes' => ['defer' => true]],
            ]),
        );
        $this->assertSame([], $this->logger->records);
    }

    /**
     * An asset added to the registry without a type (AssetRegistry::addAsset()
     * is public) gets the one its path tells; one of no known type is left
     * out — never loaded as a script.
     */
    public function testAnAssetWithoutATypeGetsTheOneItsPathTells(): void
    {
        $this->assertEquals(
            [
                new ResolvedAsset('/assets/Alert/Alert-1a2b3c.css', 'css', [], 'Alert/Alert.css'),
                new ResolvedAsset('https://cdn.example.com/x.js', 'js'),
                new ResolvedAsset('https://cdn.example.com/font.woff2', 'font'),
                new ResolvedAsset('https://cdn.example.com/hero.webp?v=2', 'image'),
                new ResolvedAsset('https://cdn.example.com/font', 'font'),
            ],
            $this->createResolver(true)->resolve([
                ['path' => 'Alert/Alert.css', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/x.js', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/font.woff2', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/hero.webp?v=2', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/font', 'type' => 'font', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/lib', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/movie.mp4', 'type' => '', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/movie.mp4', 'type' => 'video', 'priority' => 0, 'attributes' => []],
            ]),
        );
    }

    public function testLinksAnUnknownPathAsItIsAndWarnsInDebug(): void
    {
        $assets = [['path' => 'Alrt/Alert.css', 'type' => 'css', 'priority' => 0, 'attributes' => []]];

        $this->assertEquals([new ResolvedAsset('Alrt/Alert.css', 'css')], $this->createResolver(true)->resolve($assets));
        $this->assertCount(1, $this->logger->records);
        $this->assertSame(['path' => 'Alrt/Alert.css'], $this->logger->records[0]['context']);

        $this->logger->records = [];
        $this->createResolver(false)->resolve($assets);
        $this->assertSame([], $this->logger->records, 'Not outside debug.');
    }

    public function testDoesNotWarnAboutAUrl(): void
    {
        $this->createResolver(true)->resolve([
            ['path' => '/build/app.css', 'type' => 'css', 'priority' => 0, 'attributes' => []],
            ['path' => 'https://cdn.example.com/x.js', 'type' => 'js', 'priority' => 0, 'attributes' => []],
        ]);

        $this->assertSame([], $this->logger->records);
    }

    /**
     * An application served from a subdirectory: the front controller is
     * /public/index.php, so the asset is at /public/assets/…, the way asset()
     * and importmap() link it. A path that is not mapped stays as it is.
     */
    public function testPrefixesThePublicPathWithTheBasePathOfTheRequest(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://example.com/public/index.php/page', server: [
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
            'SCRIPT_NAME' => '/public/index.php',
            'PHP_SELF' => '/public/index.php/page',
        ]));
        $this->createResolver(false);
        $packages = new Packages(new MapperAwareAssetPackage(
            new PathPackage('/', new EmptyVersionStrategy(), new RequestStackContext($requestStack)),
            $this->assetMapper,
        ));
        $resolver = $this->createResolver(false, $packages);

        $this->assertEquals(
            [
                new ResolvedAsset('/public/assets/Alert/Alert-1a2b3c.css', 'css', [], 'Alert/Alert.css'),
                new ResolvedAsset('https://cdn.example.com/x.js', 'js'),
            ],
            $resolver->resolve([
                ['path' => 'Alert/Alert.css', 'type' => 'css', 'priority' => 0, 'attributes' => []],
                ['path' => 'https://cdn.example.com/x.js', 'type' => 'js', 'priority' => 0, 'attributes' => []],
            ]),
        );
    }

    /**
     * The asset map knows Alert/Alert.css and Alert/Alert.js.
     */
    private function createResolver(bool $debug, ?Packages $packages = null): AssetResolver
    {
        $this->assetMapper = $assetMapper = $this->createMock(AssetMapperInterface::class);
        $assetMapper->method('getPublicPath')->willReturnCallback(static fn (string $logicalPath): ?string => match ($logicalPath) {
            'Alert/Alert.css' => '/assets/Alert/Alert-1a2b3c.css',
            'Alert/Alert.js' => '/assets/Alert/Alert-4d5e6f.js',
            default => null,
        });

        return new AssetResolver($assetMapper, $this->logger, $debug, $packages);
    }
}
