<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Imagine\Filter;

use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;

/**
 * Structural check of AVIF / HEIC (ISO-BMFF) sources by content, before any decoder runs.
 *
 * Format rule (brands of the leading ftyp box, major + compatible):
 *  - AVIF-specific brands: avif, avis. HEIC-specific brands: heic, heix, hevc, hevx, heim, heis.
 *  - Generic HEIF brands (mif1, msf1) alone do not name a codec: refused. Specific brands of both formats: refused.
 *  - The major brand must be a brand of the detected format (specific or generic): an "isom"/"mp42"/"qt  " major is refused.
 *  - Sequence brands avis and msf1, and any top-level moov box, are refused: the frame count of an image sequence is not
 *    read, so source_frames could not be honoured (a still image has exactly one frame).
 *
 * Dimensions: the boxes are walked along the fixed path meta > iprp > ipco > ispe (no recursion, so no depth bomb), the
 * largest ispe is the size. A missing ispe, a truncated or overflowing box, or more than MAX_BOXES boxes fails closed.
 */
final class IsoBmffInspector
{
    private const MAX_BOXES = 1024;
    private const MAX_FTYP = 256;
    private const AVIF = ['avif', 'avis'];
    private const HEIC = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis'];
    private const GENERIC = ['mif1', 'msf1'];

    /**
     * @param \Closure(int, int): string $read reads a bounded range
     *
     * @return ?string 'avif' or 'heic'; null when the ftyp box is not an AVIF/HEIC one
     */
    public static function detect(\Closure $read, int $size): ?string
    {
        $head = $read(0, 8);
        if (8 > \strlen($head) || 'ftyp' !== \substr($head, 4, 4)) {
            return null;
        }

        /** @var array{n: int} $u */
        $u = \unpack('Nn', $head);
        // size 0 (to the end) and 1 (64-bit) are not valid for a brand list; the brands must be whole 4-byte items
        if ($u['n'] < 16 || $u['n'] > self::MAX_FTYP || $u['n'] > $size || 0 !== ($u['n'] - 8) % 4) {
            return null;
        }

        $body = $read(8, $u['n'] - 8);
        if ($u['n'] - 8 !== \strlen($body)) {
            return null;
        }

        $major = \substr($body, 0, 4);
        $brands = \array_merge([$major], \str_split(\substr($body, 8), 4));

        $avif = [] !== \array_intersect($brands, self::AVIF);
        $heic = [] !== \array_intersect($brands, self::HEIC);
        if ($avif === $heic) {
            return null; // neither (generic only, mp4, qt, ...) or both: not decidable
        }

        $own = $avif ? self::AVIF : self::HEIC;
        if (!\in_array($major, $own, true) && !\in_array($major, self::GENERIC, true)) {
            return null;
        }
        if (\in_array('avis', $brands, true) || \in_array('msf1', $brands, true)) {
            return null; // image sequence
        }

        return $avif ? 'avif' : 'heic';
    }

    /**
     * @param \Closure(int, int): string $read
     *
     * @return array{int, int} the largest declared width and height (by area)
     *
     * @throws SourceLimitExceededException
     */
    public static function dimensions(\Closure $read, int $size): array
    {
        $boxes = 0;
        $fail = static fn (): SourceLimitExceededException => new SourceLimitExceededException('Source image dimensions could not be determined from its header.');

        $meta = null;
        foreach (self::children($read, 0, $size, $boxes, $fail) as [$type, $start, $end, $header]) {
            if ('moov' === $type || ('meta' === $type && null !== $meta)) {
                throw $fail();
            }
            if ('meta' === $type) {
                $meta = [$start + $header + 4, $end]; // FullBox: version and flags precede the children
            }
        }

        $range = $meta;
        foreach (['iprp', 'ipco'] as $name) {
            if (null === $range) {
                throw $fail();
            }
            $found = null;
            foreach (self::children($read, $range[0], $range[1], $boxes, $fail) as [$type, $start, $end, $header]) {
                if ($type === $name && null === $found) {
                    $found = [$start + $header, $end];
                }
            }
            $range = $found;
        }
        if (null === $range) {
            throw $fail();
        }

        $best = null;
        foreach (self::children($read, $range[0], $range[1], $boxes, $fail) as [$type, $start, $end, $header]) {
            if ('ispe' !== $type) {
                continue;
            }
            $data = $read($start + $header, 12);
            if ($end - $start - $header < 12 || 12 !== \strlen($data)) {
                throw $fail();
            }
            /** @var array{v: int, w: int, h: int} $u */
            $u = \unpack('Nv/Nw/Nh', $data);
            if (0 !== $u['v'] || $u['w'] < 1 || $u['h'] < 1) {
                throw $fail();
            }
            if (null === $best || $u['w'] * $u['h'] > $best[0] * $best[1]) {
                $best = [$u['w'], $u['h']];
            }
        }

        return $best ?? throw $fail();
    }

    /**
     * Yields [type, start, end, headerLength] of each box in [$from, $to); never reads more than 16 bytes per box.
     *
     * @param \Closure(int, int): string               $read
     * @param \Closure(): SourceLimitExceededException $fail
     *
     * @return \Generator<int, array{string, int, int, int}>
     */
    private static function children(\Closure $read, int $from, int $to, int &$boxes, \Closure $fail): \Generator
    {
        $pos = $from;
        while ($pos < $to) {
            if (++$boxes > self::MAX_BOXES || $to - $pos < 8) {
                throw $fail();
            }
            $head = $read($pos, 8);
            if (8 !== \strlen($head)) {
                throw $fail();
            }
            /** @var array{n: int} $u */
            $u = \unpack('Nn', $head);
            $length = $u['n'];
            $header = 8;
            if (1 === $length) {
                $big = $read($pos + 8, 8);
                if (8 !== \strlen($big)) {
                    throw $fail();
                }
                /** @var array{n: int} $u */
                $u = \unpack('Jn', $big);
                $length = $u['n']; // above PHP_INT_MAX it turns negative and is refused below
                $header = 16;
            } elseif (0 === $length) {
                $length = $to - $pos; // runs to the end of the parent
            }
            if ($length < $header || $length > $to - $pos) {
                throw $fail();
            }

            yield [\substr($head, 4, 4), $pos, $pos + $length, $header];
            $pos += $length;
        }
    }
}
