<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Imagine\Filter;

use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Binary\FileBinaryInterface;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use Imagine\Image\ImagineInterface;

/**
 * Rejects sources of a non-allowed format (by content, never by extension or MIME type) and oversized or structurally
 * unsafe sources before the image backend decodes them: byte size, declared pixels (width x height x frames) and frame
 * count are read from the container headers only (PNG, JPEG, WebP, GIF), from the ispe boxes (AVIF, HEIC) or from the
 * width/height/viewBox of a validated SVG. 0 disables a limit (the structural checks of AVIF, HEIC and SVG always run).
 */
readonly class SourceLimits
{
    private const DEFAULT_BYTES = 52_428_800;

    /**
     * @param array{memory?: ?int, map?: ?int, area?: ?int, disk?: ?int} $imagick     ImageMagick resource limits (bytes / pixels), null = leave the policy value
     * @param list<string>                                               $formats     allowed source formats: png, webp, jpeg, svg, avif, heic, gif
     * @param int                                                        $maxSvgBytes byte limit of an SVG source (it is parsed in memory); 0 = use $maxBytes, or 50 MiB when that is 0 too
     */
    public function __construct(
        private int $maxBytes = self::DEFAULT_BYTES,
        private int $maxPixels = 100_000_000,
        private int $maxFrames = 100,
        private array $imagick = [],
        private array $formats = ['png', 'webp', 'jpeg', 'svg', 'avif', 'heic'],
        private int $maxSvgBytes = 1_048_576,
    ) {
    }

    /**
     * @return ?string for an SVG: the validated document that must be decoded instead of the original bytes; null otherwise
     *
     * @throws UnsupportedSourceFormatException
     * @throws SourceLimitExceededException
     */
    public function assertAcceptable(BinaryInterface $binary): ?string
    {
        $file = $binary instanceof FileBinaryInterface ? $binary->getPath() : null;
        $content = null === $file ? $binary->getContent() : null;

        $handle = null !== $file ? @\fopen($file, 'rb') : null;
        if (null !== $file && false === $handle) {
            throw new UnsupportedSourceFormatException('Source image format is not allowed.');
        }
        if (null !== $handle) {
            $size = (int) @\filesize($file);
            $read = static function (int $offset, int $length) use ($handle): string {
                \fseek($handle, $offset);

                return $length > 0 ? (string) \fread($handle, $length) : '';
            };
        } else {
            $size = \strlen((string) $content);
            $read = static fn (int $offset, int $length): string => \substr((string) $content, $offset, $length);
        }

        try {
            return $this->check($read, $size, $file);
        } finally {
            if (null !== $handle) {
                \fclose($handle);
            }
        }
    }

    /**
     * @param \Closure(int, int): string $read
     */
    private function check(\Closure $read, int $size, ?string $file): ?string
    {
        $format = $this->detectFormat($read, $size);

        if ('svg' === $format) {
            $limit = $this->maxSvgBytes > 0 ? $this->maxSvgBytes : ($this->maxBytes > 0 ? $this->maxBytes : self::DEFAULT_BYTES); // parsed in memory: always bounded
            if ($size > $limit) {
                throw new SourceLimitExceededException(\sprintf('Source image is %d bytes, the limit is %d.', $size, $limit));
            }
        }
        if ($this->maxBytes > 0 && $size > $this->maxBytes) {
            throw new SourceLimitExceededException(\sprintf('Source image is %d bytes, the limit is %d.', $size, $this->maxBytes));
        }

        if ('svg' === $format) {
            [$clean, $dimensions] = SvgInspector::inspect($read(0, $size));
            $this->assertPixels($dimensions, 1);

            return $clean;
        }

        if ('avif' === $format || 'heic' === $format) {
            $dimensions = IsoBmffInspector::dimensions($read, $size);
            // AVIF: PHP's own reader (where it exists) may only raise the figure, never lower it
            $info = 'avif' === $format ? (null !== $file ? @\getimagesize($file) : @\getimagesizefromstring($read(0, $size))) : false;
            if (\is_array($info)) {
                if (\IMAGETYPE_AVIF !== $info[2]) {
                    throw new SourceLimitExceededException('Source image header does not match its signature.');
                }
                if ($info[0] * $info[1] > $dimensions[0] * $dimensions[1]) {
                    $dimensions = [$info[0], $info[1]];
                }
            }
            $this->assertPixels([(float) $dimensions[0], (float) $dimensions[1]], 1);

            return null;
        }

        $type = match ($format) {
            'png' => \IMAGETYPE_PNG,
            'jpeg' => \IMAGETYPE_JPEG,
            'webp' => \IMAGETYPE_WEBP,
            default => \IMAGETYPE_GIF,
        };

        if ($this->maxPixels <= 0 && $this->maxFrames <= 0) {
            return null;
        }

        $info = null !== $file ? @\getimagesize($file) : @\getimagesizefromstring($read(0, $size));
        if (false === $info || $info[0] < 1 || $info[1] < 1) {
            throw new SourceLimitExceededException('Source image dimensions could not be determined from its header.');
        }

        if ($info[2] !== $type) {
            throw new SourceLimitExceededException('Source image header does not match its signature.');
        }

        $frames = $this->countFrames($read, $size, $type, $this->maxFrames > 0 ? $this->maxFrames : \PHP_INT_MAX);

        if ($this->maxFrames > 0 && $frames > $this->maxFrames) {
            throw new SourceLimitExceededException(\sprintf('Source image has more than %d frames (limit %d).', $this->maxFrames, $this->maxFrames));
        }

        $this->assertPixels([(float) $info[0], (float) $info[1]], \max(1, $frames));

        return null;
    }

    /**
     * @param ?array{float, float} $dimensions
     */
    private function assertPixels(?array $dimensions, int $frames): void
    {
        if ($this->maxPixels <= 0) {
            return;
        }
        if (null === $dimensions) {
            throw new SourceLimitExceededException('Source image dimensions could not be determined from its header.');
        }

        $pixels = $dimensions[0] * $dimensions[1] * $frames;
        if ($pixels > $this->maxPixels) {
            throw new SourceLimitExceededException(\sprintf('Source image has %dx%d pixels x %d frame(s), the limit is %d pixels.', $dimensions[0], $dimensions[1], $frames, $this->maxPixels));
        }
    }

    /**
     * The format comes from the content only (signature, ISO-BMFF brands, SVG root element), never from the extension or a
     * client MIME type; the root-element rules of an SVG are enforced by SvgInspector.
     *
     * @param \Closure(int, int): string $read
     *
     * @throws UnsupportedSourceFormatException
     */
    private function detectFormat(\Closure $read, int $size): string
    {
        $head = $read(0, 12);

        $format = match (true) {
            \str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'png',
            \str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            12 === \strlen($head) && 'RIFF' === \substr($head, 0, 4) && 'WEBP' === \substr($head, 8, 4) => 'webp',
            \str_starts_with($head, 'GIF87a'), \str_starts_with($head, 'GIF89a') => 'gif',
            default => IsoBmffInspector::detect($read, $size) ?? (\preg_match('/^(?:\xEF\xBB\xBF)?\s*</', $read(0, 16)) ? 'svg' : null),
        };

        if (null === $format || !\in_array($format, $this->formats, true)) {
            throw new UnsupportedSourceFormatException('Source image format is not allowed.');
        }

        return $format;
    }

    /**
     * Applies the optional ImageMagick resource limits (process-wide in the extension).
     */
    public function applyBackendLimits(ImagineInterface $imagine): void
    {
        if (!$imagine instanceof \Imagine\Imagick\Imagine || !\class_exists(\Imagick::class)) {
            return;
        }

        $types = [
            'memory' => \Imagick::RESOURCETYPE_MEMORY,
            'map' => \Imagick::RESOURCETYPE_MAP,
            'area' => \Imagick::RESOURCETYPE_AREA,
            'disk' => \Imagick::RESOURCETYPE_DISK,
        ];

        foreach ($types as $name => $type) {
            if (isset($this->imagick[$name]) && $this->imagick[$name] > 0) {
                \Imagick::setResourceLimit($type, $this->imagick[$name]);
            }
        }
    }

    /**
     * Frame count from the container structure without decoding (GIF, WebP, APNG); 1 for other formats.
     * Stops as soon as the count exceeds $stopAfter.
     *
     * @param \Closure(int, int): string $read
     */
    private function countFrames(\Closure $read, int $size, int $type, int $stopAfter): int
    {
        return match ($type) {
            \IMAGETYPE_GIF => $this->countGifFrames($read, $size, $stopAfter),
            \IMAGETYPE_WEBP => $this->countWebpFrames($read, $size, $stopAfter),
            \IMAGETYPE_PNG => $this->countApngFrames($read, $size),
            default => 1,
        };
    }

    /**
     * @param \Closure(int, int): string $read
     */
    private function countGifFrames(\Closure $read, int $size, int $stopAfter): int
    {
        $header = $read(0, 13);
        if (13 > \strlen($header)) {
            return 1;
        }

        $pos = 13;
        $flags = \ord($header[10]);
        if ($flags & 0x80) {
            $pos += 3 * (1 << (($flags & 0x07) + 1));
        }

        $frames = 0;
        while ($pos < $size) {
            $introducer = \ord($read($pos, 1) ?: "\x3B");
            if (0x3B === $introducer) {
                break;
            }
            if (0x21 === $introducer) {
                $pos += 2;
            } elseif (0x2C === $introducer) {
                ++$frames;
                if ($frames > $stopAfter) {
                    return $frames;
                }
                $descriptor = $read($pos, 10);
                $pos += 10;
                if (10 === \strlen($descriptor) && (\ord($descriptor[9]) & 0x80)) {
                    $pos += 3 * (1 << ((\ord($descriptor[9]) & 0x07) + 1));
                }
                ++$pos; // LZW minimum code size
            } else {
                break;
            }

            // data sub-blocks
            while ($pos < $size) {
                $len = \ord($read($pos, 1) ?: "\0");
                ++$pos;
                if (0 === $len) {
                    break;
                }
                $pos += $len;
            }
        }

        return \max(1, $frames);
    }

    /**
     * @param \Closure(int, int): string $read
     */
    private function countWebpFrames(\Closure $read, int $size, int $stopAfter): int
    {
        $frames = 0;
        $pos = 12;
        while ($pos + 8 <= $size) {
            $chunk = $read($pos, 8);
            if (8 !== \strlen($chunk)) {
                break;
            }
            /** @var array{len: int} $unpacked */
            $unpacked = \unpack('Vlen', $chunk, 4);
            if ('ANMF' === \substr($chunk, 0, 4) && ++$frames > $stopAfter) {
                return $frames;
            }
            $pos += 8 + $unpacked['len'] + ($unpacked['len'] & 1);
        }

        return \max(1, $frames);
    }

    /**
     * @param \Closure(int, int): string $read
     */
    private function countApngFrames(\Closure $read, int $size): int
    {
        $pos = 8;
        while ($pos + 12 <= $size) {
            $head = $read($pos, 8);
            if (8 !== \strlen($head)) {
                break;
            }
            /** @var array{len: int} $unpacked */
            $unpacked = \unpack('Nlen', $head);
            $type = \substr($head, 4, 4);
            if ('acTL' === $type) {
                $data = $read($pos + 8, 4);

                if (4 !== \strlen($data)) {
                    return 1;
                }
                /** @var array{n: int} $count */
                $count = \unpack('Nn', $data);

                return \max(1, $count['n']);
            }
            if ('IDAT' === $type) {
                break;
            }
            $pos += 12 + $unpacked['len'];
        }

        return 1;
    }
}
