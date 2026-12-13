<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\ImageBundle\Binary\BinaryMimeTypeGuesser;
use ChamberOrchestra\ImageBundle\Binary\Loader\FileSystemLoader;
use ChamberOrchestra\ImageBundle\Binary\Loader\LoaderInterface;
use ChamberOrchestra\ImageBundle\Binary\Loader\S3Loader;
use ChamberOrchestra\ImageBundle\Binary\Loader\StreamLoader;
use ChamberOrchestra\ImageBundle\Binary\Locator\FileSystemLocator;
use ChamberOrchestra\ImageBundle\Controller\ImageControllerTrait;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\WebPathResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\FileinfoMimeTypeGuesser;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Tests\Unit\Imagine\Filter\IsoBmffSourceTest;

/**
 * Controller -> FilterService -> loader -> DataManager -> FilterManager with a real Imagick, sync and async, for the
 * filesystem, S3 and stream loaders: one source policy decides before anything is queued, answered or cached.
 */
class SourcePolicyPipelineTest extends TestCase
{
    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"><!-- source-only --><rect width="30" height="20" fill="#f00"/></svg>';

    private string $dir;
    private string $web;
    private object $bus;

    protected function setUp(): void
    {
        if (!\class_exists(\Imagick::class)) {
            self::markTestSkipped('ext-imagick is not installed.');
        }
        $this->dir = \sys_get_temp_dir().'/image_bundle_policy_'.\uniqid();
        $this->web = $this->dir.'/web';
        \mkdir($this->web, 0755, true);
        $this->bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message);
            }
        };
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            (new Filesystem())->remove($this->dir);
        }
    }

    /**
     * @return iterable<string, array{string, bool}> loader, async
     */
    public static function modes(): iterable
    {
        foreach (['filesystem', 's3', 'stream'] as $loader) {
            yield $loader.' sync' => [$loader, false];
            yield $loader.' async' => [$loader, true];
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function aPermittedHeicIsProcessedOrQueued(string $loader, bool $async): void
    {
        $response = $this->respond($loader, $async, 'a.heic', $this->encode('heic'));

        $this->assertAccepted($response, $async);
    }

    #[Test]
    #[DataProvider('modes')]
    public function aWellFormedHeicPassesThePolicyBeforeItIsQueued(string $loader, bool $async): void
    {
        // synthetic container: only the policy is exercised here, decoding is covered by the real-encoder test above
        if ($async) {
            $this->assertAccepted($this->respond($loader, true, 'a.heic', IsoBmffSourceTest::heic(40, 30)), true);
        } else {
            $this->expectException(HttpException::class); // policy passes, the decoder then refuses the empty container
            $this->respond($loader, false, 'a.heic', IsoBmffSourceTest::heic(40, 30));
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function anOptInSvgIsProcessedOrQueuedAndServedSanitised(string $loader, bool $async): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        $response = $this->respond($loader, $async, 'a.svg', self::SVG);

        $this->assertAccepted($response, $async);
        if ($async) {
            self::assertStringContainsString('rect', (string) $response->getContent());
            self::assertStringNotContainsString('source-only', (string) $response->getContent());
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function anExplicitlyAllowedGifIsProcessedOrQueued(string $loader, bool $async): void
    {
        $response = $this->respond($loader, $async, 'a.gif', \base64_decode(self::GIF, true), new SourceLimits(formats: ['png', 'gif']));

        $this->assertAccepted($response, $async);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function rejectedFormats(): iterable
    {
        foreach (self::modes() as $name => [$loader, $async]) {
            yield $name.' gif' => [$loader, $async, \base64_decode(self::GIF, true)];
            yield $name.' tiff' => [$loader, $async, "II*\0\x08\0\0\0\0\0\0\0"];
            yield $name.' bmp' => [$loader, $async, 'BM'.\str_repeat("\0", 60)];
        }
    }

    #[Test]
    #[DataProvider('rejectedFormats')]
    public function aForbiddenFormatIsNeitherReturnedNorQueuedNorCached(string $loader, bool $async, string $bytes): void
    {
        $this->assertRejected($loader, $async, $bytes, new SourceLimits());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function limited(): iterable
    {
        yield from self::modes();
    }

    #[Test]
    #[DataProvider('limited')]
    public function aSourceOverTheResourceLimitsIsNeitherReturnedNorQueuedNorCached(string $loader, bool $async): void
    {
        $this->assertRejected($loader, $async, $this->encode('png'), new SourceLimits(maxPixels: 10));
    }

    #[Test]
    public function aRejectedS3SourceLeavesNoTemporaryFile(): void
    {
        $before = \glob(\sys_get_temp_dir().'/co_image_s3_*') ?: [];

        $this->assertRejected('s3', true, \base64_decode(self::GIF, true), new SourceLimits());

        self::assertSame($before, \glob(\sys_get_temp_dir().'/co_image_s3_*') ?: []);
    }

    private function assertAccepted(Response $response, bool $async): void
    {
        if ($async) {
            self::assertSame(200, $response->getStatusCode());
            self::assertCount(1, $this->bus->sent);
        } else {
            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertCount(0, $this->bus->sent);
            self::assertNotSame([], $this->cached());
        }
    }

    private function assertRejected(string $loader, bool $async, string $bytes, SourceLimits $limits): void
    {
        try {
            $response = $this->respond($loader, $async, 'a.src', $bytes, $limits);
            self::fail('The source must be refused, got '.$response->getStatusCode());
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
        }

        self::assertSame([], $this->bus->sent);
        self::assertSame([], $this->cached());
    }

    /**
     * @return list<string>
     */
    private function cached(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->web, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = (string) $file;
        }

        return $files;
    }

    private function respond(string $loaderType, bool $async, string $path, string $bytes, ?SourceLimits $limits = null): Response
    {
        $limits ??= new SourceLimits(formats: ['png', 'webp', 'jpeg', 'svg', 'avif', 'heic']);
        $name = $async ? 'async' : 'sync';
        $filters = new FilterConfiguration([$name => [
            'resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => $async, 'exposed' => false,
            'processors' => [], 'post_processors' => [],
        ]]);

        $mimeTypes = new MimeTypes();
        $data = new DataManager($mimeTypes, $filters, new BinaryMimeTypeGuesser(new FileinfoMimeTypeGuesser()), null, $limits);
        $data->addLoader($this->loader($loaderType, $path, $bytes, $mimeTypes), 'default');

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturn('/_media/test');
        $cache = new CacheManager($filters, $router, new Signer());
        $cache->addResolver(new WebPathResolver(new Filesystem(), new RequestContext(), $this->web, 'media/cache'), 'default');

        $service = new FilterService(
            $data,
            new FilterManager($filters, new ServiceLocator([]), new ServiceLocator([]), new \Imagine\Imagick\Imagine(), $mimeTypes, $limits),
            $cache,
            $filters,
            $this->bus,
        );

        $controller = new class {
            use ImageControllerTrait;

            /**
             * @param array<string, mixed> $config
             */
            public function run(FilterService $service, string $path, string $filter, array $config): Response
            {
                return $this->processAndRespond($service, $path, $filter, $config);
            }
        };

        return $controller->run($service, $path, $name, []);
    }

    private function loader(string $type, string $path, string $bytes, MimeTypes $mimeTypes): LoaderInterface
    {
        if ('stream' === $type) {
            \file_put_contents($this->dir.'/'.$path, $bytes);

            return new StreamLoader('file://'.$this->dir.'/');
        }
        if ('s3' === $type) {
            $storage = $this->createStub(StorageInterface::class);
            $storage->method('download')->willReturnCallback(static function (string $relative, string $target) use ($bytes): void {
                \file_put_contents($target, $bytes);
            });

            return new S3Loader($storage, $mimeTypes);
        }
        \file_put_contents($this->dir.'/'.$path, $bytes);

        return new FileSystemLoader($mimeTypes, new FileSystemLocator(), [$this->dir]);
    }

    private function encode(string $format): string
    {
        try {
            $imagick = new \Imagick();
            $imagick->newImage(40, 30, 'red');
            $imagick->setImageFormat($format);

            return $imagick->getImageBlob();
        } catch (\ImagickException $e) {
            self::markTestSkipped(\sprintf('This ImageMagick cannot encode %s (no delegate): %s', \strtoupper($format), $e->getMessage()));
        }
    }
}
