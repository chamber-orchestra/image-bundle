<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Imagine\Filter;

use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Model\FileBinary;
use Imagine\Image\ImagineInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypes;

/**
 * Header-only: none of these tests needs Imagick or GD.
 */
class SourceFormatTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/image_bundle_format_'.\uniqid();
        \mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private const PNG = "\x89PNG\r\n\x1a\n";

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedByDefault(): iterable
    {
        yield 'png' => [self::PNG.\str_repeat("\0", 30)];
        yield 'jpeg' => ["\xFF\xD8\xFF\xE0".\str_repeat("\0", 30)];
        yield 'webp' => ['RIFF'."\x10\0\0\0".'WEBPVP8 '.\str_repeat("\0", 30)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected(): iterable
    {
        yield 'gif without opt-in 87a' => ['GIF87a'.\str_repeat("\0", 30)];
        yield 'gif without opt-in 89a' => ['GIF89a'.\str_repeat("\0", 30)];
        yield 'tiff little endian' => ["II*\0".\pack('V', 8).\str_repeat("\0", 30)];
        yield 'tiff big endian' => ["MM\0*".\pack('N', 8).\str_repeat("\0", 30)];
        yield 'multipage tiff' => ["II*\0".\pack('V', 8).\pack('v', 0).\pack('V', 10).\pack('v', 0).\pack('V', 0)];
        yield 'bigtiff' => ["II+\0".\pack('v', 8).\pack('v', 0).\pack('P', 16).\str_repeat("\0", 32)];
        yield 'pdf' => ["%PDF-1.7\n".\str_repeat('x', 30)];
        yield 'bmp' => ['BM'.\str_repeat("\0", 40)];
        yield 'psd' => ['8BPS'."\0\x01".\str_repeat("\0", 30)];
        yield 'ico' => ["\0\0\x01\0\x01\0".\str_repeat("\0", 30)];
        yield 'empty' => [''];
        yield 'one byte' => ["\xFF"];
        yield 'truncated png signature' => [\substr(self::PNG, 0, 7)];
        yield 'truncated jpeg' => ["\xFF\xD8"];
        yield 'truncated riff' => ['RIFF'."\x10\0\0\0".'WEB'];
        yield 'riff but not webp' => ['RIFF'."\x10\0\0\0".'WAVE'.\str_repeat("\0", 30)];
        yield 'png-like with bad line ending' => ["\x89PNG\n\x1a\n\r\n".\str_repeat("\0", 30)];
        yield 'gif truncated' => ['GIF8'];
        yield 'gif bad version' => ['GIF88a'.\str_repeat("\0", 30)];
        yield 'text with png word' => ['PNG'];
        yield 'mp4' => ["\0\0\0\x18".'ftypisom'."\0\0\0\0".'isomiso2'];
        yield 'svg-looking text that is not xml' => ['<svg'];
    }

    #[Test]
    #[DataProvider('allowedByDefault')]
    public function defaultFormatsPassForFileAndString(string $bytes): void
    {
        $limits = new SourceLimits(maxBytes: 0, maxPixels: 0, maxFrames: 0);

        $limits->assertAcceptable(new Binary($bytes, 'image/x', 'x'));
        $limits->assertAcceptable(new FileBinary($this->write($bytes), 'image/x', 'x'));
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[DataProvider('rejected')]
    public function otherFormatsAreRejectedForFileAndString(string $bytes): void
    {
        $limits = new SourceLimits(maxBytes: 0, maxPixels: 0, maxFrames: 0);

        foreach ([new Binary($bytes, 'image/png', 'png'), new FileBinary($this->write($bytes, 'a.jpg'), 'image/jpeg', 'jpg')] as $binary) {
            try {
                $limits->assertAcceptable($binary);
                self::fail('The source must be rejected.');
            } catch (UnsupportedSourceFormatException $e) {
                self::assertSame('Source image format is not allowed.', $e->getMessage());
            }
        }
    }

    #[Test]
    public function svgIsAnOptionRefusedByDefaultAndAcceptedWhenEnabled(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';

        foreach ([new Binary($svg, 'image/svg+xml', 'svg'), new FileBinary($this->write($svg), 'image/svg+xml', 'svg')] as $binary) {
            try {
                (new SourceLimits(maxBytes: 0, maxPixels: 0, maxFrames: 0))->assertAcceptable($binary);
                self::fail('svg is not in the default formats');
            } catch (UnsupportedSourceFormatException) {
                $this->addToAssertionCount(1);
            }
            self::assertNotNull((new SourceLimits(maxBytes: 0, maxPixels: 0, maxFrames: 0, formats: ['png', 'webp', 'jpeg', 'svg']))->assertAcceptable($binary));
        }
    }

    #[Test]
    public function gifIsAcceptedOnlyWhenEnabled(): void
    {
        foreach (['GIF87a', 'GIF89a'] as $signature) {
            $gif = $signature.\str_repeat("\0", 30);
            (new SourceLimits(0, 0, 0, [], ['png', 'webp', 'jpeg', 'gif']))->assertAcceptable(new Binary($gif, 'image/gif', 'gif'));
            $this->addToAssertionCount(1);
        }

        $this->expectException(UnsupportedSourceFormatException::class);
        (new SourceLimits(0, 0, 0, [], ['png', 'webp', 'jpeg']))->assertAcceptable(new Binary('GIF89a'.\str_repeat("\0", 30), 'image/gif', 'gif'));
    }

    #[Test]
    public function aNarrowedAllowlistRejectsTheOtherDefaults(): void
    {
        $this->expectException(UnsupportedSourceFormatException::class);
        (new SourceLimits(0, 0, 0, [], ['png']))->assertAcceptable(new Binary("\xFF\xD8\xFF\xE0".\str_repeat("\0", 30), 'image/jpeg', 'jpg'));
    }

    #[Test]
    public function signatureMustAgreeWithTheRealHeaderWhenDimensionsAreChecked(): void
    {
        // PNG signature followed by a JPEG body: a polyglot whose container does not parse as PNG
        $polyglot = self::PNG."\xFF\xD8\xFF\xE0".\str_repeat("\0", 40);

        $this->expectException(\ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException::class);
        (new SourceLimits())->assertAcceptable(new Binary($polyglot, 'image/png', 'png'));
    }

    #[Test]
    #[DataProvider('rejected')]
    public function theFormatCheckRunsBeforeTheDecoderIsCalled(string $bytes): void
    {
        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method(self::anything());

        $manager = new FilterManager(
            new FilterConfiguration(['f' => ['resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false, 'exposed' => false, 'processors' => [], 'post_processors' => [], 'output' => ['format' => 'png']]]),
            new ServiceLocator([]),
            new ServiceLocator([]),
            $imagine,
            new MimeTypes(),
            new SourceLimits(),
        );

        $this->expectException(UnsupportedSourceFormatException::class);
        $manager->applyFilter(new Binary($bytes, 'image/png', 'png'), 'f');
    }

    private function write(string $bytes, string $name = 'src.bin'): string
    {
        \file_put_contents($this->dir.'/'.$name, $bytes);

        return $this->dir.'/'.$name;
    }
}
