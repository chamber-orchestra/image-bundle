<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Enum;

enum ImageFormat: string
{
    case Png = 'png';
    case Jpg = 'jpg';
    case Jpeg = 'jpeg';
    case Webp = 'webp';
    case Gif = 'gif';
    case Tiff = 'tiff';
    case Bmp = 'bmp';
    case Avif = 'avif';

    /**
     * Source formats the bundle reads but never writes: a result is always a raster the bundle can encode (vector output is
     * a malformed-XML writer in ImageMagick, HEIC has no encoder here).
     */
    private const NOT_WRITTEN = ['svg', 'svgz', 'heic', 'heif'];

    public static function isWritten(string $format): bool
    {
        return !\in_array(\strtolower($format), self::NOT_WRITTEN, true);
    }

    /**
     * The output extension for a source of the given format: itself, or png for a source that is never written.
     */
    public static function outputFor(string $format): string
    {
        return self::isWritten($format) ? $format : self::Png->value;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return \array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
