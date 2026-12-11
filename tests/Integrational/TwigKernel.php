<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\ImageBundle\ChamberOrchestraImageBundle;
use ChamberOrchestra\ViewBundle\ChamberOrchestraViewBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The kernel of the Twig render tests: the real Twig of Symfony (routing, assets, translation) in the debug mode (strict variables) with the image extension.
 */
final class TwigKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new ChamberOrchestraViewBundle(), new ChamberOrchestraImageBundle()];
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test_secret_for_rehearsal',
            'test' => true,
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
            'assets' => ['packages' => ['file' => ['base_path' => '/uploads']]],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        $container->extension('chamber_orchestra_image', ['driver' => 'gd', 'filters' => ['default' => ['secret' => 'render-secret']]]);
        $container->extension('chamber_orchestra_view', []);
        $container->services()->alias('test.twig', 'twig')->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(\dirname(__DIR__, 2).'/src/Resources/config/routing.php');
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir().'/chamber_orchestra_image_twig_test/cache/'.\md5(__FILE__);
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir().'/chamber_orchestra_image_twig_test/log';
    }
}
