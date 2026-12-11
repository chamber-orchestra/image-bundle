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
use Imagine\Image\ImagineInterface;

/**
 * Rejects oversized sources before the image backend decodes them: byte size, declared pixels
 * (width x height x frames) and frame count are read from the container headers only. 0 disables a limit.
 */
readonly class SourceLimits
{
    /**
     * @param array{memory?: ?int, map?: ?int, area?: ?int, disk?: ?int} $imagick ImageMagick resource limits (bytes / pixels), null = leave the policy value
     */
    public function __construct(
        private int $maxBytes = 52_428_800,
        private int $maxPixels = 100_000_000,
        private int $maxFrames = 100,
        private array $imagick = [],
    ) {
    }

    /**
     * @throws SourceLimitExceededException
     */
    public function assertAcceptable(BinaryInterface $binary): void
    {
        $file = $binary instanceof FileBinaryInterface ? $binary->getPath() : null;
        $content = null === $file ? $binary->getContent() : null;

        $bytes = null !== $file ? (int) @\filesize($file) : \strlen((string) $content);
        if ($this->maxBytes > 0 && $bytes > $this->maxBytes) {
            throw new SourceLimitExceededException(\sprintf('Source image is %d bytes, the limit is %d.', $bytes, $this->maxBytes));
        }

        if ($this->maxPixels <= 0 && $this->maxFrames <= 0) {
            return;
        }

        $info = null !== $file ? @\getimagesize($file) : @\getimagesizefromstring((string) $content);
        if (false === $info || $info[0] < 1 || $info[1] < 1) {
            throw new SourceLimitExceededException('Source image dimensions could not be determined from its header.');
        }

        $frames = $this->countFrames($file, $content, $info[2], $this->maxFrames > 0 ? $this->maxFrames : \PHP_INT_MAX);

        if ($this->maxFrames > 0 && $frames > $this->maxFrames) {
            throw new SourceLimitExceededException(\sprintf('Source image has more than %d frames (limit %d).', $this->maxFrames, $this->maxFrames));
        }

        $pixels = $info[0] * $info[1] * \max(1, $frames);
        if ($this->maxPixels > 0 && $pixels > $this->maxPixels) {
            throw new SourceLimitExceededException(\sprintf('Source image has %dx%d pixels x %d frame(s), the limit is %d pixels.', $info[0], $info[1], $frames, $this->maxPixels));
        }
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
     */
    private function countFrames(?string $file, ?string $content, int $type, int $stopAfter): int
    {
        $handle = null;
        if (null !== $file) {
            $handle = @\fopen($file, 'rb');
            if (false === $handle) {
                return 1;
            }
            $read = static function (int $offset, int $length) use ($handle): string {
                \fseek($handle, $offset);

                return $length > 0 ? (string) \fread($handle, $length) : '';
            };
            $size = (int) @\filesize($file);
        } else {
            $read = static fn (int $offset, int $length): string => \substr((string) $content, $offset, $length);
            $size = \strlen((string) $content);
        }

        try {
            return match ($type) {
                \IMAGETYPE_GIF => $this->countGifFrames($read, $size, $stopAfter),
                \IMAGETYPE_WEBP => $this->countWebpFrames($read, $size, $stopAfter),
                \IMAGETYPE_PNG => $this->countApngFrames($read, $size),
                default => 1,
            };
        } finally {
            if (null !== $handle) {
                \fclose($handle);
            }
        }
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
