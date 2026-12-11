<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Processor;

use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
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

class SourceLimitsIntegrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/image_bundle_limits_'.\uniqid();
        \mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @return iterable<string, array{ImagineInterface}>
     */
    public static function drivers(): iterable
    {
        yield 'imagick' => [new \Imagine\Imagick\Imagine()];
        yield 'gd' => [new \Imagine\Gd\Imagine()];
    }

    #[Test]
    #[DataProvider('drivers')]
    public function pixelBombIsRejectedBeforeDecoding(ImagineInterface $imagine): void
    {
        // 30000x30000 declared, 1-bit scanlines of zeros: a few KB on disk, ~112 MB raw
        $file = $this->pixelBomb(30000, 30000);
        $before = \memory_get_peak_usage(true);

        try {
            $this->manager($imagine)->applyFilter(new FileBinary($file, 'image/png', 'png'), 'f');
            self::fail('The source must be rejected.');
        } catch (SourceLimitExceededException $e) {
            self::assertStringContainsString('30000x30000', $e->getMessage());
        }

        self::assertLessThan(8 * 1024 * 1024, \memory_get_peak_usage(true) - $before);
    }

    #[Test]
    public function pixelBombInMemoryIsRejected(): void
    {
        $binary = new Binary((string) \file_get_contents($this->pixelBomb(30000, 30000)), 'image/png', 'png');

        $this->expectException(SourceLimitExceededException::class);
        $this->manager(new \Imagine\Gd\Imagine())->applyFilter($binary, 'f');
    }

    #[Test]
    public function oversizedBytesAreRejected(): void
    {
        $file = $this->fixture('moonlight_sonata.jpg');

        $this->expectException(SourceLimitExceededException::class);
        $this->expectExceptionMessageMatches('/bytes/');
        $this->manager(new \Imagine\Gd\Imagine(), new SourceLimits(maxBytes: 1000))->applyFilter(new FileBinary($file, 'image/jpeg', 'jpg'), 'f');
    }

    #[Test]
    #[DataProvider('drivers')]
    public function regularJpegAndPngAreAccepted(ImagineInterface $imagine): void
    {
        $manager = $this->manager($imagine);

        foreach (['moonlight_sonata.jpg' => ['image/jpeg', 'jpg'], 'symphony_no_5.png' => ['image/png', 'png']] as $name => [$mime, $format]) {
            $result = $manager->applyFilter(new FileBinary($this->fixture($name), $mime, $format), 'f');
            self::assertNotSame('', $result->getContent());
        }
    }

    #[Test]
    public function animatedGifWithinTheFrameLimitIsAccepted(): void
    {
        $file = $this->animatedGif(5);

        $result = $this->manager(new \Imagine\Imagick\Imagine(), new SourceLimits(maxFrames: 5))
            ->applyFilter(new FileBinary($file, 'image/gif', 'gif'), 'f', ['output' => ['animated' => true, 'format' => 'gif']]);

        self::assertNotSame('', $result->getContent());
    }

    #[Test]
    public function animatedGifOverTheFrameLimitIsRejectedForFileAndString(): void
    {
        $file = $this->animatedGif(6);
        $limits = new SourceLimits(maxFrames: 5);

        foreach ([new FileBinary($file, 'image/gif', 'gif'), new Binary((string) \file_get_contents($file), 'image/gif', 'gif')] as $binary) {
            try {
                $limits->assertAcceptable($binary);
                self::fail('Frame limit not enforced');
            } catch (SourceLimitExceededException $e) {
                self::assertStringContainsString('frames', $e->getMessage());
            }
        }
    }

    #[Test]
    public function frameCountingFollowsGifStructureNotImageBytes(): void
    {
        // A 5-frame GIF is accepted with limit 5 and 1x5 frames count towards the pixel limit
        $file = $this->animatedGif(5);
        (new SourceLimits(maxPixels: 5 * 40 * 40, maxFrames: 5))->assertAcceptable(new FileBinary($file, 'image/gif', 'gif'));

        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxPixels: 5 * 40 * 40 - 1, maxFrames: 5))->assertAcceptable(new FileBinary($file, 'image/gif', 'gif'));
    }

    #[Test]
    public function animatedWebpFrameLimit(): void
    {
        if (!\in_array('WEBP', \Imagick::queryFormats('WEBP'), true)) {
            self::markTestSkipped('Imagick has no WebP support.');
        }

        $imagick = new \Imagick();
        for ($i = 0; $i < 4; ++$i) {
            $frame = new \Imagick();
            $frame->newImage(30, 30, new \ImagickPixel(\sprintf('#%02x0000', $i * 40)));
            $frame->setImageFormat('webp');
            $imagick->addImage($frame);
        }
        $imagick->setImageFormat('webp');
        $file = $this->dir.'/anim.webp';
        $imagick->writeImages($file, true);

        (new SourceLimits(maxFrames: 4))->assertAcceptable(new FileBinary($file, 'image/webp', 'webp'));
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxFrames: 3))->assertAcceptable(new FileBinary($file, 'image/webp', 'webp'));
    }

    #[Test]
    public function avifIsAcceptedWhenTheBackendCanWriteIt(): void
    {
        if (!\function_exists('imageavif')) {
            self::markTestSkipped('GD has no AVIF support.');
        }

        $image = \imagecreatetruecolor(32, 32);
        $file = $this->dir.'/a.avif';
        \imageavif($image, $file);

        (new SourceLimits())->assertAcceptable(new FileBinary($file, 'image/avif', 'avif'));
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxPixels: 1000))->assertAcceptable(new FileBinary($file, 'image/avif', 'avif'));
    }

    #[Test]
    public function unknownFormatIsRejected(): void
    {
        $file = $this->dir.'/x.png';
        \file_put_contents($file, 'not an image');

        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits())->assertAcceptable(new FileBinary($file, 'image/png', 'png'));
    }

    #[Test]
    public function limitsOfZeroDisableTheChecks(): void
    {
        $file = $this->pixelBomb(30000, 30000);

        (new SourceLimits(0, 0, 0))->assertAcceptable(new FileBinary($file, 'image/png', 'png'));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function imagickResourceLimitsAreApplied(): void
    {
        $previous = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_AREA);
        try {
            (new SourceLimits(imagick: ['area' => 12_345_678]))->applyBackendLimits(new \Imagine\Imagick\Imagine());
            self::assertEquals(12_345_678, \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_AREA));
        } finally {
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_AREA, $previous);
        }
    }

    /**
     * @param list<array{0: int, 1: int}> $pages
     */
    private static function tiff(array $pages, bool $big = false, bool $loop = false): string
    {
        $e = $big ? 'N' : 'V';
        $s = $big ? 'n' : 'v';
        $out = ($big ? 'MM' : 'II').\pack($s, 42).\pack($e, 8);
        foreach ($pages as $i => [$w, $h]) {
            $next = $i + 1 < \count($pages) ? \strlen($out) + 2 + 24 + 4 : ($loop ? 8 : 0);
            $out .= \pack($s, 2)
                .\pack($s, 256).\pack($s, 4).\pack($e, 1).\pack($e, $w)
                .\pack($s, 257).\pack($s, 4).\pack($e, 1).\pack($e, $h)
                .\pack($e, $next);
        }

        return $out;
    }

    /**
     * @return iterable<string, array{string, SourceLimits, ?string}>
     */
    public static function tiffCases(): iterable
    {
        foreach ([false, true] as $big) {
            $n = $big ? 'BE ' : 'LE ';
            yield $n.'two pages, maxFrames=1' => [self::tiff([[1, 1], [1, 1]], $big), new SourceLimits(maxFrames: 1, maxPixels: 0), 'frames'];
            yield $n.'sum of pixels' => [self::tiff([[10, 10], [10, 10]], $big), new SourceLimits(maxPixels: 199), 'pixels'];
            yield $n.'small first, large second' => [self::tiff([[1, 1], [1000, 1000]], $big), new SourceLimits(maxPixels: 500_000), 'pixels'];
            yield $n.'single page' => [self::tiff([[10, 10]], $big), new SourceLimits(maxFrames: 1, maxPixels: 100), null];
            yield $n.'exact sum boundary' => [self::tiff([[10, 10], [5, 4]], $big), new SourceLimits(maxPixels: 120), null];
            yield $n.'frames only' => [self::tiff([[1, 1], [1, 1], [1, 1]], $big), new SourceLimits(maxFrames: 2, maxPixels: 0), 'frames'];
        }
        $ok = self::tiff([[1, 1], [1, 1]]);
        yield 'cyclic IFD' => [self::tiff([[1, 1], [1, 1]], false, true), new SourceLimits(maxFrames: 0, maxPixels: 1_000_000), 'corrupt'];
        yield 'truncated IFD' => [\substr($ok, 0, 30), new SourceLimits(), 'corrupt'];
        yield 'offset past end' => [\substr($ok, 0, 4).\pack('V', 100_000), new SourceLimits(), 'corrupt'];
        yield 'offset into header' => [\substr($ok, 0, 4).\pack('V', 2), new SourceLimits(), 'corrupt'];
        yield 'missing dimension tags' => ["II*\0".\pack('V', 8).\pack('v', 0).\pack('V', 0), new SourceLimits(), 'corrupt'];
        yield 'huge dimensions overflow' => [self::tiff([[0xFFFFFFFF, 0xFFFFFFFF], [0xFFFFFFFF, 0xFFFFFFFF]]), new SourceLimits(), 'pixels'];
        yield 'BigTIFF rejected' => ["II+\0".\pack('v', 8).\pack('v', 0).\pack('P', 16).\str_repeat("\0", 32), new SourceLimits(), 'bigtiff'];
        yield 'SubIFD rejected' => ["II*\0".\pack('V', 8).\pack('v', 3)
            .\pack('vvVV', 256, 4, 1, 1).\pack('vvVV', 257, 4, 1, 1).\pack('vvVV', 330, 4, 1, 200).\pack('V', 0), new SourceLimits(), 'subifd'];
    }

    #[Test]
    #[DataProvider('tiffCases')]
    public function tiffPagesAreCountedFromHeadersOnly(string $tiff, SourceLimits $limits, ?string $reason): void
    {
        $file = $this->dir.'/t.tif';
        \file_put_contents($file, $tiff);
        foreach ([new FileBinary($file, 'image/tiff', 'tiff'), new Binary($tiff, 'image/tiff', 'tiff')] as $binary) {
            try {
                $limits->assertAcceptable($binary);
                self::assertNull($reason, 'The source must be rejected.');
            } catch (SourceLimitExceededException $e) {
                self::assertNotNull($reason, $e->getMessage());
            }
        }
    }

    #[Test]
    public function multipageTiffIsRejectedBeforeTheDecoderIsCalled(): void
    {
        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method(self::anything());

        $this->expectException(SourceLimitExceededException::class);
        $this->manager($imagine, new SourceLimits(maxFrames: 1))
            ->applyFilter(new Binary(self::tiff([[1, 1], [1, 1]]), 'image/tiff', 'tiff'), 'f');
    }

    private function manager(ImagineInterface $imagine, ?SourceLimits $limits = null): FilterManager
    {
        $config = new FilterConfiguration(['f' => [
            'resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false,
            'exposed' => false, 'processors' => [], 'post_processors' => [], 'output' => ['format' => 'png'],
        ]]);

        return new FilterManager($config, new ServiceLocator([]), new ServiceLocator([]), $imagine, new MimeTypes(), $limits ?? new SourceLimits());
    }

    private function pixelBomb(int $w, int $h): string
    {
        $chunk = static fn (string $t, string $d): string => \pack('N', \strlen($d)).$t.$d.\pack('N', \crc32($t.$d));
        $ctx = \deflate_init(\ZLIB_ENCODING_DEFLATE);
        $row = \str_repeat("\0", 1 + \intdiv($w + 7, 8));
        $z = '';
        for ($y = 0; $y < $h; $y += 1000) {
            $rows = \min(1000, $h - $y);
            $z .= \deflate_add($ctx, \str_repeat($row, $rows), $y + $rows >= $h ? \ZLIB_FINISH : \ZLIB_NO_FLUSH);
        }
        $file = $this->dir.'/bomb.png';
        \file_put_contents($file, "\x89PNG\r\n\x1a\n".$chunk('IHDR', \pack('NNCCCCC', $w, $h, 1, 0, 0, 0, 0)).$chunk('IDAT', $z).$chunk('IEND', ''));

        return $file;
    }

    private function animatedGif(int $frames): string
    {
        $gif = new \Imagick();
        for ($i = 0; $i < $frames; ++$i) {
            $frame = new \Imagick();
            $frame->newImage(40, 40, new \ImagickPixel(\sprintf('#%02x%02x00', $i * 40, 255 - $i * 40)));
            $frame->setImageFormat('gif');
            $frame->setImageDelay(10);
            $gif->addImage($frame);
        }
        $gif->setImageFormat('gif');
        $file = $this->dir.'/anim.gif';
        $gif->writeImages($file, true);

        return $file;
    }

    private function fixture(string $name): string
    {
        return __DIR__.'/../../Fixtures/'.$name;
    }
}
