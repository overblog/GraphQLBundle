<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Tests\DependencyInjection\Compiler;

use Overblog\GraphQLBundle\DependencyInjection\Compiler\PackTypesConfigPass;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypesConfigPacker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

final class PackTypesConfigPassTest extends TestCase
{
    private const PARAMETER = 'overblog_graphql_types.config';
    private const CONFIG = ['Foo' => ['type' => 'object', 'config' => ['fields' => ['id' => ['type' => 'ID!']]]]];

    public function testConfigurationIsPackedAndParameterRemoved(): void
    {
        $container = $this->createContainer();

        (new PackTypesConfigPass())->process($container);

        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $argument = $container->getDefinition(TypeGenerator::class)->getArgument(0);
        $this->assertIsString($argument);
        $this->assertSame(self::CONFIG, TypesConfigPacker::unpack($argument));
        // the other arguments are left alone
        $this->assertSame('builder', $container->getDefinition(TypeGenerator::class)->getArgument(1));
    }

    public function testConfigurationThatIsNotResolvedYetIsResolvedAsTheParameterBagWould(): void
    {
        $container = $this->createContainer();

        $this->assertTrue(PackTypesConfigPass::pack($container, self::CONFIG, false));
        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $this->assertSame(self::CONFIG, TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0)));

        $cases = [
            '%app.description%' => 'The description',
            'A %app.description%.' => 'A The description.',
            '100%% sure' => '100% sure',
            'up to 5 %' => 'up to 5 %',
            '50 % of 100 %' => '50 % of 100 %',
        ];
        foreach ($cases as $description => $expected) {
            $config = self::CONFIG;
            $config['Foo']['config']['description'] = $description;
            $container = $this->createContainer();
            $container->setParameter('app.description', 'The description');

            $this->assertTrue(PackTypesConfigPass::pack($container, $config, false), $description);
            $this->assertFalse($container->hasParameter(self::PARAMETER), $description);

            // exactly what the parameter bag makes of it
            $bag = $this->createContainer()->getParameterBag();
            $bag->set('app.description', 'The description');
            $bag->set(self::PARAMETER, $config);
            $bag->resolve();
            $config['Foo']['config']['description'] = $expected;
            $this->assertSame($config, $bag->get(self::PARAMETER), $description);
            $this->assertSame($config, TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0)), $description);
        }

        // in a key
        $container = $this->createContainer();
        $container->setParameter('app.type_name', 'Bar');
        $this->assertTrue(PackTypesConfigPass::pack($container, ['%app.type_name%' => self::CONFIG['Foo']], false));
        $this->assertSame(['Bar' => self::CONFIG['Foo']], TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0)));

        // a parameter that is not defined (yet) and environment variables are left to the parameter bag
        foreach (['%app.defined_later%', '%env(APP_NAME)%', 'Served from %env(resolve:APP_URL)%'] as $description) {
            $config = self::CONFIG;
            $config['Foo']['config']['description'] = $description;
            $container = $this->createContainer();

            $this->assertFalse(PackTypesConfigPass::pack($container, $config, false), $description);
            $this->assertUntouched($container);
        }

        // percent signs are plain characters once the parameter bag resolved the configuration
        $config = self::CONFIG;
        $config['Foo']['config']['description'] = '%not_a_parameter% and 100%% sure';
        $container = $this->createContainer();
        $this->assertTrue(PackTypesConfigPass::pack($container, $config, true));
        $this->assertSame($config, TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0)));
    }

    public function testParameterIsKeptOnDemand(): void
    {
        $container = $this->createContainer();
        $container->setParameter('overblog_graphql.expose_types_config_parameter', true);

        (new PackTypesConfigPass())->process($container);

        $this->assertUntouched($container);
    }

    public function testParameterIsKeptWhenItDependsOnEnvironmentVariables(): void
    {
        $config = self::CONFIG;
        $container = $this->createContainer();
        $config['Foo']['config']['description'] = $container->getParameterBag()->get('env(string:APP_NAME)');
        $container->setParameter(self::PARAMETER, $config);

        (new PackTypesConfigPass())->process($container);

        $this->assertUntouched($container, $config);
    }

    /**
     * The placeholder of an environment variable carries the prefix of the parameter bag that first
     * resolved the variable: for a variable also used in the configuration of another bundle, that
     * is not the bag of the container.
     */
    public function testParameterIsKeptWhenItDependsOnAnEnvironmentVariableResolvedByAnotherBag(): void
    {
        $container = $this->createContainer();
        $extensionBag = new EnvPlaceholderParameterBag(['some' => 'other', 'parameters' => true]);
        /** @var string $placeholder */
        $placeholder = $extensionBag->get('env(API_URL)');
        /** @var EnvPlaceholderParameterBag $bag */
        $bag = $container->getParameterBag();
        $bag->mergeEnvPlaceholders($extensionBag);

        /** @var non-empty-string $prefix */
        $prefix = $bag->getEnvPlaceholderUniquePrefix();
        $this->assertStringStartsNotWith($prefix, $placeholder);
        $this->assertSame($placeholder, $bag->get('env(API_URL)'));

        foreach ([false, true] as $resolved) {
            $config = self::CONFIG;
            $config['Foo']['config']['description'] = $resolved ? 'API served from '.$placeholder : 'API served from %env(API_URL)%';
            $container->setParameter(self::PARAMETER, self::CONFIG);

            $this->assertFalse(PackTypesConfigPass::pack($container, $config, $resolved));
            $this->assertUntouched($container);
        }
    }

    #[DataProvider('provideOtherUsers')]
    public function testParameterIsKeptWhenSomethingElseUsesIt(callable $use): void
    {
        foreach ([true, false] as $resolved) {
            $container = $this->createContainer();
            $use($container, '%'.self::PARAMETER.'%');

            $this->assertFalse(PackTypesConfigPass::pack($container, self::CONFIG, $resolved));
            $this->assertUntouched($container);
        }
    }

    public static function provideOtherUsers(): iterable
    {
        yield 'argument of a nested definition' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->register('app.schema_printer', stdClass::class)
                ->addMethodCall('setTypes', [['types' => new Definition(stdClass::class, [$placeholder])]]);
        }];
        yield 'property' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->register('app.schema_printer', stdClass::class)->setProperty('types', $placeholder);
        }];
        yield 'binding' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->register('app.schema_printer', stdClass::class)->setBindings(['$typeConfigs' => new BoundArgument($placeholder)]);
        }];
        yield 'instanceof conditional' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->register('app.schema_printer', stdClass::class)
                ->setInstanceofConditionals([stdClass::class => (new ChildDefinition(''))->addMethodCall('setTypes', [$placeholder])]);
        }];
        yield 'autoconfiguration' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->registerForAutoconfiguration(stdClass::class)->addMethodCall('setTypes', [$placeholder]);
        }];
        yield 'another parameter' => [static function (ContainerBuilder $container, string $placeholder): void {
            $container->setParameter('app.graphql', ['types' => $placeholder]);
        }];
    }

    /**
     * A compiler pass set the parameter (again) after the configuration was handed to the generator:
     * the generator must not keep the configuration it had.
     */
    public function testAParameterSetAfterPackingReplacesThePackedConfiguration(): void
    {
        $container = $this->createContainer();
        $this->assertTrue(PackTypesConfigPass::pack($container, self::CONFIG, false));

        $config = self::CONFIG + ['Bar' => self::CONFIG['Foo']];
        $container->setParameter(self::PARAMETER, $config);
        (new PackTypesConfigPass())->process($container);

        $this->assertFalse($container->hasParameter(self::PARAMETER));
        $this->assertSame($config, TypesConfigPacker::unpack($container->getDefinition(TypeGenerator::class)->getArgument(0)));
    }

    public function testCustomizedGeneratorIsLeftAlone(): void
    {
        $container = $this->createContainer();
        $container->getDefinition(TypeGenerator::class)->replaceArgument(0, ['Custom' => []]);

        (new PackTypesConfigPass())->process($container);

        $this->assertTrue($container->hasParameter(self::PARAMETER));
        $this->assertSame(['Custom' => []], $container->getDefinition(TypeGenerator::class)->getArgument(0));
    }

    public function testNothingToDoWithoutGenerator(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(self::PARAMETER, self::CONFIG);

        (new PackTypesConfigPass())->process($container);

        $this->assertSame(self::CONFIG, $container->getParameter(self::PARAMETER));
    }

    /**
     * The parameter stays by default: without the setting (a container not built by the extension) too.
     */
    public function testTheParameterIsKeptByDefault(): void
    {
        $container = $this->createContainer();
        $container->getParameterBag()->remove('overblog_graphql.expose_types_config_parameter');

        (new PackTypesConfigPass())->process($container);

        $this->assertUntouched($container);
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        // packing is opt-in
        $container->setParameter('overblog_graphql.expose_types_config_parameter', false);
        $container->setParameter(self::PARAMETER, self::CONFIG);
        $container->register(TypeGenerator::class, TypeGenerator::class)
            ->setArguments(['%'.self::PARAMETER.'%', 'builder', 'dispatcher', 'options']);

        return $container;
    }

    private function assertUntouched(ContainerBuilder $container, array $config = self::CONFIG): void
    {
        $this->assertSame($config, $container->getParameter(self::PARAMETER));
        $this->assertSame('%'.self::PARAMETER.'%', $container->getDefinition(TypeGenerator::class)->getArgument(0));
    }
}
