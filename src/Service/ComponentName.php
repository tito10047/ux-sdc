<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Service;

/**
 * The name a component of the component directory goes by: its path, the
 * segments joined with `:`, without the last segment when it repeats the one
 * before it. A component lives in a directory named after it, so its name
 * does not say it twice:
 *
 *  - the class `App\Component\UI\Alert\Alert` is `UI:Alert`;
 *  - the anonymous component `UI/Badge/Badge.html.twig` is `UI:Badge`;
 *  - `App\Component\Forum\Scheduler\ForumBox`, a class of a directory it
 *    shares, keeps every segment: `Forum:Scheduler:ForumBox`.
 *
 * The segments are compared as they are written, case included, as the
 * directory and the file name are.
 *
 * Only the component name follows this rule. The files keep the name of the
 * class (`UI/Alert/Alert.html.twig`, `Alert.css`), and so does the Stimulus
 * controller, which StimulusBundle names after the path of its file
 * (`UI--Alert--Alert`, see StimulusControllerNameResolver).
 *
 * @internal
 */
final class ComponentName
{
    public const SEPARATOR = ':';

    /**
     * @param list<string> $segments the path of the component in the component directory: its directories, then its class or file name
     */
    public static function fromSegments(array $segments): string
    {
        if (self::endsWithRepeatedSegment($segments)) {
            array_pop($segments);
        }

        return implode(self::SEPARATOR, $segments);
    }

    /**
     * Whether the last segment repeats the one before it: `UI`, `Alert`, `Alert`.
     *
     * @param list<string> $segments
     */
    public static function endsWithRepeatedSegment(array $segments): bool
    {
        $count = \count($segments);

        return $count >= 2 && $segments[$count - 1] === $segments[$count - 2];
    }
}
