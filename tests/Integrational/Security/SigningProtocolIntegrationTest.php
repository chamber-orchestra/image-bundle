<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Security;

use ChamberOrchestra\ImageBundle\Controller\RuntimeAction;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\WebPathResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * The cache key and the HMAC form one protocol: filter, resolver and pipeline
 * fingerprint are bound by the signature, and the two hash halves cannot be mixed.
 */
#[AllowMockObjectsWithoutExpectations]
class SigningProtocolIntegrationTest extends TestCase
{
    private string $webRoot;
    private Filesystem $filesystem;
    private FilterConfiguration $filterConfig;
    private CacheManager $cacheManager;
    private FilterService $filterService;
    /** @var array<string, mixed> */
    private array $generated = [];

    /**
     * @return array<string, mixed>
     */
    private static function filter(array $processors = [], string $resolver = 'default'): array
    {
        return [
            'resolver' => $resolver,
            'loader' => 'default',
            'secret' => 'shared-secret',
            'async' => false,
            'exposed' => false,
            'processors' => $processors,
            'post_processors' => [],
        ];
    }

    protected function setUp(): void
    {
        $this->webRoot = \sys_get_temp_dir().'/image_bundle_protocol_'.\uniqid();
        \mkdir($this->webRoot, 0755, true);
        $this->filesystem = new Filesystem();

        $this->filterConfig = new FilterConfiguration([
            'thumbnail' => self::filter(['fit' => ['width' => 100]]),
            'hero' => self::filter(['fit' => ['width' => 1600]]),
        ]);

        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(function (string $name, array $params): string {
            $this->generated = $params;

            return '/_media/'.$params['filter'];
        });

        $this->cacheManager = new CacheManager($this->filterConfig, $router, new Signer());
        $this->cacheManager->addResolver(new WebPathResolver($this->filesystem, new RequestContext(), $this->webRoot, 'media'), 'default');
        $this->cacheManager->addResolver(new WebPathResolver($this->filesystem, new RequestContext(), $this->webRoot, 'other'), 'other');

        $dataManager = $this->createMock(DataManager::class);
        $dataManager->method('find')->willReturn(new Binary('image-data', 'image/jpeg', 'jpeg'));
        $filterManager = $this->createMock(FilterManager::class);
        $filterManager->method('applyFilter')->willReturn(new Binary('filtered', 'image/jpeg', 'jpeg'));

        $this->filterService = new FilterService($dataManager, $filterManager, $this->cacheManager, $this->filterConfig);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->webRoot);
    }

    #[Test]
    public function filtersSharingSecretAndRuntimeConfigGetDifferentCachePaths(): void
    {
        $config = ['processors' => ['fit' => ['width' => 800]]];

        self::assertNotSame(
            $this->cacheManager->getPath('scores/a.jpg', $config, 'thumbnail'),
            $this->cacheManager->getPath('scores/a.jpg', $config, 'hero'),
        );
    }

    #[Test]
    public function pipelineChangeChangesTheCacheKey(): void
    {
        $config = ['processors' => ['fit' => ['width' => 800]]];
        $before = $this->cacheManager->getPath('scores/a.jpg', $config, 'thumbnail');

        $this->filterConfig->set('thumbnail', self::filter(['fit' => ['width' => 100], 'strip' => []]));

        self::assertNotSame($before, $this->cacheManager->getPath('scores/a.jpg', $config, 'thumbnail'));
    }

    #[Test]
    public function explicitVersionChangesTheCacheKey(): void
    {
        $config = ['processors' => ['fit' => ['width' => 800]]];
        $before = $this->cacheManager->getPath('scores/a.jpg', $config, 'thumbnail');

        $this->filterConfig->set('thumbnail', ['version' => '2'] + self::filter(['fit' => ['width' => 100]]));

        self::assertNotSame($before, $this->cacheManager->getPath('scores/a.jpg', $config, 'thumbnail'));
    }

    #[Test]
    public function runtimeActionAcceptsOwnSignedUrl(): void
    {
        $response = $this->runtime('thumbnail', ['fit' => ['width' => 800]]);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    #[Test]
    public function runtimeActionRejectsResolverSubstitution(): void
    {
        $hash = $this->signedHash('scores/a.jpg', 'thumbnail', ['fit' => ['width' => 800]]);

        $this->expectException(BadRequestHttpException::class);
        $this->invoke($hash, 'thumbnail', ['fit' => ['width' => 800]], 'other');
    }

    #[Test]
    public function runtimeActionRejectsSignatureOfAnotherFilterWithSharedSecret(): void
    {
        $hash = $this->signedHash('scores/a.jpg', 'hero', ['fit' => ['width' => 800]]);

        $this->expectException(BadRequestHttpException::class);
        $this->invoke($hash, 'thumbnail', ['fit' => ['width' => 800]]);
    }

    #[Test]
    public function runtimeActionRejectsMixedHashHalves(): void
    {
        [$pathHashA] = \explode('/', $this->signedHash('scores/a.jpg', 'thumbnail', ['fit' => ['width' => 800]]));
        [, $optionsHashB] = \explode('/', $this->signedHash('scores/b.jpg', 'thumbnail', ['fit' => ['width' => 1200]]));

        $this->expectException(BadRequestHttpException::class);
        $this->invoke($pathHashA.'/'.$optionsHashB, 'thumbnail', ['fit' => ['width' => 1200]]);
    }

    #[Test]
    public function removeSourceRemovesAllVariantsOfThatSourceOnly(): void
    {
        $a = $this->cacheManager->getPath('scores/a.jpg', ['processors' => ['fit' => ['width' => 1]]], 'thumbnail');
        $a2 = $this->cacheManager->getPath('scores/a.jpg', ['processors' => ['fit' => ['width' => 2]]], 'thumbnail');
        $b = $this->cacheManager->getPath('scores/b.jpg', ['processors' => ['fit' => ['width' => 1]]], 'thumbnail');
        foreach ([$a, $a2, $b] as $p) {
            $this->filesystem->dumpFile($this->webRoot.'/media/'.$p, 'x');
        }

        $this->cacheManager->remove('scores/a.jpg');

        self::assertFileDoesNotExist($this->webRoot.'/media/'.$a);
        self::assertFileDoesNotExist($this->webRoot.'/media/'.$a2);
        self::assertFileExists($this->webRoot.'/media/'.$b);
    }

    /**
     * @param array<string, mixed> $processors
     */
    private function signedHash(string $path, string $filter, array $processors): string
    {
        $this->cacheManager->generateUrl($path, $filter, $processors);

        /** @var string $hash */
        $hash = $this->generated['hash'];

        return $hash;
    }

    /**
     * @param array<string, mixed> $processors
     */
    private function runtime(string $filter, array $processors): mixed
    {
        return $this->invoke($this->signedHash('scores/a.jpg', $filter, $processors), $filter, $processors);
    }

    /**
     * @param array<string, mixed> $processors
     */
    private function invoke(string $hash, string $filter, array $processors, ?string $resolver = null): mixed
    {
        $query = ['processors' => $processors];
        if (null !== $resolver) {
            $query['resolver'] = $resolver;
        }

        $controller = new RuntimeAction($this->filterService, $this->filterConfig, new Signer());

        return $controller(new Request(query: $query), $hash, 'scores/a.jpg', $filter);
    }
}
