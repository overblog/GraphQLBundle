<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\CacheWarmer;

use Overblog\GraphQLBundle\CacheWarmer\CompileCacheWarmer;
use Overblog\GraphQLBundle\Event\SchemaCompiledEvent;
use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use Overblog\GraphQLBundle\Generator\Converter\ExpressionConverter;
use Overblog\GraphQLBundle\Generator\TypeBuilder;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypeGeneratorOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

final class CompileCacheWarmerTest extends TestCase
{
    private string $cacheDir;
    private int $compilations = 0;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/ogb-cache-warmer-'.bin2hex(random_bytes(6));
        $this->compilations = 0;
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
    }

    public function testTypesAreCompiledOncePerDirectory(): void
    {
        $generator = $this->createGenerator();
        $warmer = new CompileCacheWarmer($generator);
        $definitions = $this->cacheDir.'/overblog/graphql-bundle/__definitions__';

        // what `cache:warmup` does on an empty cache: kernel boot, then the command
        $warmer->warmUp($this->cacheDir);
        $this->assertFileExists($definitions.'/FooType.php');
        $warmer->warmUp($this->cacheDir);
        $this->assertSame(1, $this->compilations);

        // another directory is another compilation
        $other = $this->cacheDir.'/other';
        $warmer->warmUp($other);
        $this->assertFileExists($other.'/overblog/graphql-bundle/__definitions__/FooType.php');
        $this->assertSame(2, $this->compilations);

        // and so is a directory that disappeared in the meantime
        (new Filesystem())->remove($definitions);
        $warmer->warmUp($this->cacheDir);
        $this->assertFileExists($definitions.'/FooType.php');
        $this->assertSame(3, $this->compilations);
    }

    public function testEachWarmerCompiles(): void
    {
        $generator = $this->createGenerator();

        (new CompileCacheWarmer($generator))->warmUp($this->cacheDir);
        (new CompileCacheWarmer($generator))->warmUp($this->cacheDir);

        $this->assertSame(2, $this->compilations);
    }

    public function testNothingIsCompiledWhenDisabled(): void
    {
        $warmer = new CompileCacheWarmer($this->createGenerator(), false);

        $this->assertTrue($warmer->isOptional());
        $warmer->warmUp($this->cacheDir);

        $this->assertSame(0, $this->compilations);
        $this->assertDirectoryDoesNotExist($this->cacheDir);
    }

    private function createGenerator(): TypeGenerator
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SchemaCompiledEvent::class, function (): void {
            ++$this->compilations;
        });

        return new TypeGenerator(
            ['Foo' => [
                'type' => 'object',
                'class_name' => 'FooType',
                'inherits' => [],
                'decorator' => false,
                'config' => ['name' => 'Foo', 'fields' => ['id' => ['type' => 'ID!']], 'interfaces' => [], 'builders' => []],
            ]],
            new TypeBuilder(new ExpressionConverter(new ExpressionLanguage()), 'App'),
            $dispatcher,
            new TypeGeneratorOptions('App', null, true)
        );
    }
}
