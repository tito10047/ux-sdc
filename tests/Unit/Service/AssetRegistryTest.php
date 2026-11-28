<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Tito10047\UX\Sdc\Service\AssetRegistry;

final class AssetRegistryTest extends TestCase
{
    public function testAddAndGetSortedAssets(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('style.css', 'css', 10);
        $registry->addAsset('script.js', 'js', 20);
        $registry->addAsset('low-priority.css', 'css', 5);

        $assets = $registry->getSortedAssets();

        $this->assertCount(3, $assets);
        $this->assertSame('script.js', $assets[0]['path']);
        $this->assertSame('style.css', $assets[1]['path']);
        $this->assertSame('low-priority.css', $assets[2]['path']);
    }

    public function testUniqueAssets(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('style.css', 'css', 10);
        $registry->addAsset('style.css', 'css', 20); // Higher priority

        $assets = $registry->getSortedAssets();

        $this->assertCount(1, $assets);
        $this->assertSame(20, $assets[0]['priority']);
    }

    public function testResetDropsAssetsOfThePreviousRequest(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('page-a.css', 'css');
        $registry->addAsset('page-a.js', 'js');

        $registry->reset();

        $registry->addAsset('page-b.css', 'css');

        $this->assertSame(['page-b.css'], array_column($registry->getSortedAssets(), 'path'));
    }

    public function testClearDropsAssetsOfThePreviousBatch(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('first.css', 'css', 10);

        $registry->clear();

        $registry->addAsset('second.css', 'css');

        $this->assertSame(['second.css'], array_column($registry->getSortedAssets(), 'path'));
    }

    public function testResetForgetsThePriorityOfAPreviousRequest(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('style.css', 'css', 50);

        $registry->reset();

        $registry->addAsset('style.css', 'css', 5);

        $this->assertSame(5, $registry->getSortedAssets()[0]['priority']);
    }

    public function testIsolateDropsTheAssetsRegisteredWithinIt(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('page.css', 'css', 1);

        $result = $registry->isolate(function () use ($registry): string {
            $registry->addAsset('email.css', 'css');
            // An asset of the page asked for again does not change it either.
            $registry->addAsset('page.css', 'css', 50);

            $this->assertSame(['page.css', 'email.css'], array_column($registry->getSortedAssets(), 'path'), 'Within, only what was registered within.');

            return '<html>email</html>';
        });

        $this->assertSame('<html>email</html>', $result);
        $this->assertSame([['path' => 'page.css', 'type' => 'css', 'priority' => 1, 'attributes' => []]], $registry->getSortedAssets());

        $registry->addAsset('after.css', 'css');
        $this->assertSame(['page.css', 'after.css'], array_column($registry->getSortedAssets(), 'path'));
    }

    public function testIsolateNests(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('page.css', 'css');

        $registry->isolate(function () use ($registry): void {
            $registry->addAsset('outer.css', 'css');

            $registry->isolate(fn () => $registry->addAsset('inner.css', 'css'));

            $this->assertSame(['outer.css'], array_column($registry->getSortedAssets(), 'path'));
        });

        $this->assertSame(['page.css'], array_column($registry->getSortedAssets(), 'path'));
    }

    public function testIsolateRestoresTheAssetsWhenTheCallbackThrows(): void
    {
        $registry = new AssetRegistry();
        $registry->addAsset('page.css', 'css');

        try {
            $registry->isolate(function () use ($registry): void {
                $registry->addAsset('email.css', 'css');

                throw new \RuntimeException('The e-mail failed.');
            });
            $this->fail('The exception was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The e-mail failed.', $e->getMessage());
        }

        $this->assertSame(['page.css'], array_column($registry->getSortedAssets(), 'path'));
    }
}
