<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\DependencyInjection\Compiler;

use Exception;
use Overblog\GraphQLBundle\Definition\Builder\TypeFactory;
use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use Overblog\GraphQLBundle\Generator\Converter\ExpressionConverter;
use Overblog\GraphQLBundle\Generator\TypeBuilder;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypeGeneratorOptions;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function preg_replace;
use function strrchr;
use function substr;

final class TypeGeneratorPass implements CompilerPassInterface
{
    private const AS_SERVICES_PARAMETER = 'overblog_graphql.generated_types_as_services';

    /**
     * @throws Exception
     */
    public function process(ContainerBuilder $container): void
    {
        // We construct the TypeGenerator manually so that we don't have to boot the container
        // while we are in compilation phase.
        // See https://github.com/overblog/GraphQLBundle/issues/899
        $typeGenerator = new TypeGenerator(
            $container->getParameter('overblog_graphql_types.config'),
            new TypeBuilder(
                new ExpressionConverter(new ExpressionLanguage()),
                $container->getParameter('overblog_graphql.class_namespace')
            ),
            new EventDispatcher(),
            new TypeGeneratorOptions(
                $container->getParameter('overblog_graphql.class_namespace'),
                $container->getParameter('overblog_graphql.cache_dir'),
                $container->getParameter('overblog_graphql.use_classloader_listener'),
                $container->getParameter('kernel.cache_dir'),
                $container->getParameter('overblog_graphql.cache_dir_permissions'),
            )
        );

        /**
         * @var array<class-string, string> $generatedClasses
         *
         * @phpstan-ignore-next-line
         */
        $generatedClasses = $typeGenerator->compile(TypeGenerator::MODE_MAPPING_ONLY);

        // The generated types are services, as they always were, unless the application opts out
        // (generated_types_as_services: false). They are all created the same way by the type factory, and
        // one service definition per type is what makes the container slow to compile and big to load on
        // large schemas: opted out, the type resolver only gets a map alias => class.
        $generatedTypes = [];
        foreach ($generatedClasses as $class => $file) {
            $portion = strrchr($class, '\\');

            if (false !== $portion) {
                $portion = substr($portion, 1);
            } else {
                $portion = $class;
            }

            $generatedTypes[(string) preg_replace('/Type$/', '', $portion)] = $class;
        }

        if ([] !== $generatedTypes) {
            $typeResolver = $container->findDefinition('overblog_graphql.type_resolver');

            // without the parameter (a container not built by the extension): as services, as before
            $asServices = !$container->hasParameter(self::AS_SERVICES_PARAMETER) || (bool) $container->getParameter(self::AS_SERVICES_PARAMETER);

            if (!$asServices && TaggedServiceMappingPass::supportsCompiledSolutions($container, $typeResolver, TypeTaggedServiceMappingPass::GENERATED_TYPES_METHOD)) {
                $typeResolver->addMethodCall(
                    TypeTaggedServiceMappingPass::GENERATED_TYPES_METHOD,
                    [new ServiceClosureArgument(new Reference(TypeFactory::class)), $generatedTypes]
                );
            } else {
                // The default, or not the type resolver of the bundle (decorated or replaced), or one that
                // customizes how solutions are added: the generated types are tagged services, as they always were.
                foreach ($generatedTypes as $alias => $class) {
                    $container->register($class)
                        ->setFactory([new Reference(TypeFactory::class), 'create'])
                        ->setPublic(false)
                        ->setShared(false)
                        ->setArguments([$class])
                        ->addTag(TypeTaggedServiceMappingPass::TAG_NAME, ['alias' => $alias, 'generated' => true]);
                }
            }
        }
    }
}
