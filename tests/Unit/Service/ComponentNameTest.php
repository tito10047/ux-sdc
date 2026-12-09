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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tito10047\UX\Sdc\Service\ComponentName;

final class ComponentNameTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function paths(): iterable
    {
        yield 'class named like its directory' => [['UI', 'IBoxTable', 'IBoxTable'], 'UI:IBoxTable'];
        yield 'at the top of the component directory' => [['Alert', 'Alert'], 'Alert'];
        yield 'class of a shared directory' => [['Forum', 'Scheduler', 'ForumBox'], 'Forum:Scheduler:ForumBox'];
        yield 'class named unlike its directory' => [['Admin', 'MyTask', 'TaskFilter'], 'Admin:MyTask:TaskFilter'];
        yield 'class in the namespace root' => [['Foo'], 'Foo'];
        yield 'only the last segment' => [['Alert', 'Alert', 'Alert'], 'Alert:Alert'];
        yield 'not an earlier one' => [['UI', 'UI', 'Button'], 'UI:UI:Button'];
        yield 'the case counts' => [['Alert', 'alert'], 'Alert:alert'];
    }

    /**
     * @param list<string> $segments
     */
    #[DataProvider('paths')]
    public function testDropsARepeatedLastSegment(array $segments, string $expected): void
    {
        $this->assertSame($expected, ComponentName::fromSegments($segments));
    }
}
