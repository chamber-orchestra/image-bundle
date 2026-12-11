<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Processor;

use ChamberOrchestra\ImageBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Model\FileBinary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypes;

/**
 * Real decodes of SVG, AVIF and HEIC sources through Imagick; skipped with a reason when the host ImageMagick lacks the delegate.
 */
class SvgAvifHeicDecodeTest extends TestCase
{
    /** SVG is an option: the tests that exercise it enable it the way an application does. */
    private const array FORMATS = ['png', 'webp', 'jpeg', 'svg', 'avif', 'heic'];

    private string $dir;

    protected function setUp(): void
    {
        if (!\class_exists(\Imagick::class)) {
            self::markTestSkipped('ext-imagick is not installed.');
        }
        $this->dir = \sys_get_temp_dir().'/image_bundle_decode_'.\uniqid();
        \mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            (new Filesystem())->remove($this->dir);
        }
    }

    #[Test]
    public function aRealAvifPassesTheChecksAndDecodesToTheDeclaredSize(): void
    {
        $bytes = $this->encode('avif', 40, 30);

        $limits = new SourceLimits(maxPixels: 40 * 30, formats: self::FORMATS);
        self::assertNull($limits->assertAcceptable(new Binary($bytes, 'image/avif', 'avif')));
        \file_put_contents($this->dir.'/a.avif', $bytes);
        self::assertNull($limits->assertAcceptable(new FileBinary($this->dir.'/a.avif', 'image/avif', 'avif')));

        $image = (new \Imagine\Imagick\Imagine())->load($bytes);
        self::assertSame([40, 30], [$image->getSize()->getWidth(), $image->getSize()->getHeight()]);

        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxPixels: 40 * 30 - 1, formats: self::FORMATS))->assertAcceptable(new Binary($bytes, 'image/avif', 'avif'));
    }

    #[Test]
    public function aRealHeicPassesTheChecks(): void
    {
        $bytes = $this->encode('heic', 40, 30);

        self::assertNull((new SourceLimits(maxPixels: 40 * 30, formats: self::FORMATS))->assertAcceptable(new Binary($bytes, 'image/heic', 'heic')));
        $image = (new \Imagine\Imagick\Imagine())->load($bytes);
        self::assertSame([40, 30], [$image->getSize()->getWidth(), $image->getSize()->getHeight()]);
    }

    #[Test]
    public function theRasterisedSizeIsTheMeasuredSizeWhateverTheViewBoxSays(): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        foreach ([['width="40" viewBox="0 0 50 60"', 40, 60], ['height="40" viewBox="0 0 50 60"', 50, 40], ['width="10pt" height="10pt"', 14, 14], ['width="2em" height="2em"', 32, 32]] as [$attributes, $w, $h]) {
            $clean = (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary('<svg xmlns="http://www.w3.org/2000/svg" '.$attributes.'><rect width="3" height="3"/></svg>', 'image/svg+xml', 'svg'));
            $size = (new \Imagine\Imagick\Imagine())->load((string) $clean)->getSize();

            self::assertSame([$w, $h], [$size->getWidth(), $size->getHeight()], $attributes);
        }

        // the reviewer's case: ImageMagick would have rendered 16000x16000 from the 16000x160 that was measured
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary('<svg xmlns="http://www.w3.org/2000/svg" width="16000" viewBox="0 0 1600000 16000"/>', 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function anAcceptedSvgIsRasterisedToTheDeclaredSizeThroughTheFilterManager(): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        $svg = '<?xml version="1.0"?><!-- c --><svg xmlns="http://www.w3.org/2000/svg" width="60" height="40" viewBox="0 0 60 40"><rect width="60" height="40" fill="#f00"/></svg>';
        $manager = new FilterManager(
            new FilterConfiguration(['f' => ['resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false, 'exposed' => false, 'processors' => [], 'post_processors' => [], 'output' => ['format' => 'png']]]),
            new ServiceLocator([]),
            new ServiceLocator([]),
            new \Imagine\Imagick\Imagine(),
            new MimeTypes(),
            new SourceLimits(formats: self::FORMATS),
        );

        foreach ([new Binary($svg, 'image/svg+xml', 'svg'), new FileBinary($this->write($svg), 'image/svg+xml', 'svg')] as $binary) {
            $out = $manager->applyFilter($binary, 'f');
            $info = \getimagesizefromstring($out->getContent());
            self::assertIsArray($info);
            self::assertSame([60, 40, \IMAGETYPE_PNG], [$info[0], $info[1], $info[2]]);
        }
    }

    /**
     * @return iterable<string, array{bool}> from a file / from a string
     */
    public static function sources(): iterable
    {
        yield 'string' => [false];
        yield 'file' => [true];
    }

    private function manager(?string $format = null): FilterManager
    {
        return new FilterManager(
            new FilterConfiguration(['f' => ['resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false, 'exposed' => false, 'processors' => [], 'post_processors' => [], 'output' => null === $format ? [] : ['format' => $format]]]),
            new ServiceLocator([]),
            new ServiceLocator([]),
            new \Imagine\Imagick\Imagine(),
            new MimeTypes(),
            new SourceLimits(formats: self::FORMATS),
        );
    }

    private function svgBinary(string $svg, bool $file): Binary|FileBinary
    {
        return $file ? new FileBinary($this->write($svg), 'image/svg+xml', 'svg') : new Binary($svg, 'image/svg+xml', 'svg');
    }

    #[Test]
    #[DataProvider('sources')]
    public function anSvgSourceWithoutAnOutputFormatYieldsAPng(bool $file): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        $out = $this->manager()->applyFilter($this->svgBinary('<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"><rect width="30" height="20" fill="#f00"/></svg>', $file), 'f');

        self::assertSame('png', $out->getFormat());
        self::assertSame('image/png', $out->getMimeType());
        self::assertStringStartsWith("\x89PNG", $out->getContent());
    }

    #[Test]
    #[DataProvider('sources')]
    public function anSvgOutputFormatIsRefusedForEverySource(bool $file): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        $this->expectException(InvalidArgumentException::class);
        $this->manager('svg')->applyFilter($this->svgBinary('<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"/>', $file), 'f');
    }

    #[Test]
    public function aRasterOutputFormatIsKeptForAnSvgSource(): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        $out = $this->manager('jpeg')->applyFilter($this->svgBinary('<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"/>', false), 'f');
        self::assertSame('jpeg', $out->getFormat());
        self::assertStringStartsWith("\xFF\xD8", $out->getContent());
    }

    #[Test]
    #[DataProvider('sources')]
    public function aSourceThatPassesTheChecksButCannotBeDecodedIsNotProcessable(bool $file): void
    {
        if ([] === \Imagick::queryFormats('SVG')) {
            self::markTestSkipped('This ImageMagick has no SVG coder.');
        }

        // accepted by the inspector (a fragment reference), refused by ImageMagick while it loads
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"><g id="a"><image href="#a" width="3" height="3"/></g></svg>';
        try {
            $this->manager()->applyFilter($this->svgBinary($svg, $file), 'f');
            self::fail('ImageMagick was expected to fail on this document.');
        } catch (UnsupportedSourceFormatException $e) {
            self::assertSame('Source image format is not allowed.', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        }
    }

    #[Test]
    public function aCorruptRasterThatPassesTheHeaderChecksIsNotProcessable(): void
    {
        $chunk = static fn (string $t, string $d): string => \pack('N', \strlen($d)).$t.$d.\pack('N', \crc32($t.$d));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', \pack('NNCCCCC', 4, 4, 8, 0, 0, 0, 0)).$chunk('IDAT', 'not a zlib stream').$chunk('IEND', '');

        foreach ([new Binary($png, 'image/png', 'png'), new FileBinary($this->write($png), 'image/png', 'png')] as $binary) {
            try {
                $this->manager('png')->applyFilter($binary, 'f');
                self::fail('A corrupt PNG must not decode.');
            } catch (UnsupportedSourceFormatException $e) {
                self::assertNotNull($e->getPrevious());
            }
        }
    }

    private function encode(string $format, int $w, int $h): string
    {
        try {
            $imagick = new \Imagick();
            $imagick->newImage($w, $h, 'red');
            $imagick->setImageFormat($format);

            return $imagick->getImageBlob();
        } catch (\ImagickException $e) {
            self::markTestSkipped(\sprintf('This ImageMagick cannot encode %s (no delegate): %s', \strtoupper($format), $e->getMessage()));
        }
    }

    private function write(string $bytes): string
    {
        \file_put_contents($this->dir.'/a.svg', $bytes);

        return $this->dir.'/a.svg';
    }
}
