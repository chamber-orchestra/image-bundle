<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Imagine\Data;

use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Binary\BinaryMimeTypeGuesser;
use ChamberOrchestra\ImageBundle\Binary\Loader\LoaderInterface;
use ChamberOrchestra\ImageBundle\Exception\NotLoadableException;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Model\TemporaryFileBinary;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\MimeTypesInterface;
use Tests\Unit\Imagine\Filter\IsoBmffSourceTest;

#[AllowMockObjectsWithoutExpectations]
class DataManagerTest extends TestCase
{
    private MimeTypesInterface $mimeTypes;
    private FilterConfiguration $filterConfig;
    private BinaryMimeTypeGuesser $contentGuesser;

    protected function setUp(): void
    {
        $this->mimeTypes = $this->createMock(MimeTypesInterface::class);
        $this->filterConfig = $this->createMock(FilterConfiguration::class);
        $this->contentGuesser = $this->createMock(BinaryMimeTypeGuesser::class);
    }

    #[Test]
    public function findReturnsBinaryWhenLoaderReturnsBinaryInterface(): void
    {
        $binary = $this->makeImageBinary();

        $manager = $this->managerLoading($binary);

        self::assertSame($binary, $manager->find('thumbnail', 'photo.png'));
    }

    #[Test]
    public function findWrapsBinaryStringInBinaryObjectUsingContentGuesser(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->method('find')->willReturn(self::png());

        // contentGuesser (BinaryMimeTypeGuesser) is used for raw content — not MimeTypes
        $this->contentGuesser->method('guessMimeType')->willReturn('image/png');
        $this->mimeTypes->method('getExtensions')->willReturn(['png']);
        $this->filterConfig->method('get')->willReturn(['loader' => 'default', 'default_image' => null]);

        $manager = $this->makeManager();
        $manager->addLoader($loader, 'default');

        $result = $manager->find('thumbnail', 'photo.png');

        self::assertInstanceOf(BinaryInterface::class, $result);
        self::assertSame('image/png', $result->getMimeType());
    }

    #[Test]
    public function findThrowsNotLoadableWhenContentGuesserReturnsNull(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->method('find')->willReturn('unidentifiable-bytes');

        $this->contentGuesser->method('guessMimeType')->willReturn(null);
        $this->filterConfig->method('get')->willReturn(['loader' => 'default', 'default_image' => null]);

        $manager = $this->makeManager();
        $manager->addLoader($loader, 'default');

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/could not be determined/i');

        $manager->find('thumbnail', 'photo.bin');
    }

    #[Test]
    public function getLoaderThrowsForUnknownLoader(): void
    {
        $this->filterConfig->method('get')->willReturn(['loader' => 'nonexistent', 'default_image' => null]);

        $manager = $this->makeManager();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Could not find data loader/');

        $manager->getLoader('thumbnail');
    }

    #[Test]
    public function addLoadersRegistersMultipleLoaders(): void
    {
        $loaderA = $this->createMock(LoaderInterface::class);
        $loaderA->method('getName')->willReturn('loader_a');
        $loaderA->method('find')->willReturn($this->makeImageBinary());

        $loaderB = $this->createMock(LoaderInterface::class);
        $loaderB->method('getName')->willReturn('loader_b');

        $this->filterConfig->method('get')->willReturn(['loader' => 'loader_a', 'default_image' => null]);

        $manager = $this->makeManager();
        $manager->addLoaders([$loaderA, $loaderB]);

        $result = $manager->find('thumbnail', 'photo.jpg');

        self::assertSame('image/png', $result->getMimeType());
    }

    #[Test]
    public function getDefaultImageUrlReturnsFilterSpecificDefault(): void
    {
        $this->filterConfig->method('get')->willReturn([
            'default_image' => '/images/filter-default.png',
            'loader' => 'default',
        ]);

        $manager = $this->makeManager(globalDefault: '/images/global-default.png');

        self::assertSame('/images/filter-default.png', $manager->getDefaultImageUrl('thumbnail'));
    }

    #[Test]
    public function getDefaultImageUrlFallsBackToGlobalDefault(): void
    {
        $this->filterConfig->method('get')->willReturn([
            'default_image' => null,
            'loader' => 'default',
        ]);

        $manager = $this->makeManager(globalDefault: '/images/global-default.png');

        self::assertSame('/images/global-default.png', $manager->getDefaultImageUrl('thumbnail'));
    }

    #[Test]
    public function getDefaultImageUrlReturnsNullWhenNoDefaultConfigured(): void
    {
        $this->filterConfig->method('get')->willReturn([
            'default_image' => null,
            'loader' => 'default',
        ]);

        $manager = $this->makeManager();

        self::assertNull($manager->getDefaultImageUrl('thumbnail'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedByDefault(): iterable
    {
        yield 'gif' => [\base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true)];
        yield 'tiff' => ["II*\0\x08\0\0\0\0\0"];
        yield 'bmp' => ['BM'.\str_repeat("\0", 60)];
        yield 'html' => ['<html><body>x</body></html>'];
        yield 'svg is opt-in' => ['<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'];
    }

    #[Test]
    #[DataProvider('refusedByDefault')]
    public function findRefusesSourcesOutsideThePolicyWhateverTheDeclaredMime(string $bytes): void
    {
        // the declared (even allow-listed) MIME type is not what decides: the content is
        $manager = $this->managerLoading(new Binary($bytes, 'image/png', 'png'));

        $this->expectException(UnsupportedSourceFormatException::class);
        $manager->find('thumbnail', 'a.png');
    }

    #[Test]
    public function findAcceptsHeicAndHeif(): void
    {
        foreach (['image/heic', 'image/heif'] as $mime) {
            $binary = new Binary(IsoBmffSourceTest::heic(), $mime, 'heic');

            self::assertSame($binary, $this->managerLoading($binary)->find('thumbnail', 'a.heic'));
        }
    }

    #[Test]
    public function findAcceptsAnExplicitlyAllowedGif(): void
    {
        $gif = new Binary(\base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true), 'image/gif', 'gif');

        self::assertSame($gif, $this->managerLoading($gif, new SourceLimits(formats: ['png', 'gif']))->find('thumbnail', 'a.gif'));
    }

    #[Test]
    public function findReturnsTheSanitisedSvgNotTheOriginal(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><!-- original-only comment --><rect width="4" height="4"/></svg>';

        $result = $this->managerLoading(new Binary($svg, 'image/svg+xml', 'svg'), new SourceLimits(formats: ['png', 'svg']))->find('thumbnail', 'a.svg');

        self::assertSame('image/svg+xml', $result->getMimeType());
        self::assertStringNotContainsString('original-only', $result->getContent());
        self::assertStringContainsString('rect', $result->getContent());
    }

    #[Test]
    public function findRefusesASourceOverTheResourceLimits(): void
    {
        $manager = $this->managerLoading($this->makeImageBinary(), new SourceLimits(maxBytes: 10));

        $this->expectException(SourceLimitExceededException::class);
        $manager->find('thumbnail', 'a.png');
    }

    #[Test]
    public function aRefusedTemporarySourceIsRemoved(): void
    {
        $loader = new class implements LoaderInterface {
            public string $file = '';

            public function find(string $path): BinaryInterface
            {
                $this->file = (string) \tempnam(\sys_get_temp_dir(), 'co_dm_test');
                \file_put_contents($this->file, "II*\0\x08\0\0\0\0\0");

                return new TemporaryFileBinary($this->file, 'image/tiff', 'tiff');
            }

            public function getName(): string
            {
                return 'default';
            }
        };
        $this->filterConfig->method('get')->willReturn(['loader' => 'default', 'default_image' => null]);
        $manager = $this->makeManager();
        $manager->addLoader($loader, 'default');

        try {
            $manager->find('thumbnail', 'a.tiff');
            self::fail('A TIFF is not an allowed source.');
        } catch (UnsupportedSourceFormatException $e) {
            unset($e);
        }

        self::assertNotSame('', $loader->file);
        self::assertFileDoesNotExist($loader->file);
    }

    private function managerLoading(BinaryInterface $binary, ?SourceLimits $limits = null): DataManager
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->method('find')->willReturn($binary);
        $this->filterConfig->method('get')->willReturn(['loader' => 'default', 'default_image' => null]);

        $manager = new DataManager($this->mimeTypes, $this->filterConfig, $this->contentGuesser, null, $limits ?? new SourceLimits());
        $manager->addLoader($loader, 'default');

        return $manager;
    }

    private static function png(): string
    {
        return \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    private function makeManager(?string $globalDefault = null): DataManager
    {
        return new DataManager($this->mimeTypes, $this->filterConfig, $this->contentGuesser, $globalDefault);
    }

    private function makeImageBinary(): BinaryInterface
    {
        return new Binary(self::png(), 'image/png', 'png');
    }
}
