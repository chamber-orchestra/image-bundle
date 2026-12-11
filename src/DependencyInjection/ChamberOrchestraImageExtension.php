<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\DependencyInjection;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\ImageBundle\DependencyInjection\Factory\Loader\LoaderFactoryInterface;
use ChamberOrchestra\ImageBundle\DependencyInjection\Factory\Resolver\ResolverFactoryInterface;
use ChamberOrchestra\ImageBundle\EventSubscriber\FileRemoveSubscriber;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\CacheResolver;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Serializer\Metadata\ImageFilterMetadataFactory;
use ChamberOrchestra\ImageBundle\Serializer\Normalizer\ImageFilterAttributeNormalizer;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;

final class ChamberOrchestraImageExtension extends ConfigurableExtension
{
    /**
     * @var array<string, ResolverFactoryInterface>
     */
    protected array $resolversFactories = [];
    /**
     * @var array<string, LoaderFactoryInterface>
     */
    protected array $loadersFactories = [];

    public function addResolverFactory(ResolverFactoryInterface $resolverFactory): void
    {
        $this->resolversFactories[$resolverFactory->getName()] = $resolverFactory;
    }

    public function addLoaderFactory(LoaderFactoryInterface $loaderFactory): void
    {
        $this->loadersFactories[$loaderFactory->getName()] = $loaderFactory;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function getConfiguration(array $config, ContainerBuilder $container): Configuration
    {
        return new Configuration($this->resolversFactories, $this->loadersFactories);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @throws \Exception
     */
    protected function loadInternal(array $config, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.php');

        /** @var array<string, array<string, mixed>> $resolvers */
        $resolvers = $config['resolvers'];
        /** @var array<string, array<string, mixed>> $loaders */
        $loaders = $config['loaders'];

        /** @var array{enabled: bool|null, service: string, lifetime: int} $cacheConfig */
        $cacheConfig = $config['cache'];

        $this->loadResolvers($resolvers, $container, $cacheConfig);
        $this->loadLoaders($loaders, $container);

        /** @var string $driver */
        $driver = $config['driver'];
        $container->setAlias('chamber_orchestra_image.driver', $driver);

        /** @var string $resolver */
        $resolver = $config['resolver'];
        /** @var string $binaryLoader */
        $binaryLoader = $config['loader'];

        /** @var string|null $defaultImage */
        $defaultImage = $config['default_image'];
        $container->setParameter('chamber_orchestra_image.default_image', $defaultImage);
        /** @var string $cachePath */
        $cachePath = $config['cache_path'];
        $container->setParameter('chamber_orchestra_image.cache_path', $cachePath);
        /** @var string $cachePrefix */
        $cachePrefix = $config['cache_prefix'];
        $container->setParameter('chamber_orchestra_image.cache_prefix', $cachePrefix);
        /** @var int $concurrency */
        $concurrency = $config['concurrency'];
        $container->setParameter('chamber_orchestra_image.concurrency', $concurrency);

        /** @var list<string> $sourceFormats */
        $sourceFormats = $config['source_formats'];
        $container->setParameter('chamber_orchestra_image.source_formats', $sourceFormats);

        /** @var array{source_bytes: int, svg_source_bytes: int, svg_elements: int, svg_max_number: int, time: int, source_pixels: int, source_frames: int, imagick: array<string, ?int>} $limits */
        $limits = $config['limits'];
        $container->setParameter('chamber_orchestra_image.limits.source_bytes', $limits['source_bytes']);
        $container->setParameter('chamber_orchestra_image.limits.svg_source_bytes', $limits['svg_source_bytes']);
        $container->setParameter('chamber_orchestra_image.limits.svg_elements', $limits['svg_elements']);
        $container->setParameter('chamber_orchestra_image.limits.svg_max_number', $limits['svg_max_number']);
        $container->setParameter('chamber_orchestra_image.limits.time', $limits['time']);
        $container->setParameter('chamber_orchestra_image.limits.source_pixels', $limits['source_pixels']);
        $container->setParameter('chamber_orchestra_image.limits.source_frames', $limits['source_frames']);
        $container->setParameter('chamber_orchestra_image.limits.imagick', $limits['imagick']);

        /** @var array{pngquant: string, mozjpeg: string, cwebp: string, cwebp_lib: string, avifenc: string} $binaries */
        $binaries = $config['binaries'];
        $container->setParameter('chamber_orchestra_image.pngquant.binary', $binaries['pngquant']);
        $container->setParameter('chamber_orchestra_image.mozjpeg.binary', $binaries['mozjpeg']);
        $container->setParameter('chamber_orchestra_image.cwebp.binary', $binaries['cwebp']);
        $container->setParameter('chamber_orchestra_image.cwebp.lib', $binaries['cwebp_lib']);
        $container->setParameter('chamber_orchestra_image.avifenc.binary', $binaries['avifenc']);

        /** @var array<string, array<string, mixed>> $filters */
        $filters = $config['filters'];

        $globalAsync = match ($config['async']) {
            'auto' => \interface_exists(\Symfony\Component\Messenger\MessageBusInterface::class),
            true => true,
            default => false,
        };

        foreach ($filters as $name => &$filter) {
            if ($filter['exposed'] ?? false) {
                /** @var string|null $secret */
                $secret = $filter['secret'];
                if (null === $secret || '' === \trim($secret)) {
                    throw new InvalidConfigurationException(\sprintf('Filter "%s" is exposed and requires a non-empty "secret" different from the application secret.', $name));
                }

                // Clients sign the pipeline version, so it cannot be derived on the server.
                $version = $filter['version'] ?? null;
                if (!\is_string($version) && !\is_int($version) || '' === \trim((string) $version)) {
                    throw new InvalidConfigurationException(\sprintf('Filter "%s" is exposed and requires a non-empty "version" (part of the client signing protocol, bump it when the filter pipeline changes).', $name));
                }
            }

            $filter['secret'] ??= '%kernel.secret%';
            $filter['resolver'] ??= $resolver;
            $filter['loader'] ??= $binaryLoader;
            $filter['processors'] ??= [];
            $filter['post_processors'] ??= [];
            $filter['async'] = $filter['async'] ?? $globalAsync;
            $filter['exposed'] ??= false;

            if ($filter['exposed'] && $filter['secret'] === $container->getParameter('kernel.secret')) {
                throw new InvalidConfigurationException(\sprintf('Filter "%s" is exposed and its "secret" must differ from the application secret.', $name));
            }
        }
        unset($filter);

        $container->setParameter('chamber_orchestra_image.filters', $filters);

        $this->validatePostProcessorBinaries($filters, $binaries, $container);

        if (\class_exists(PostRemoveEvent::class)) {
            $container->autowire(FileRemoveSubscriber::class)
                ->addTag('kernel.event_listener', \class_exists(FileInvalidationEvent::class)
                    ? ['event' => FileInvalidationEvent::class, 'method' => 'onInvalidate']
                    : ['event' => PostRemoveEvent::class, 'method' => '__invoke']);
        }

        if (\interface_exists(\Symfony\Component\Serializer\Normalizer\NormalizerInterface::class)) {
            /** @var bool $debug */
            $debug = $container->getParameter('kernel.debug');
            /** @var array{formats: list<string>} $serializerConfig */
            $serializerConfig = $config['serializer'];

            $container->register(ImageFilterMetadataFactory::class)
                ->setArguments([
                    new Reference('cache.app', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                    $debug,
                ]);

            $container->autowire(ImageFilterAttributeNormalizer::class)
                ->setAutoconfigured(true)
                ->setArgument('$formats', $serializerConfig['formats']);
        }
    }

    /**
     * @param array<string, array<string, mixed>>                       $config
     * @param array{enabled: bool|null, service: string, lifetime: int} $cacheConfig
     */
    protected function loadResolvers(array $config, ContainerBuilder $container, array $cacheConfig): void
    {
        if (!$container->hasDefinition(CacheManager::class)) {
            return;
        }

        $cacheEnabled = $cacheConfig['enabled'] ?? !$container->getParameter('kernel.debug');
        $definition = $container->getDefinition(CacheManager::class);

        foreach ($config as $name => $resolverConfig) {
            /** @var string $type */
            $type = $resolverConfig['type'];
            $factory = $this->resolversFactories[$type];
            $innerResolverId = $factory->create($container, $name, $resolverConfig);

            if ($cacheEnabled) {
                $cachedId = 'chamber_orchestra_image.cache.resolver.'.$name.'.cached';
                $container->setDefinition($cachedId, new Definition(CacheResolver::class, [
                    new Reference($cacheConfig['service']),
                    new Reference($innerResolverId),
                    ['lifetime' => $cacheConfig['lifetime']],
                ]));

                $definition->addMethodCall('addResolver', [new Reference($cachedId), $name]);
            } else {
                $definition->addMethodCall('addResolver', [new Reference($innerResolverId), $name]);
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>>                                                         $filters
     * @param array{pngquant: string, mozjpeg: string, cwebp: string, cwebp_lib: string, avifenc: string} $binaries
     */
    private function validatePostProcessorBinaries(array $filters, array $binaries, ContainerBuilder $container): void
    {
        $binaryMap = [
            'pngquant' => $binaries['pngquant'],
            'mozjpeg' => $binaries['mozjpeg'],
            'cwebp' => $binaries['cwebp'],
            'avifenc' => $binaries['avifenc'],
        ];

        $checked = [];
        foreach ($filters as $filter) {
            /** @var array<string, mixed> $postProcessors */
            $postProcessors = $filter['post_processors'] ?? [];
            foreach (\array_keys($postProcessors) as $ppName) {
                if (!isset($binaryMap[$ppName]) || isset($checked[$ppName])) {
                    continue;
                }

                $checked[$ppName] = true;
                $path = $this->resolveBinaryPath($binaryMap[$ppName], $container);

                if (null === $path) {
                    continue;
                }

                if (!\is_executable($path)) {
                    throw new InvalidConfigurationException(\sprintf('Post-processor "%s" binary not found at "%s". Install it or update the path in chamber_orchestra_image.binaries.%s.', $ppName, $path, $ppName));
                }
            }
        }
    }

    /**
     * Resolves env placeholders to their actual values for compile-time validation.
     * Returns null when the env var is not available at compile time (skips validation).
     */
    private function resolveBinaryPath(string $value, ContainerBuilder $container): ?string
    {
        $usedEnvs = [];
        $container->resolveEnvPlaceholders($value, '%s', $usedEnvs);

        if (!$usedEnvs) {
            return $value;
        }

        $envName = (string) \array_key_first($usedEnvs);
        $resolved = \getenv($envName);

        if (false === $resolved || '' === $resolved) {
            $envValue = $_ENV[$envName] ?? $_SERVER[$envName] ?? '';
            $resolved = \is_string($envValue) ? $envValue : '';
        }

        return '' !== $resolved ? $resolved : null;
    }

    /**
     * @param array<string, array<string, mixed>> $config
     */
    protected function loadLoaders(array $config, ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(DataManager::class)) {
            return;
        }

        $definition = $container->getDefinition(DataManager::class);

        foreach ($config as $name => $loaderConfig) {
            /** @var string $factoryName */
            $factoryName = $loaderConfig['type'];
            $factory = $this->loadersFactories[$factoryName];
            $id = $factory->create($container, $name, $loaderConfig);

            $definition->addMethodCall('addLoader', [new Reference($id), $name]);
        }
    }
}
