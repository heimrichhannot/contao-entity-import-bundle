<?php

/*
 * Copyright (c) 2021 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\EntityImportBundle;

use HeimrichHannot\ContaoMonitorHealthApi\Api\ApiCheckInterface;
use HeimrichHannot\EntityImportBundle\Monitor\ImportSourceApiCheck;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class HeimrichHannotContaoEntityImportBundle extends AbstractBundle
{
    protected string $extensionAlias = 'huh_entity_import';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('debug')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('contao_log')
                            ->info('Log import errors to the Contao system log.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('email')
                            ->info('Mail import errors to the administrator: true for all importers, false for none, null for the importers with useCron.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    public function loadExtension(
        array $config,
        ContainerConfigurator $containerConfigurator,
        ContainerBuilder $containerBuilder,
    ): void
    {
        $containerConfigurator->parameters()->set('huh_entity_import', $config);
        $containerConfigurator->import('../config/services.yaml');

        // optional: heimrichhannot/contao-monitorhealth-api
        if (interface_exists(ApiCheckInterface::class)) {
            $containerConfigurator->services()->set(ImportSourceApiCheck::class)->autowire()->autoconfigure();
        }
    }
}
