<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\DependencyInjection;

use Symfony\Component\Filesystem\Path;

/**
 * Derives `component_namespace` from the PSR-4 autoloading of the project, when
 * the application does not set it: Composer already knows which namespace the
 * component directory holds.
 *
 * Only the `autoload` section of the project's composer.json is read — a
 * mapping of `autoload-dev` is not there once the application is installed
 * without its dev dependencies. The mapping that names the component directory
 * itself wins (`"App\\Component\\": "src_component/"`); without one, the
 * deepest mapping of a directory that contains it gives the namespace of the
 * subdirectory (`"App\\": "src/"` gives `App\Component\` for
 * `src/Component`). Several namespaces at that depth are ambiguous, and
 * nothing is derived.
 *
 * @internal
 */
final class ComposerComponentNamespace
{
    /**
     * @param string            $namespace  the derived namespace, with one trailing backslash, or null
     * @param list<string>      $candidates the namespaces found at the deepest level: more than one when the mapping is ambiguous
     * @param string            $file       the composer.json that was read, or would have been
     */
    private function __construct(
        public readonly ?string $namespace,
        public readonly array $candidates,
        public readonly string $file,
    ) {
    }

    /**
     * @param string $projectDir    the directory of the project's composer.json (`kernel.project_dir`)
     * @param string $componentsDir the component directory, absolute or relative to $projectDir
     */
    public static function find(string $projectDir, string $componentsDir): self
    {
        $file = $projectDir . '/composer.json';
        $mappings = self::readMappings($file);

        $componentsDir = self::normalize($componentsDir, $projectDir);

        $best = null;
        $candidates = [];
        foreach ($mappings as $prefix => $paths) {
            // The empty prefix is a fallback for every namespace, not a namespace.
            $prefix = trim($prefix, '\\');
            if ('' === $prefix) {
                continue;
            }

            foreach ($paths as $path) {
                $path = self::normalize($path, $projectDir);

                if ($path === $componentsDir) {
                    $relative = '';
                } elseif (str_starts_with($componentsDir, $path . '/')) {
                    $relative = substr($componentsDir, \strlen($path) + 1);
                } else {
                    continue;
                }

                $namespace = self::namespaceFor($prefix, $relative);
                if (null === $namespace) {
                    continue;
                }

                // The deeper the mapped directory, the closer to the component
                // directory: an exact mapping beats the one of a parent.
                $depth = \strlen($path);
                if (null === $best || $depth > $best) {
                    $best = $depth;
                    $candidates = [];
                }
                if ($depth === $best && !\in_array($namespace, $candidates, true)) {
                    $candidates[] = $namespace;
                }
            }
        }

        return new self(1 === \count($candidates) ? $candidates[0] : null, $candidates, $file);
    }

    /**
     * @return array<string, list<string>> namespace prefix => directories
     */
    private static function readMappings(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        $contents = @file_get_contents($file);
        if (false === $contents) {
            return [];
        }

        try {
            $composer = json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        $psr4 = \is_array($composer) && \is_array($composer['autoload'] ?? null) ? ($composer['autoload']['psr-4'] ?? null) : null;
        if (!\is_array($psr4)) {
            return [];
        }

        $mappings = [];
        foreach ($psr4 as $prefix => $paths) {
            $paths = \is_string($paths) ? [$paths] : (\is_array($paths) ? $paths : []);
            $mappings[(string) $prefix] = array_values(array_filter($paths, 'is_string'));
        }

        return $mappings;
    }

    /**
     * An absolute path with forward slashes, without a trailing slash, its
     * symlinks resolved when it exists.
     */
    private static function normalize(string $path, string $projectDir): string
    {
        $path = Path::makeAbsolute('' === $path ? '.' : $path, $projectDir);
        $real = realpath($path);

        return rtrim(Path::canonicalize(false !== $real ? $real : $path), '/');
    }

    private static function namespaceFor(string $prefix, string $relative): ?string
    {
        $namespace = $prefix;
        foreach ('' === $relative ? [] : explode('/', $relative) as $segment) {
            if (!preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $segment)) {
                return null;
            }
            $namespace .= '\\' . $segment;
        }

        return $namespace . '\\';
    }
}
