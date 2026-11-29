<?php

/*
 * This file is part of the NzoS3AwsBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\S3AwsBundle;

use Aws\S3\S3Client;
use Nzo\S3AwsBundle\S3\S3AwsHandler;
use Nzo\S3AwsBundle\S3\S3ClientFactory;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class NzoS3AwsBundle extends AbstractBundle
{
    protected string $extensionAlias = 'nzo_s3_aws';

    public function getPath(): string
    {
        return __DIR__;
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        /** @var ArrayNodeDefinition $root */
        $root = $definition->rootNode();
        $children = $root->children();

        foreach (['aws_region', 'aws_bucket'] as $name) {
            $children->scalarNode($name)
                ->isRequired()
                ->validate()
                    ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || '' === trim($value))
                    ->thenInvalid('Expected a non-empty string.')
            ;
        }

        foreach (['aws_endpoint', 'aws_access_key', 'aws_secret'] as $name) {
            $children->scalarNode($name)
                ->defaultNull()
                ->validate()
                    ->ifTrue(static fn (mixed $value): bool => null !== $value && !\is_string($value))
                    ->thenInvalid('Expected a string or null.')
            ;
        }

        $children->booleanNode('use_path_style_endpoint')->defaultFalse();

        $root->validate()
            ->ifTrue(static fn (array $config): bool => (null === $config['aws_access_key']) !== (null === $config['aws_secret']))
            ->thenInvalid('Configure both aws_access_key and aws_secret, or omit both to use the AWS credential chain.')
        ;
    }

    /**
     * @param array{
     *     aws_region: string,
     *     aws_bucket: string,
     *     aws_endpoint: ?string,
     *     aws_access_key: ?string,
     *     aws_secret: ?string,
     *     use_path_style_endpoint: bool
     * } $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('nzo_s3_aws.client', S3Client::class)
            ->factory([S3ClientFactory::class, 'create'])
            ->args([$config['aws_region'], $config['aws_endpoint'], $config['use_path_style_endpoint'], $config['aws_access_key'], $config['aws_secret']]);

        $services->set(S3AwsHandler::class)
            ->args([service('nzo_s3_aws.client'), $config['aws_bucket']])
            ->lazy();

        $services->alias('nzo_s3_aws', S3AwsHandler::class);
    }
}
