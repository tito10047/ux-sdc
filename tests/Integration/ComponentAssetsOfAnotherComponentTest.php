<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Tito10047\UX\Sdc\Runtime\SdcMetadataRegistry;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\Feed\Feed;

/**
 * A component loads the assets of the components it names with
 * #[Asset(component: …)], which arrive on the page later: `Feed:Feed`
 * (Fixtures/Component/Feed) names `Feed:FeedItem` by class and the anonymous
 * `Anonymous:Icon:Icon` by name, and renders neither.
 */
final class ComponentAssetsOfAnotherComponentTest extends FunctionalTestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function metadataCache(): iterable
    {
        yield 'metadata cache' => [true];
        yield 'no metadata cache' => [false];
    }

    #[DataProvider('metadataCache')]
    public function testThePageGetsTheAssetsOfTheComponentsNamed(bool $metadataCache): void
    {
        $client = self::createClient(['configs' => ['metadata_cache' => $metadataCache]]);
        $client->request('GET', '/page/feed.html.twig');

        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertStringContainsString('<ul id="feed"></ul>', $html);
        $this->assertStringNotContainsString('feed-item', $html, 'The items are not rendered.');

        preg_match_all('~<link rel="stylesheet" href="([^"]+)" data-turbo-track="dynamic">~', $html, $matches);
        $this->assertSame([$this->publicPath('Feed/FeedItem.css'), $this->publicPath('Anonymous/Icon/Icon.css')], $matches[1]);
    }

    public function testTheBuildResolvesThemIntoTheMetadataCache(): void
    {
        self::bootKernel(['configs' => ['metadata_cache' => true]]);

        $registry = self::getContainer()->get(SdcMetadataRegistry::class);
        $this->assertInstanceOf(SdcMetadataRegistry::class, $registry);

        $metadata = $registry->getComponentMetadata(Feed::class);
        $this->assertSame(['Feed/FeedItem.css', 'Anonymous/Icon/Icon.css'], array_column($metadata->assets, 'path'));
        $this->assertSame(['#[Asset(component)]', '#[Asset(component)]'], array_column($metadata->assets, 'source'));
        $this->assertSame([], $metadata->problems);
    }

    private function publicPath(string $logicalPath): string
    {
        $assetMapper = self::getContainer()->get(AssetMapperInterface::class);
        $this->assertInstanceOf(AssetMapperInterface::class, $assetMapper);

        $publicPath = $assetMapper->getAsset($logicalPath)?->publicPath;
        $this->assertNotNull($publicPath, \sprintf('"%s" is not in the asset map.', $logicalPath));

        return $publicPath;
    }
}
