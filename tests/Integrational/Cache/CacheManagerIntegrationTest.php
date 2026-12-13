<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Cache;

use Aws\S3\S3Client;
use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\CacheResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\S3Resolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\WebPathResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Message\ProcessImageMessage;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

#[AllowMockObjectsWithoutExpectations]
class CacheManagerIntegrationTest extends TestCase
{
    private string $webRoot;
    private Filesystem $filesystem;
    private CacheManager $cacheManager;
    private FilterConfiguration $filterConfig;
    private RouterInterface $router;
    private FilterManager $filterManager;

    protected function setUp(): void
    {
        $this->webRoot = \sys_get_temp_dir().'/image_bundle_cm_'.\uniqid();
        \mkdir($this->webRoot, 0755, true);

        $this->filesystem = new Filesystem();
        $signer = new Signer();

        $this->filterConfig = new FilterConfiguration([
            'aria' => [
                'resolver' => 'default',
                'loader' => 'default',
                'secret' => 'aria-secret-key-2024',
                'async' => false,
                'exposed' => true,
                'processors' => [],
                'post_processors' => [],
            ],
            'nocturne' => [
                'resolver' => 'default',
                'loader' => 'default',
                'secret' => 'nocturne-secret-key-2024',
                'async' => false,
                'exposed' => false,
                'processors' => [],
                'post_processors' => [],
            ],
            'sonata' => [
                'resolver' => 'default',
                'loader' => 'default',
                'secret' => 'sonata-secret-key-2024',
                'async' => false,
                'exposed' => false,
                'processors' => [],
                'post_processors' => [],
            ],
        ]);

        $this->router = $this->createMock(RouterInterface::class);

        $this->cacheManager = new CacheManager($this->filterConfig, $this->router, $signer);

        $resolver = new WebPathResolver(
            $this->filesystem,
            new RequestContext(),
            $this->webRoot,
            'media/cache',
        );
        $this->cacheManager->addResolver($resolver, 'default');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->webRoot);
    }

    #[Test]
    public function getPathProducesConsistentSignedPath(): void
    {
        $config = ['fit' => ['width' => 800, 'height' => 600], 'output' => ['format' => 'webp']];

        $path1 = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'aria');
        $path2 = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'aria');

        self::assertSame($path1, $path2);
    }

    #[Test]
    public function getPathDiffersForDifferentConfigs(): void
    {
        $configA = ['fit' => ['width' => 800], 'output' => ['format' => 'webp']];
        $configB = ['fit' => ['width' => 1200], 'output' => ['format' => 'webp']];

        $pathA = $this->cacheManager->getPath('scores/moonlight.jpg', $configA, 'aria');
        $pathB = $this->cacheManager->getPath('scores/moonlight.jpg', $configB, 'aria');

        self::assertNotSame($pathA, $pathB);
    }

    #[Test]
    public function getPathDiffersForDifferentSecrets(): void
    {
        $config = ['fit' => ['width' => 800], 'output' => ['format' => 'jpeg']];

        $pathAria = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'aria');
        $pathNocturne = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'nocturne');

        self::assertNotSame($pathAria, $pathNocturne);
    }

    #[Test]
    public function getPathIncludesDensityInFilename(): void
    {
        $config = ['fit' => ['width' => 400, 'density' => 2], 'output' => ['format' => 'webp']];

        $path = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'aria');

        self::assertStringContainsString('@2x.webp', $path);
    }

    #[Test]
    public function storeAndResolveRoundTrip(): void
    {
        $config = ['fit' => ['width' => 800], 'output' => ['format' => 'jpeg']];
        $cachePath = $this->cacheManager->getPath('scores/moonlight.jpg', $config, 'aria');

        $binary = new Binary('moonlight-image-data', 'image/jpeg', 'jpeg');
        $this->cacheManager->store($binary, $cachePath, 'aria');

        self::assertTrue($this->cacheManager->isStored($cachePath, 'aria'));

        $url = $this->cacheManager->resolve($cachePath, 'aria');
        self::assertStringContainsString('media/cache', $url);
    }

    #[Test]
    public function browserPathReturnsResolvedUrlWhenStored(): void
    {
        $config = ['fit' => ['width' => 800], 'output' => ['format' => 'jpeg']];
        $cachePath = $this->cacheManager->getPath('scores/concerto.jpg', $config, 'aria');

        $binary = new Binary('concerto-data', 'image/jpeg', 'jpeg');
        $this->cacheManager->store($binary, $cachePath, 'aria');

        $url = $this->cacheManager->getBrowserPath('scores/concerto.jpg', 'aria', $config);

        self::assertStringContainsString('media/cache', $url);
    }

    #[Test]
    public function browserPathGeneratesUrlWhenNotStored(): void
    {
        $this->router->expects(self::once())
            ->method('generate')
            ->willReturn('/_media/aria/abc123/scores/concerto.jpg');

        $config = ['fit' => ['width' => 800], 'output' => ['format' => 'jpeg']];
        $url = $this->cacheManager->getBrowserPath('scores/concerto.jpg', 'aria', $config);

        self::assertSame('/_media/aria/abc123/scores/concerto.jpg', $url);
    }

    #[Test]
    public function removeDeletesAllFilterVariants(): void
    {
        $config = ['fit' => ['width' => 400], 'output' => ['format' => 'jpeg']];

        $pathAria = $this->cacheManager->getPath('scores/waltz.jpg', $config, 'aria');
        $pathNocturne = $this->cacheManager->getPath('scores/waltz.jpg', $config, 'nocturne');

        $binary = new Binary('waltz-data', 'image/jpeg', 'jpeg');
        $this->cacheManager->store($binary, $pathAria, 'aria');
        $this->cacheManager->store($binary, $pathNocturne, 'nocturne');

        self::assertTrue($this->cacheManager->isStored($pathAria, 'aria'));
        self::assertTrue($this->cacheManager->isStored($pathNocturne, 'nocturne'));

        $this->cacheManager->remove('scores/waltz.jpg');

        self::assertFalse($this->cacheManager->isStored($pathAria, 'aria'));
        self::assertFalse($this->cacheManager->isStored($pathNocturne, 'nocturne'));
    }

    #[Test]
    public function resolveRejectsTraversalPaths(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->cacheManager->resolve('../etc/passwd', 'aria');
    }

    /**
     * FilterService over the real CacheManager + CacheResolver(ArrayAdapter) + S3Resolver; S3 is a counting mock.
     *
     * @param \Closure(string): bool $exists answers doesObjectExist for an object key
     *
     * @return array{FilterService, ArrayAdapter, MessageBusInterface&\PHPUnit\Framework\MockObject\MockObject, \stdClass, DataManager&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function s3Stack(\Closure $exists, bool $async): array
    {
        $counter = new \stdClass();
        $counter->exists = 0;
        $counter->other = 0;

        $client = $this->createMock(S3Client::class);
        $client->method('doesObjectExist')->willReturnCallback(static function (string $bucket, string $key) use ($exists, $counter): bool {
            ++$counter->exists;

            return $exists($key);
        });
        $client->method('__call')->willReturnCallback(static function (string $name) use ($counter): \Aws\Result {
            ++$counter->other;

            return new \Aws\Result([]);
        });

        $config = new FilterConfiguration(['aria' => [
            'resolver' => 's3', 'loader' => 'default', 'secret' => 'aria-secret-key-2024',
            'async' => $async, 'exposed' => true, 'processors' => [], 'post_processors' => [],
        ]]);
        $urlCache = new ArrayAdapter();
        $manager = new CacheManager($config, $this->router, new Signer());
        $manager->addResolver(new CacheResolver($urlCache, new S3Resolver($client, 'bucket', 'https://cdn.example.com', 'media')), 's3');

        $dataManager = $this->createMock(DataManager::class);
        $bus = $this->createMock(MessageBusInterface::class);
        $this->filterManager = $this->createMock(FilterManager::class);

        return [new FilterService($dataManager, $this->filterManager, $manager, $config, $bus), $urlCache, $bus, $counter, $dataManager];
    }

    #[Test]
    public function readyS3PreviewWithEmptyUrlCacheCostsOneExistenceCheck(): void
    {
        [$service, , $bus, $counter, $dataManager] = $this->s3Stack(static fn (): bool => true, true);
        $dataManager->expects(self::never())->method('find');
        $bus->expects(self::never())->method('dispatch');

        $result = $service->processImage('scores/concerto.jpg', 'aria', []);

        self::assertStringStartsWith('https://cdn.example.com/media/', (string) $result->url);
        self::assertSame(1, $counter->exists, 'was 2 (isStored + getBrowserPath) before');
        self::assertSame(0, $counter->other, 'no download or other SDK call');
    }

    #[Test]
    public function readyS3PreviewWithWarmUrlCacheCostsNoS3Call(): void
    {
        [$service, , , $counter] = $this->s3Stack(static fn (): bool => true, true);

        $first = $service->processImage('scores/concerto.jpg', 'aria', []);
        $second = $service->processImage('scores/concerto.jpg', 'aria', []);

        self::assertSame($first->url, $second->url);
        self::assertSame(1, $counter->exists);
    }

    #[Test]
    public function asyncS3MissChecksOnceAndDispatches(): void
    {
        [$service, , $bus, $counter, $dataManager] = $this->s3Stack(static fn (): bool => false, true);
        $dataManager->method('find')->willReturn($this->createMock(BinaryInterface::class));
        $bus->expects(self::once())->method('dispatch')->with(self::isInstanceOf(ProcessImageMessage::class))->willReturn(new Envelope(new \stdClass()));

        $result = $service->processImage('scores/concerto.jpg', 'aria', []);

        self::assertTrue($result->async);
        self::assertSame(1, $counter->exists);
    }

    #[Test]
    public function syncS3MissChecksOncePreLockAndOnceUnderLock(): void
    {
        $stored = false;
        [$service, , , $counter, $dataManager] = $this->s3Stack(static function () use (&$stored): bool {
            return $stored;
        }, false);
        $binary = $this->createMock(BinaryInterface::class);
        $dataManager->method('find')->willReturn($binary);
        $this->filterManager->method('applyFilter')->willReturnCallback(static function () use (&$stored, $binary): BinaryInterface {
            $stored = true;

            return $binary;
        });
        $binary->method('getContent')->willReturn('x');
        $binary->method('getMimeType')->willReturn('image/jpeg');
        $this->router->method('generate')->willReturn('/fallback');

        $service->processImage('scores/concerto.jpg', 'aria', []);

        // pre-lock check + re-check under the lock + final URL resolution after the upload (was 4 before)
        self::assertSame(3, $counter->exists);
        self::assertSame(1, $counter->other, 'one putObject');
    }

    #[Test]
    public function previewPublishedBetweenPreCheckAndLockIsNotRegenerated(): void
    {
        $calls = 0;
        [$service, , , $counter, $dataManager] = $this->s3Stack(static function () use (&$calls): bool {
            return ++$calls > 1;
        }, false);
        $dataManager->expects(self::never())->method('find');

        $result = $service->processImage('scores/concerto.jpg', 'aria', []);

        self::assertStringStartsWith('https://cdn.example.com/media/', (string) $result->url);
        self::assertSame(2, $counter->exists);
        self::assertSame(0, $counter->other, 'nothing uploaded');
    }
}
