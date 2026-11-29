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
use Symfony\Component\Asset\Packages;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Tito10047\UX\Sdc\Service\AssetPath;
use Tito10047\UX\Sdc\Service\AssetRegistry;
use Tito10047\UX\Sdc\Service\AssetType;

/**
 * Turns the assets collected for a response into the ones it links to, with
 * their public paths.
 *
 * @phpstan-import-type SdcAsset from AssetRegistry
 *
 * @internal
 */
final class AssetResolver
{
    /**
     * @param bool $debug an asset path the asset map does not know is reported only in
     *                    debug: it is a mistake in an attribute, and in production it
     *                    would be logged on every request that renders the component
     * @param Packages|null $packages the asset packages `asset()` and `importmap()` link
     *                                through: they prefix the public path with the base
     *                                path of the request, so an application served from a
     *                                subdirectory (`/public/index.php/…`) gets
     *                                `/public/assets/…`, not an `/assets/…` that does not exist
     */
    public function __construct(
        private readonly AssetMapperInterface $assetMapper,
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $debug = false,
        private readonly ?Packages $packages = null,
    ) {
    }

    /**
     * The assets with their public paths, in the order given. An asset
     * registered without a type gets the one its path tells; one of no known
     * type is left out.
     *
     * @param list<SdcAsset> $assets as AssetRegistry::getSortedAssets() returns them
     *
     * @return list<ResolvedAsset>
     */
    public function resolve(array $assets): array
    {
        $resolved = [];

        foreach ($assets as $asset) {
            // getPublicPath() reads the manifest written by asset-map:compile,
            // and finds the asset in the asset map only when there is none (or
            // it does not list the path): the compiled asset is not needed.
            $publicPath = $this->assetMapper->getPublicPath($asset['path']);
            $path = null === $publicPath ? $this->passThrough($asset['path']) : $this->url($asset['path'], $publicPath);

            $type = '' === $asset['type'] ? AssetType::fromPath($path) : $asset['type'];

            if (\in_array($type, AssetType::ALL, true)) {
                $resolved[] = new ResolvedAsset($path, $type, $asset['attributes'], $asset['path']);
            }
        }

        return $resolved;
    }

    /**
     * The URL of a mapped asset, the one `asset()` writes for its logical
     * path: the default package of an application with AssetMapper maps the
     * logical path to the public one and prefixes it with the base path of the
     * request. Without the asset packages, the public path as it is.
     */
    private function url(string $logicalPath, string $publicPath): string
    {
        return null === $this->packages ? $publicPath : $this->packages->getUrl($logicalPath);
    }

    /**
     * A path the asset map does not know is linked as it is. That is what a
     * URL is for; anything else was meant as a logical path — a typo in
     * #[Asset], or a file AssetMapper does not serve — and will not load.
     */
    private function passThrough(string $path): string
    {
        if ($this->debug && !AssetPath::isUrl($path)) {
            $this->logger?->warning(
                'The component asset "{path}" is not in the asset map, so it is linked as it is and will most likely not load. Reference it by its AssetMapper logical path (see "bin/console debug:asset-map" and "bin/console debug:sdc"), or by a URL.',
                ['path' => $path]
            );
        }

        return $path;
    }
}
