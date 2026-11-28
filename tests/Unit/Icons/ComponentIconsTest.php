<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\Icons;

use PHPUnit\Framework\TestCase;
use Tito10047\UX\Sdc\Icons\ComponentIcons;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\IconBorrower\IconBorrower;
use Tito10047\UX\Sdc\Tests\Integration\Fixtures\Component\IconDemo\CardWithIcon;

class ComponentIconsTest extends TestCase
{
    private const COMPONENTS_DIR = __DIR__ . '/../../Integration/Fixtures/Component';

    public function testNameOfAComponentClass(): void
    {
        $icons = new ComponentIcons(self::COMPONENTS_DIR);

        $this->assertSame('sdc:icon-demo:arrow', $icons->name(CardWithIcon::class, 'arrow'));
        // the name does not depend on the file being there
        $this->assertSame('sdc:icon-demo:star', $icons->name(CardWithIcon::class, 'star'));
        $this->assertSame('sdc:icon-borrower:arrow', $icons->name(new IconBorrower(), 'arrow'));
    }

    public function testPrefixedAliasedAndInvalidNamesAreReturnedUnchanged(): void
    {
        $icons = new ComponentIcons(self::COMPONENTS_DIR, ['go']);

        $this->assertSame('mdi:home', $icons->name(CardWithIcon::class, 'mdi:home'));
        $this->assertSame('go', $icons->name(CardWithIcon::class, 'go'));
        $this->assertSame('Arrow', $icons->name(CardWithIcon::class, 'Arrow'));
    }

    public function testClassOutsideTheComponentsDirectoryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(self::class);

        (new ComponentIcons(self::COMPONENTS_DIR))->name(self::class, 'arrow');
    }

    public function testUnknownClassIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ComponentIcons(self::COMPONENTS_DIR))->name('App\\DoesNotExist', 'arrow');
    }

    public function testInComponent(): void
    {
        $icons = new ComponentIcons(self::COMPONENTS_DIR, ['go']);

        $this->assertSame('sdc:alert:arrow', $icons->inComponent('arrow', 'sdc:alert'));
        $this->assertSame('mdi:home', $icons->inComponent('mdi:home', 'sdc:alert'));
        $this->assertSame('go', $icons->inComponent('go', 'sdc:alert'));
        $this->assertSame('arrow', $icons->inComponent('arrow'));
    }
}
