<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\DependencyInjection;

use ChamberOrchestra\ImageBundle\DependencyInjection\Factory\Resolver\ResolverFactoryInterface;
use ChamberOrchestra\ImageBundle\Enum\ImageFormat;
use ChamberOrchestra\ImageBundle\Enum\ImagineDriver;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final readonly class Configuration implements ConfigurationInterface
{
    /**
     * @param array<string, ResolverFactoryInterface>              $resolversFactories
     * @param array<string, Factory\Loader\LoaderFactoryInterface> $loadersFactories
     */
    public function __construct(private array $resolversFactories, private array $loadersFactories)
    {
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $builder = new TreeBuilder('chamber_orchestra_image');
        $node = $builder->getRootNode();

        $node
            ->append($this->addResolversSections())
            ->append($this->addLoadersSections())
            ->beforeNormalization()
            ->ifTrue(function (mixed $v): bool {
                \assert(\is_array($v));

                return
                    (!isset($v['loaders']) || [] === $v['loaders'])
                    || (!isset($v['resolvers']) || [] === $v['resolvers']);
            })
            ->then(function (mixed $v): mixed {
                /** @var array<string, mixed> $v */
                if (empty($v['loaders'])) {
                    $v['loaders'] = [];
                }

                if (!\is_array($v['loaders'])) {
                    throw new \LogicException('Loaders has to be array');
                }

                if (!\array_key_exists('default', $v['loaders'])) {
                    $v['loaders']['default'] = ['type' => 'filesystem'];
                }

                if (empty($v['resolvers'])) {
                    $v['resolvers'] = [];
                }

                if (!\is_array($v['resolvers'])) {
                    throw new \LogicException('Resolvers has to be array');
                }

                if (!\array_key_exists('default', $v['resolvers'])) {
                    $v['resolvers']['default'] = ['type' => 'web_path'];
                }

                return $v;
            })
            ->end();

        $node
            ->children()
                ->scalarNode('driver')->defaultValue('Imagine\Imagick\Imagine')
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static function (string $v): string {
                            return match (\strtolower($v)) {
                                'gd' => ImagineDriver::Gd->value,
                                'imagick' => ImagineDriver::Imagick->value,
                                default => $v,
                            };
                        })
                    ->end()
                    ->validate()
                        ->ifTrue(static fn ($v): bool => !\in_array($v, ImagineDriver::values(), true))
                        ->thenInvalid('Invalid imagine driver specified: %s')
                    ->end()
                ->end()
                ->scalarNode('resolver')->defaultValue('default')->end()
                ->scalarNode('loader')->defaultValue('default')->end()
                ->scalarNode('default_image')->defaultNull()->end()
                ->scalarNode('cache_path')->defaultValue('%kernel.project_dir%/public/media')->cannotBeEmpty()->end()
                ->scalarNode('cache_prefix')->defaultValue('/media')->cannotBeEmpty()->end()
                ->scalarNode('async')
                    ->defaultValue('auto')
                    ->validate()
                        ->ifNotInArray([true, false, 'auto'])
                        ->thenInvalid('The "async" option must be true, false, or "auto" (auto-detect Symfony Messenger).')
                    ->end()
                ->end()
                ->integerNode('concurrency')->defaultValue(0)->min(0)->end()
                ->arrayNode('source_formats')
                    ->info('Allowed source image formats, decided by the file content (signature, ISO-BMFF brands, SVG root element). gif must be enabled explicitly; jpg and jpe mean jpeg, heif means heic.')
                    ->defaultValue(['png', 'webp', 'jpeg', 'avif', 'heic'])
                    ->requiresAtLeastOneElement()
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static function (array $v): array {
                            $formats = [];
                            foreach ($v as $format) {
                                $format = match ($format) {
                                    'jpg', 'jpe' => 'jpeg',
                                    'heif' => 'heic',
                                    default => $format,
                                };
                                if (!\in_array($format, $formats, true)) {
                                    $formats[] = $format;
                                }
                            }

                            return $formats;
                        })
                    ->end()
                    ->scalarPrototype()
                        ->validate()
                            ->ifNotInArray(['png', 'webp', 'jpeg', 'svg', 'avif', 'heic', 'gif'])
                            ->thenInvalid('Invalid source format "%s". Supported: png, webp, jpeg (jpg, jpe), svg, avif, heic (heif), gif.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->info('Source image limits checked from the file headers before decoding. 0 disables a limit.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('source_bytes')->defaultValue(52_428_800)->min(0)->end()
                        ->integerNode('svg_source_bytes')->info('Byte limit of an SVG source, which is parsed in memory; 0 = use source_bytes (50 MiB when that is 0 too)')->defaultValue(1_048_576)->min(0)->end()
                        ->integerNode('svg_elements')->info('Most elements an SVG source may have: every element costs rendering time')->defaultValue(10_000)->min(1)->end()
                        ->integerNode('svg_max_number')->info('Largest stroke-width, font-size, r, rx, ry and transform factor (pixels) an SVG source may use; the product of the largest scale and the largest stroke-width or font-size is bounded too. Larger values make ImageMagick allocate memory out of proportion to the output.')->defaultValue(10_000)->min(1)->end()
                        ->integerNode('time')->info('Seconds ImageMagick may spend decoding or rasterising one source, whatever its format; the source is then refused (422). 0 = no limit (discouraged).')->defaultValue(30)->min(0)->end()
                        ->integerNode('source_pixels')->info('width x height x frames')->defaultValue(100_000_000)->min(0)->end()
                        ->integerNode('source_frames')->defaultValue(100)->min(0)->end()
                        ->arrayNode('imagick')
                            ->info('ImageMagick resource limits in bytes (area in pixels); null keeps the policy.xml value.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('memory')->defaultNull()->min(1)->end()
                                ->integerNode('map')->defaultNull()->min(1)->end()
                                ->integerNode('area')->defaultNull()->min(1)->end()
                                ->integerNode('disk')->defaultNull()->min(1)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('serializer')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('formats')
                            ->defaultValue(['avif', 'webp'])
                            ->scalarPrototype()
                                ->validate()
                                    ->ifNotInArray(ImageFormat::values())
                                    ->thenInvalid('Invalid serializer format "%s". Supported: '.\implode(', ', ImageFormat::values()))
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cache')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultNull()->end()
                        ->scalarNode('service')->defaultValue('cache.app')->end()
                        ->integerNode('lifetime')->defaultValue(3600)->end()
                    ->end()
                ->end()
                ->arrayNode('binaries')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('pngquant')->defaultValue('/usr/bin/pngquant')->end()
                        ->scalarNode('mozjpeg')->defaultValue('/opt/mozjpeg/bin/cjpeg')->end()
                        ->scalarNode('cwebp')->defaultValue('/usr/local/bin/cwebp')->end()
                        ->scalarNode('cwebp_lib')->defaultValue('/usr/local/lib')->end()
                        ->scalarNode('avifenc')->defaultValue('/usr/local/bin/avifenc')->end()
                    ->end()
                ->end()
                ->arrayNode('filters')
                    ->useAttributeAsKey('name')
                    ->prototype('array')
                        ->children()
                            ->scalarNode('resolver')->defaultNull()->end()
                            ->scalarNode('loader')->defaultNull()->end()
                            ->arrayNode('output')
                                ->ignoreExtraKeys(false)
                                ->children()
                                    ->scalarNode('quality')->defaultValue(75)->end()
                                    ->scalarNode('jpeg_quality')->defaultNull()->end()
                                    ->scalarNode('png_compression_level')->defaultNull()->end()
                                    ->scalarNode('png_compression_filter')->defaultNull()->end()
                                    ->scalarNode('webp_quality')->defaultNull()->end()
                                    ->scalarNode('avif_quality')->defaultNull()->end()
                                    ->booleanNode('optimize')->defaultFalse()->end()
                                    ->booleanNode('flatten')->defaultTrue()->end()
                                    ->scalarNode('format')->defaultNull()->end()
                                    ->booleanNode('animated')->defaultFalse()->end()
                                ->end()
                            ->end()
                            ->scalarNode('default_image')->defaultNull()->end()
                            ->scalarNode('secret')->defaultNull()->end()
                            ->scalarNode('version')->defaultNull()->end()
                            ->booleanNode('async')->defaultNull()->end()
                            ->booleanNode('exposed')->defaultFalse()->end()
                            ->arrayNode('processors')
                                ->useAttributeAsKey('name')
                                ->prototype('array')
                                    ->useAttributeAsKey('name')
                                    ->prototype('variable')->end()
                                ->end()
                            ->end()
                            ->arrayNode('post_processors')
                                ->defaultValue([])
                                ->useAttributeAsKey('name')
                                ->prototype('array')
                                    ->useAttributeAsKey('name')
                                    ->prototype('variable')->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $builder;
    }

    private function addResolversSections(): ArrayNodeDefinition
    {
        $builder = new TreeBuilder('resolvers');
        $node = $builder->getRootNode();
        $normalization = static function ($conf): array {
            return ['type' => 'custom', 'service' => $conf];
        };

        $children = $node
            ->requiresAtLeastOneElement()
            ->useAttributeAsKey('name')
            ->arrayPrototype()
                ->beforeNormalization()
                    ->ifTrue(static fn ($v): bool => \is_string($v))
                    ->then($normalization)
                ->end()
                ->children()
                    ->enumNode('type')
                        ->isRequired()
                        ->cannotBeEmpty()
                        ->values($this->getResolverNames())
                    ->end()
                    ->scalarNode('service')->defaultNull()->end()
                ->end()
        ;

        foreach ($this->resolversFactories as $factory) {
            $factory->addConfiguration($children);
        }

        return $node;
    }

    private function addLoadersSections(): NodeDefinition|ArrayNodeDefinition
    {
        $builder = new TreeBuilder('loaders');
        $node = $builder->getRootNode();

        $children = $node
            ->requiresAtLeastOneElement()
            ->useAttributeAsKey('name')
            ->arrayPrototype()
                ->children()
                    ->scalarNode('type')->cannotBeEmpty()->end()
                ->end()
        ;

        foreach ($this->loadersFactories as $factory) {
            $factory->addConfiguration($children);
        }

        return $node;
    }

    /**
     * @return list<string>
     */
    private function getResolverNames(): array
    {
        $names = \array_values(\array_map(function (ResolverFactoryInterface $factory): string {
            return $factory->getName();
        }, $this->resolversFactories));

        $names[] = 'custom';

        return $names;
    }
}
