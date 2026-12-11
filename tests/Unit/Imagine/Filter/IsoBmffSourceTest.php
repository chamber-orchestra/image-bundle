<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Imagine\Filter;

use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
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
 * AVIF and HEIC by hand-built ISO-BMFF headers: none of these tests needs Imagick.
 */
class IsoBmffSourceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/image_bundle_isobmff_'.\uniqid();
        \mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public static function box(string $type, string $payload, ?int $size = null): string
    {
        return \pack('N', $size ?? 8 + \strlen($payload)).$type.$payload;
    }

    /**
     * @param list<string> $compatible
     */
    public static function ftyp(string $major, array $compatible = []): string
    {
        return self::box('ftyp', $major."\0\0\0\0".\implode('', $compatible));
    }

    public static function ispe(int $w, int $h): string
    {
        return self::box('ispe', \pack('NNN', 0, $w, $h));
    }

    /**
     * @param list<string> $properties
     */
    public static function meta(array $properties): string
    {
        return self::box('meta', "\0\0\0\0".self::box('iprp', self::box('ipco', \implode('', $properties))));
    }

    public static function avif(int $w = 100, int $h = 50): string
    {
        return self::ftyp('avif', ['avif', 'mif1', 'miaf']).self::meta([self::box('pixi', "\0\0\0\0\x03\x08\x08\x08"), self::ispe($w, $h)]).self::box('mdat', 'x');
    }

    public static function heic(int $w = 100, int $h = 50): string
    {
        return self::ftyp('heic', ['mif1', 'heic']).self::meta([self::ispe($w, $h)]).self::box('mdat', 'x');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function accepted(): iterable
    {
        yield 'avif' => [self::avif(), 5000];
        yield 'heic' => [self::heic(), 5000];
        yield 'avif exact boundary' => [self::avif(100, 50), 5000];
        yield 'heic exact boundary' => [self::heic(50, 100), 5000];
        yield 'heic with mif1 major' => [self::ftyp('mif1', ['heic']).self::meta([self::ispe(10, 10)]), 100];
        yield 'avif with mif1 major' => [self::ftyp('mif1', ['avif']).self::meta([self::ispe(10, 10)]), 100];
        yield 'heix and hevc brands' => [self::ftyp('heix', ['hevc', 'mif1']).self::meta([self::ispe(10, 10)]), 100];
        yield 'smaller thumbnail ispe does not lower the figure' => [self::ftyp('avif').self::meta([self::ispe(1, 1), self::ispe(100, 50), self::ispe(3, 3)]), 5000];
        yield 'unknown compatible brands are ignored' => [self::ftyp('avif', ['miaf', 'MA1B', 'xxxx']).self::meta([self::ispe(10, 10)]), 100];
        yield 'mdat with size 0 runs to the end' => [self::ftyp('avif').self::meta([self::ispe(10, 10)]).self::box('mdat', 'abcdef', 0), 100];
        yield 'meta with size 0 runs to the end' => [self::ftyp('heic').self::box('meta', "\0\0\0\0".self::box('iprp', self::box('ipco', self::ispe(10, 10))), 0), 100];
        yield '64-bit box size' => [self::ftyp('avif').self::meta([self::ispe(10, 10)]).\pack('N', 1).'mdat'.\pack('J', 20).'abcd', 100];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wrongFormat(): iterable
    {
        yield 'mp4 isom' => [self::ftyp('isom', ['isom', 'iso2', 'mp41']).self::meta([self::ispe(10, 10)])];
        yield 'mp4 mp42' => [self::ftyp('mp42', ['mp42']).self::meta([self::ispe(10, 10)])];
        yield 'quicktime' => [self::ftyp('qt  ', ['qt  ']).self::meta([self::ispe(10, 10)])];
        yield 'isom major with an avif compatible brand' => [self::ftyp('isom', ['avif']).self::meta([self::ispe(10, 10)])];
        yield 'avif and heic brands together' => [self::ftyp('avif', ['heic', 'mif1']).self::meta([self::ispe(10, 10)])];
        yield 'heic major with an avif compatible brand' => [self::ftyp('heic', ['avif']).self::meta([self::ispe(10, 10)])];
        yield 'generic mif1 only' => [self::ftyp('mif1', ['mif1', 'miaf']).self::meta([self::ispe(10, 10)])];
        yield 'generic msf1 only' => [self::ftyp('msf1', ['mif1']).self::meta([self::ispe(10, 10)])];
        yield 'avis sequence' => [self::ftyp('avis', ['avif', 'avis']).self::meta([self::ispe(10, 10)])];
        yield 'heic with msf1 sequence brand' => [self::ftyp('heic', ['msf1']).self::meta([self::ispe(10, 10)])];
        yield 'ftyp too short' => [self::box('ftyp', 'avif')];
        yield 'ftyp brand list not a multiple of 4' => [self::box('ftyp', "avif\0\0\0\0avi")];
        yield 'ftyp with size 0' => [self::box('ftyp', "avif\0\0\0\0avif", 0).self::meta([self::ispe(10, 10)])];
        yield 'ftyp with 64-bit size' => [\pack('N', 1).'ftyp'.\pack('J', 28)."avif\0\0\0\0avif".self::meta([self::ispe(10, 10)])];
        yield 'ftyp larger than the file' => [self::box('ftyp', "avif\0\0\0\0avif", 5000)];
        yield 'ftyp not first' => [self::box('free', 'xxxx').self::avif()];
        yield 'truncated before the brands' => [\substr(self::avif(), 0, 14)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenStructure(): iterable
    {
        $ftyp = self::ftyp('avif', ['mif1']);
        $ipco = self::box('ipco', self::ispe(10, 10));

        yield 'ftyp only' => [$ftyp];
        yield 'missing ispe' => [$ftyp.self::meta([self::box('pixi', "\0\0\0\0\x03\x08\x08\x08")])];
        yield 'no meta' => [$ftyp.self::box('mdat', 'xxxx')];
        yield 'no iprp' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('hdlr', \str_repeat("\0", 20)))];
        yield 'no ipco' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('iprp', self::box('free', 'xxxx')))];
        yield 'ispe outside ipco' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('iprp', self::ispe(10, 10)))];
        yield 'two meta boxes' => [$ftyp.self::meta([self::ispe(10, 10)]).self::meta([self::ispe(10, 10)])];
        yield 'moov (sequence data)' => [$ftyp.self::meta([self::ispe(10, 10)]).self::box('moov', 'xxxxxxxx')];
        yield 'ispe with zero width' => [$ftyp.self::meta([self::ispe(0, 10)])];
        yield 'ispe with zero height' => [$ftyp.self::meta([self::ispe(10, 0)])];
        yield 'ispe with a version' => [$ftyp.self::meta([self::box('ispe', \pack('NNN', 1, 10, 10))])];
        yield 'ispe too short' => [$ftyp.self::meta([self::box('ispe', \pack('NN', 0, 10))])];
        yield 'truncated inside ispe' => [\substr($ftyp.self::meta([self::ispe(10, 10)]), 0, -4)];
        yield 'truncated inside meta' => [\substr($ftyp.self::meta([self::ispe(10, 10)]), 0, \strlen($ftyp) + 20)];
        yield 'truncated box header' => [$ftyp.\pack('N', 100).'me'];
        yield 'meta size beyond the end' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('iprp', $ipco), 5000)];
        yield 'meta size 4 gigabytes' => [$ftyp.self::box('meta', "\0\0\0\0", 0xFFFFFFFF)];
        yield 'inner box size beyond its parent' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('iprp', self::box('ipco', self::ispe(10, 10), 4000)))];
        yield 'box size smaller than its header' => [$ftyp.self::box('meta', "\0\0\0\0\0\0\0\x04free")];
        yield 'box size 4' => [$ftyp.\pack('N', 4).'free'.self::meta([self::ispe(10, 10)])];
        yield '64-bit size of 2^63 and over' => [$ftyp.\pack('N', 1).'free'.\pack('J', -1).self::meta([self::ispe(10, 10)])];
        yield '64-bit size beyond the end' => [$ftyp.\pack('N', 1).'free'.\pack('J', 1 << 40).self::meta([self::ispe(10, 10)])];
        yield '64-bit size PHP_INT_MAX' => [$ftyp.\pack('N', 1).'free'.\pack('J', \PHP_INT_MAX).self::meta([self::ispe(10, 10)])];
        yield '64-bit header truncated' => [$ftyp.\pack('N', 1).'freeabc'];
        yield 'size-0 box hides the meta behind it' => [$ftyp.self::box('mdat', 'xxxx', 0).self::meta([self::ispe(10, 10)])];
        yield 'depth bomb: ispe nested 200 levels deep' => [$ftyp.self::meta([self::nest(200, self::ispe(10, 10))])];
        yield 'depth bomb: meta inside meta' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('meta', "\0\0\0\0".self::box('iprp', $ipco)))];
        yield 'box count bomb' => [$ftyp.self::meta([\str_repeat(self::box('free', ''), 3000), self::ispe(10, 10)])];
        yield 'ispe beyond the box count cap' => [$ftyp.self::box('meta', "\0\0\0\0".self::box('iprp', self::box('ipco', \str_repeat(self::box('free', ''), 1100).self::ispe(10, 10))))];
    }

    private static function nest(int $depth, string $inner): string
    {
        for ($i = 0; $i < $depth; ++$i) {
            $inner = self::box('free', $inner);
        }

        return $inner;
    }

    #[Test]
    #[DataProvider('accepted')]
    public function wellFormedSourcesPassAtTheExactBoundaryForFileAndString(string $bytes, int $pixels): void
    {
        $limits = new SourceLimits(maxPixels: $pixels);

        self::assertNull($limits->assertAcceptable(new Binary($bytes, 'image/png', 'png')));
        self::assertNull($limits->assertAcceptable(new FileBinary($this->write($bytes, 'a.png'), 'image/png', 'png')));
    }

    #[Test]
    #[DataProvider('accepted')]
    public function oneBelowTheBoundaryIsALimitBreach(string $bytes, int $pixels): void
    {
        $limits = new SourceLimits(maxPixels: $pixels - 1);

        foreach ([new Binary($bytes, 'image/avif', 'avif'), new FileBinary($this->write($bytes), 'image/avif', 'avif')] as $binary) {
            try {
                $limits->assertAcceptable($binary);
                self::fail('The source must be refused.');
            } catch (SourceLimitExceededException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function theContentDecidesNotTheExtensionOrMime(): void
    {
        $limits = new SourceLimits();

        // an AVIF named .png with a PNG mime is accepted for what it is; an mp4 named .avif is not
        self::assertNull($limits->assertAcceptable(new FileBinary($this->write(self::avif(), 'x.png'), 'image/png', 'png')));

        $this->expectException(UnsupportedSourceFormatException::class);
        $limits->assertAcceptable(new FileBinary($this->write(self::ftyp('isom', ['mp41']).self::meta([self::ispe(1, 1)]), 'x.avif'), 'image/avif', 'avif'));
    }

    #[Test]
    public function aFormatNotInTheAllowlistIsRefusedEvenWhenWellFormed(): void
    {
        foreach ([[self::avif(), ['png', 'heic']], [self::heic(), ['png', 'avif']]] as [$bytes, $formats]) {
            try {
                (new SourceLimits(formats: $formats))->assertAcceptable(new Binary($bytes, 'image/avif', 'avif'));
                self::fail('The source must be refused.');
            } catch (UnsupportedSourceFormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    #[DataProvider('wrongFormat')]
    public function wrongBrandsAreNotAnAvifOrHeic(string $bytes): void
    {
        foreach ([new Binary($bytes, 'image/avif', 'avif'), new FileBinary($this->write($bytes), 'image/avif', 'avif')] as $binary) {
            try {
                (new SourceLimits())->assertAcceptable($binary);
                self::fail('The source must be refused.');
            } catch (UnsupportedSourceFormatException $e) {
                self::assertSame('Source image format is not allowed.', $e->getMessage());
            }
        }
    }

    #[Test]
    #[DataProvider('brokenStructure')]
    public function brokenOrUnreadableStructureFailsClosed(string $bytes): void
    {
        foreach ([new Binary($bytes, 'image/avif', 'avif'), new FileBinary($this->write($bytes), 'image/avif', 'avif')] as $binary) {
            try {
                (new SourceLimits())->assertAcceptable($binary);
                self::fail('The source must be refused.');
            } catch (SourceLimitExceededException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function structureIsStillValidatedWhenTheLimitsAreSwitchedOff(): void
    {
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(0, 0, 0))->assertAcceptable(new Binary(self::ftyp('avif'), 'image/avif', 'avif'));
    }

    #[Test]
    public function aHugeDeclaredSizeIsALimitBreach(): void
    {
        foreach ([[100_000, 100_000], [0xFFFFFFFF, 0xFFFFFFFF]] as [$w, $h]) {
            try {
                (new SourceLimits())->assertAcceptable(new Binary(self::heic($w, $h), 'image/heic', 'heic'));
                self::fail('The source must be refused.');
            } catch (SourceLimitExceededException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function theByteLimitApplies(): void
    {
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxBytes: 50))->assertAcceptable(new Binary(self::avif(), 'image/avif', 'avif'));
    }

    #[Test]
    public function aFileIsNotReadIntoMemory(): void
    {
        // 300 MB sparse file: only box headers are read, so this passes instantly and in constant memory
        $path = $this->dir.'/big.avif';
        $head = self::ftyp('avif', ['mif1']).self::meta([self::ispe(10, 10)]).\pack('N', 1).'mdat'.\pack('J', 300_000_000);
        \file_put_contents($path, $head);
        $handle = \fopen($path, 'r+b');
        \assert(false !== $handle);
        \ftruncate($handle, 300_000_000 + \strlen($head) - 16);
        \fclose($handle);

        $before = \memory_get_usage();
        (new SourceLimits(maxBytes: 0))->assertAcceptable(new FileBinary($path, 'image/avif', 'avif'));
        self::assertLessThan(5_000_000, \memory_get_usage() - $before);
    }

    #[Test]
    #[DataProvider('refusedForTheDecoder')]
    public function theDecoderIsNeverCalledForARefusal(string $bytes): void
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

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessageMatches('/format is not allowed|dimensions could not|pixels|bytes/');
        $manager->applyFilter(new Binary($bytes, 'image/avif', 'avif'), 'f');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedForTheDecoder(): iterable
    {
        yield from self::wrongFormat();
        yield from self::brokenStructure();
        yield 'larger than source_pixels' => [self::avif(20_000, 20_000)];
    }

    private function write(string $bytes, string $name = 'src.bin'): string
    {
        \file_put_contents($this->dir.'/'.$name, $bytes);

        return $this->dir.'/'.$name;
    }
}
