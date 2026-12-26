<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle;

use Overblog\GraphQLBundle\DependencyInjection\Compiler\AliasedPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\ConfigParserPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\ExpressionFunctionPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\GraphQLServicesPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\MutationTaggedServiceMappingTaggedPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\PackTypesConfigPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\QueryTaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\ResolverMapTaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\ResolverMethodAliasesPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeGeneratorPass;
use Overblog\GraphQLBundle\DependencyInjection\Compiler\TypeTaggedServiceMappingPass;
use Overblog\GraphQLBundle\DependencyInjection\OverblogGraphQLExtension;
use Overblog\GraphQLBundle\Generator\TypeGenerator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class OverblogGraphQLBundle extends Bundle
{
    public function boot(): void
    {
        // Hot path: executed on every kernel boot (i.e. on every request with PHP-FPM), even for
        // non GraphQL routes. Only the class map is needed here, not the whole type generator service.
        if ($this->container->hasParameter('overblog_graphql.classes_map_file')) {
            /** @var string|null $classMapFile */
            $classMapFile = $this->container->getParameter('overblog_graphql.classes_map_file');
            if (null !== $classMapFile) {
                TypeGenerator::loadClassMap($classMapFile);
            }
        } elseif ($this->container->has('overblog_graphql.cache_compiler')) {
            $this->container->get('overblog_graphql.cache_compiler')->loadClasses(); // @phpstan-ignore-line
        }
    }

    /**
     * {@inheritdoc}
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // TypeGeneratorPass must be before TypeTaggedServiceMappingPass
        $container->addCompilerPass(new ConfigParserPass());
        $container->addCompilerPass(new GraphQLServicesPass());
        $container->addCompilerPass(new ExpressionFunctionPass());
        $container->addCompilerPass(new ResolverMethodAliasesPass());
        $container->addCompilerPass(new AliasedPass());
        $container->addCompilerPass(new ResolverMapTaggedServiceMappingPass());
        $container->addCompilerPass(new TypeGeneratorPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new TypeTaggedServiceMappingPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new QueryTaggedServiceMappingPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new MutationTaggedServiceMappingTaggedPass(), PassConfig::TYPE_BEFORE_REMOVING);
        // Last one to need the types configuration as a parameter. The priority keeps it in front of the
        // debug dump of the container (-255), which would otherwise serialize the whole configuration.
        $container->addCompilerPass(new PackTypesConfigPass(), PassConfig::TYPE_BEFORE_REMOVING, -250);
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        if (!$this->extension instanceof ExtensionInterface) {
            $this->extension = new OverblogGraphQLExtension();
        }

        return $this->extension;
    }
}
