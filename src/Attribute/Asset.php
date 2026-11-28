<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Attribute;

use Attribute;
use InvalidArgumentException;
use Tito10047\UX\Sdc\Service\AssetType;

/**
 * An asset loaded with the component, other than the files discovered next to
 * its class.
 *
 * The type says how the page loads it:
 *
 *  - `css` (self::CSS) — a stylesheet, `<link rel="stylesheet">`;
 *  - `js` (self::JS) — a script, `<script type="module">`;
 *  - `font` (self::FONT) and `image` (self::IMAGE) — only preloaded,
 *    `<link rel="preload" as="font|image">` and the same `Link` header: the
 *    component's stylesheet or template is what uses the file, the preload
 *    makes the browser fetch it before it finds that out.
 *
 * Left out, the type is the one the extension of the path tells (`.css`;
 * `.js`, `.mjs`; `.woff2`, `.woff`, `.ttf`, `.otf`; `.avif`, `.webp`, `.png`,
 * `.jpg`, `.jpeg`, `.gif`, `.svg`). A path that tells none — a URL without an
 * extension, any other file — has to declare it: nothing is loaded as a type
 * guessed wrong.
 *
 * With `component` instead of a path, it loads every asset of another
 * component with this one — the files next to it, its #[AsSdcComponent] and
 * #[Asset] ones, and those of the components it names the same way — for a
 * component this one inserts later, through a Turbo Stream over SSE, a modal
 * opened for the first time, a `fetch()`, where the response that brings it
 * cannot bring its assets:
 *
 *     #[Asset(component: FeedItem::class)]
 *     #[Asset(component: 'Page:Leaderboard:Feed:FeedItem')]
 *
 * The component is named by its class or by its name, as `<twig:…>` takes it
 * (the name of an anonymous component included). A component no class or
 * name stands for is a problem `debug:sdc` reports, and its assets are not
 * loaded.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Asset
{
    public const CSS = 'css';
    public const JS = 'js';
    public const FONT = 'font';
    public const IMAGE = 'image';

    /**
     * One of the type constants; null only without a path.
     */
    public readonly ?string $type;

    /**
     * @param string|null          $path       an AssetMapper logical path or a URL; an attribute without
     *                                         one, or a component, is ignored
     * @param string|null          $type       one of the type constants; null to take the one the extension
     *                                         of the path tells
     * @param array<string, mixed> $attributes attributes of the tag, overriding those the bundle sets
     * @param string|null          $component  the class or the name of a component whose assets are loaded
     *                                         with this one, as it declares them; instead of a path
     *
     * @throws InvalidArgumentException when the path is empty, the type is none of the type
     *                                  constants, or no type is given and the path tells none;
     *                                  when the component is empty, or is given with a path, a
     *                                  type, a priority or attributes
     */
    public function __construct(
        public readonly ?string $path = null,
        ?string $type = null,
        public readonly int $priority = 0,
        public readonly array $attributes = [],
        public readonly ?string $component = null,
    ) {
        if (null !== $component) {
            if ('' === trim($component)) {
                throw new InvalidArgumentException('The component of an #[Asset] is empty.');
            }

            // The assets of the component are loaded as it declares them.
            if (null !== $path || null !== $type || 0 !== $priority || [] !== $attributes) {
                throw new InvalidArgumentException(\sprintf('An #[Asset] naming the component "%s" takes no path, type, priority or attributes: the assets of that component are loaded as it declares them.', $component));
            }

            $this->type = null;

            return;
        }

        if (null !== $path && '' === trim($path)) {
            throw new InvalidArgumentException('The path of an #[Asset] is empty.');
        }

        if (null !== $type && !\in_array($type, AssetType::ALL, true)) {
            throw new InvalidArgumentException(\sprintf('The type "%s" of the asset "%s" is not one of "%s".', $type, $path, implode('", "', AssetType::ALL)));
        }

        if (null === $type && null !== $path) {
            $type = AssetType::fromPath($path)
                ?? throw new InvalidArgumentException(\sprintf('The type of the asset "%s" cannot be told from its path. Declare it: #[Asset(type: …)] with one of "%s".', $path, implode('", "', AssetType::ALL)));
        }

        $this->type = $type;
    }
}
