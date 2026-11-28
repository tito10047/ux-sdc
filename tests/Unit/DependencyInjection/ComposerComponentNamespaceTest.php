<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\UX\Sdc\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\UX\Sdc\DependencyInjection\ComposerComponentNamespace;

/**
 * `component_namespace` derived from the PSR-4 autoloading of composer.json.
 */
final class ComposerComponentNamespaceTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ux_sdc_composer_' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir([$this->projectDir . '/src_component', $this->projectDir . '/src/Component']);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    /**
     * @param array<string, mixed> $composer
     */
    #[DataProvider('mappings')]
    public function testDerivesTheNamespace(array $composer, string $componentsDir, ?string $expected): void
    {
        file_put_contents($this->projectDir . '/composer.json', json_encode($composer, \JSON_THROW_ON_ERROR));

        $found = ComposerComponentNamespace::find($this->projectDir, str_replace('__PROJECT__', $this->projectDir, $componentsDir));

        $this->assertSame($expected, $found->namespace);
        $this->assertSame($this->projectDir . '/composer.json', $found->file);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string|null}>
     */
    public static function mappings(): iterable
    {
        $app = ['App\\' => 'src/'];

        yield 'the mapping of the directory' => [['autoload' => ['psr-4' => $app + ['App\\Component\\' => 'src_component/']]], 'src_component', 'App\\Component\\'];
        yield 'without a trailing slash or backslash' => [['autoload' => ['psr-4' => ['App\\Component' => 'src_component']]], 'src_component', 'App\\Component\\'];
        yield 'with "./"' => [['autoload' => ['psr-4' => ['App\\Component\\' => './src_component/']]], 'src_component/', 'App\\Component\\'];
        yield 'an absolute components directory' => [['autoload' => ['psr-4' => ['App\\Component\\' => 'src_component/']]], '__PROJECT__/src_component', 'App\\Component\\'];
        yield 'one of several paths' => [['autoload' => ['psr-4' => ['App\\Component\\' => ['lib/', 'src_component/']]]], 'src_component', 'App\\Component\\'];
        yield 'a directory that does not exist yet' => [['autoload' => ['psr-4' => ['App\\Ui\\' => 'ui/']]], 'ui', 'App\\Ui\\'];
        yield 'inside a mapped directory' => [['autoload' => ['psr-4' => $app]], 'src/Component', 'App\\Component\\'];
        yield 'the deepest mapping wins' => [['autoload' => ['psr-4' => $app + ['Ui\\' => 'src/Component/']]], 'src/Component', 'Ui\\'];
        yield 'two namespaces for the directory' => [['autoload' => ['psr-4' => ['A\\' => 'src_component/', 'B\\' => 'src_component/']]], 'src_component', null];
        yield 'not mapped' => [['autoload' => ['psr-4' => $app]], 'src_component', null];
        yield 'only in autoload-dev' => [['autoload-dev' => ['psr-4' => ['App\\Component\\' => 'src_component/']]], 'src_component', null];
        yield 'the empty fallback prefix' => [['autoload' => ['psr-4' => ['' => 'src_component/']]], 'src_component', null];
        yield 'a directory name that is no namespace' => [['autoload' => ['psr-4' => ['App\\' => '']]], 'ui-kit', null];
        yield 'the project directory itself' => [['autoload' => ['psr-4' => ['App\\' => '']]], 'src_component', 'App\\src_component\\'];
        yield 'no psr-4' => [['autoload' => ['classmap' => ['src_component/']]], 'src_component', null];
    }

    public function testReportsTheNamespacesOfAnAmbiguousMapping(): void
    {
        file_put_contents($this->projectDir . '/composer.json', json_encode(['autoload' => ['psr-4' => ['A\\' => 'src_component/', 'B\\' => 'src_component']]], \JSON_THROW_ON_ERROR));

        $this->assertSame(['A\\', 'B\\'], ComposerComponentNamespace::find($this->projectDir, 'src_component')->candidates);
    }

    public function testWithoutComposerJson(): void
    {
        $this->assertNull(ComposerComponentNamespace::find($this->projectDir, 'src_component')->namespace);
    }

    public function testWithAnInvalidComposerJson(): void
    {
        file_put_contents($this->projectDir . '/composer.json', '{"autoload": ');

        $this->assertNull(ComposerComponentNamespace::find($this->projectDir, 'src_component')->namespace);
    }
}
