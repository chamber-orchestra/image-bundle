<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Binary\Loader;

use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\ImageBundle\Binary\FileBinaryInterface;
use ChamberOrchestra\ImageBundle\Binary\Loader\S3Loader;
use ChamberOrchestra\ImageBundle\Controller\ImageControllerTrait;
use ChamberOrchestra\ImageBundle\Exception\NotLoadableException;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Model\TemporaryFileBinary;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mime\MimeTypesInterface;

#[AllowMockObjectsWithoutExpectations]
class S3LoaderTemporaryFileTest extends TestCase
{
    private ?string $tempFile = null;

    #[Test]
    public function sourceIsHandedOverAsTemporaryFileNotAsPhpString(): void
    {
        $loader = $this->loader(\str_repeat('x', 20 * 1024 * 1024), 'image/jpeg');
        $before = \memory_get_peak_usage();

        $binary = $loader->find('scores/big.jpg');

        self::assertInstanceOf(FileBinaryInterface::class, $binary);
        self::assertNotInstanceOf(Binary::class, $binary);
        self::assertFileExists($binary->getPath());
        self::assertSame(20 * 1024 * 1024, \filesize($binary->getPath()));
        // the 20 MB payload is never copied into a PHP string by the loader
        self::assertLessThan(2 * 1024 * 1024, \memory_get_peak_usage() - $before);
    }

    #[Test]
    public function temporaryFileLivesWithTheBinaryAndIsRemovedWithIt(): void
    {
        $binary = $this->loader('data', 'image/jpeg')->find('a.jpg');
        \assert($binary instanceof TemporaryFileBinary);
        $path = $binary->getPath();

        self::assertFileExists($path);
        unset($binary);
        self::assertFileDoesNotExist($path);
    }

    #[Test]
    public function temporaryFileIsRemovedWhenMimeCannotBeDetermined(): void
    {
        try {
            $this->loader('data', null)->find('a.jpg');
            self::fail('NotLoadableException expected');
        } catch (NotLoadableException) {
        }

        self::assertNotNull($this->tempFile);
        self::assertFileDoesNotExist($this->tempFile);
    }

    #[Test]
    public function temporaryFileIsRemovedWhenDownloadFailsHalfway(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->method('download')->willReturnCallback(function (string $path, string $tempFile): void {
            $this->tempFile = $tempFile;
            \file_put_contents($tempFile, 'partial');

            throw new \RuntimeException('connection reset');
        });

        try {
            (new S3Loader($storage, $this->createMock(MimeTypesInterface::class)))->find('a.jpg');
            self::fail('NotLoadableException expected');
        } catch (NotLoadableException) {
        }

        self::assertNotNull($this->tempFile);
        self::assertFileDoesNotExist($this->tempFile);
    }

    #[Test]
    public function responseKeepsTheTemporaryFileUntilItIsDestroyed(): void
    {
        $binary = $this->loader('image-bytes', 'image/jpeg')->find('a.jpg');
        $path = $binary->getPath();
        $controller = new class {
            use ImageControllerTrait;

            public function respond(\ChamberOrchestra\ImageBundle\Binary\BinaryInterface $binary): \Symfony\Component\HttpFoundation\Response
            {
                return $this->respondWithSourceBinary($binary);
            }
        };

        $response = $controller->respond($binary);
        // the loader/service/FilterResult references are gone by the time the response is sent
        unset($binary);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertFileExists($path);
        \ob_start();
        $response->sendContent();
        self::assertSame('image-bytes', \ob_get_clean());

        unset($response);
        self::assertFileDoesNotExist($path);
    }

    private function loader(string $content, ?string $mime): S3Loader
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->method('download')->willReturnCallback(function (string $path, string $tempFile) use ($content): void {
            $this->tempFile = $tempFile;
            \file_put_contents($tempFile, $content);
        });

        $mimeTypes = $this->createMock(MimeTypesInterface::class);
        $mimeTypes->method('guessMimeType')->willReturn($mime);
        $mimeTypes->method('getExtensions')->willReturn(['jpg']);

        return new S3Loader($storage, $mimeTypes);
    }
}
