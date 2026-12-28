<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\DependencyInjection\Compiler;

use Exception;
use Overblog\GraphQLBundle\Definition\Builder\TypeFactory;
use Overblog\GraphQLBundle\Executor\Executor;
use Overblog\GraphQLBundle\ExpressionLanguage\ExpressionLanguage;
use Overblog\GraphQLBundle\Generator\Converter\ExpressionConverter;
use Overblog\GraphQLBundle\Generator\TypeBuilder;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Overblog\GraphQLBundle\Generator\TypeGeneratorOptions;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_key_exists;
use function is_array;
use function preg_replace;
use function strrchr;
use function substr;

final class TypeGeneratorPass implements CompilerPassInterface
{
    private const CACHE_VALIDATION_PARAMETER = 'overblog_graphql.document_cache_validation';

    /**
     * @throws Exception
     */
    public function process(ContainerBuilder $container): void
    {
        // We construct the TypeGenerator manually so that we don't have to boot the container
        // while we are in compilation phase.
        // See https://github.com/overblog/GraphQLBundle/issues/899
        /** @var array $typesConfig */
        $typesConfig = $container->getParameter('overblog_graphql_types.config');
        $typeGenerator = new TypeGenerator(
            $typesConfig,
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

        foreach ($generatedClasses as $class => $file) {
            $portion = strrchr($class, '\\');

            if (false !== $portion) {
                $portion = substr($portion, 1);
            } else {
                $portion = $class;
            }

            $alias = preg_replace('/Type$/', '', $portion);
            $this->setTypeServiceDefinition($container, $class, $alias);
        }

        $this->setDocumentCacheValidation($container, $typesConfig);
    }

    /**
     * Unless told what to do, the document cache only keeps what validation said about a document
     * when the answer is the same for everybody: a field hidden by a "public" expression exists for
     * some requests and not for other ones.
     */
    private function setDocumentCacheValidation(ContainerBuilder $container, array $typesConfig): void
    {
        if (!$container->hasParameter(self::CACHE_VALIDATION_PARAMETER)
            || null !== $container->getParameter(self::CACHE_VALIDATION_PARAMETER)
            || !$container->hasDefinition(Executor::class)
        ) {
            return;
        }

        $executorDefinition = $container->getDefinition(Executor::class);
        $arguments = $executorDefinition->getArguments();
        // only the definition the extension configured
        if (!array_key_exists(2, $arguments) || false !== $arguments[2]) {
            return;
        }

        foreach ($typesConfig as $type) {
            foreach ($type['config']['fields'] ?? [] as $field) {
                if (is_array($field) && isset($field['public']) && ExpressionLanguage::isStringWithTrigger($field['public'])) {
                    return;
                }
            }
        }

        $executorDefinition->replaceArgument(2, true);
    }

    private function setTypeServiceDefinition(ContainerBuilder $container, string $class, string $alias): void
    {
        $definition = $container->register($class);
        $definition->setFactory([new Reference(TypeFactory::class), 'create']);
        $definition->setPublic(false);
        $definition->setShared(false);
        $definition->setArguments([$class]);
        $definition->addTag(TypeTaggedServiceMappingPass::TAG_NAME, ['alias' => $alias, 'generated' => true]);
    }
}
