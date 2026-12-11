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
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;

/**
 * Accepts only a self-contained SVG: the root element is svg (SVG namespace), nothing refers outside the document.
 *
 * The XML is parsed by libxml (DOMDocument, LIBXML_NONET, no entity substitution, no DTD loading) rather than by a hand
 * tokenizer: a hand tokenizer differs from the parser that ImageMagick uses on comments, CDATA and processing
 * instructions, and every such difference is a bypass. Before parsing, the raw bytes are refused if they contain a
 * DOCTYPE or ENTITY declaration (XXE, billion laughs), a NUL byte, a UTF-16/32 byte-order mark or a non-UTF-8 declared
 * encoding. The byte size is bounded by the caller before this class sees the content.
 *
 * Refused: script, foreignObject, iframe, embed, object, audio, video; on* attributes; javascript: values; every
 * attribute whose name contains "href" and every CSS url() that is not a #fragment or a data:image/png|jpeg|gif|webp;base64
 * URI; @import; animate/set of an href attribute. Names are compared lower-cased and without their prefix, declared or not:
 * with an undeclared prefix libxml keeps "xlink:href" as the local name, ImageMagick still honours it. The decoded data
 * images are returned to the caller, which validates them like any other source (format, pixels) and counts them.
 */
final class SvgInspector
{
    private const NS = 'http://www.w3.org/2000/svg';
    private const FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'audio', 'video'];
    private const FORBIDDEN_TEXT = ['javascript:', 'vbscript:', '@import', 'image-set(', 'expression('];
    private const MAX_DATA_IMAGES = 16;
    private const UNITS = ['' => 1.0, 'px' => 1.0, 'pt' => 4 / 3, 'pc' => 16.0, 'mm' => 96 / 25.4, 'cm' => 96 / 2.54, 'in' => 96.0, 'em' => 16.0, 'ex' => 8.0];

    /**
     * @return array{string, ?array{float, float}, list<string>} the re-serialised root element (what must be rasterised: no
     *                                                           prolog, comments or processing instructions, the size written
     *                                                           explicitly), its size in pixels (null when it cannot be
     *                                                           determined) and the decoded data: images
     *
     * @throws UnsupportedSourceFormatException
     * @throws SourceLimitExceededException
     */
    public static function inspect(string $xml, int $maxElements = 10_000): array
    {
        if (\str_contains($xml, "\0") || \str_starts_with($xml, "\xFF\xFE") || \str_starts_with($xml, "\xFE\xFF")
            || \preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)
            || (\preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']+)/i', $xml, $m) && !\in_array(\strtolower($m[1]), ['utf-8', 'us-ascii'], true))
        ) {
            self::refuse();
        }

        $previous = \libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            $loaded = $dom->loadXML($xml, \LIBXML_NONET);
        } finally {
            \libxml_clear_errors();
            \libxml_use_internal_errors($previous);
        }

        $root = $dom->documentElement;
        if (!$loaded || null !== $dom->doctype || null === $root || 'svg' !== $root->localName || self::NS !== $root->namespaceURI) {
            self::refuse();
        }

        $elements = $dom->getElementsByTagName('*');
        if ($elements->length > $maxElements) {
            throw new SourceLimitExceededException('Source image has too many elements.');
        }

        $images = [];
        foreach ($elements as $element) {
            self::checkElement($element, $images);
        }

        $size = self::size($root);
        if (null !== $size) {
            // ImageMagick renders exactly this, whatever it would derive from the viewBox
            $root->setAttribute('width', \number_format($size[0], 0, '', ''));
            $root->setAttribute('height', \number_format($size[1], 0, '', ''));
        }

        return [(string) $dom->saveXML($root), $size, $images];
    }

    /**
     * Lower-cased name without any prefix: libxml keeps an undeclared prefix in the local name, so the qualified name is cut.
     */
    private static function bare(string $name): string
    {
        return \strtolower(\substr(\strrchr(':'.$name, ':') ?: $name, 1));
    }

    /**
     * @param list<string> $images
     */
    private static function checkElement(\DOMElement $element, array &$images): void
    {
        $name = self::bare($element->nodeName);
        if (\in_array($name, self::FORBIDDEN_ELEMENTS, true)) {
            self::refuse();
        }
        if ('style' === $name) {
            self::checkText($element->textContent, true, $images);
        }

        foreach ($element->attributes ?? [] as $attribute) {
            $attr = self::bare($attribute->nodeName);
            if (\str_starts_with($attr, 'on')
                || ('attributename' === $attr && \str_contains(\strtolower($attribute->value), 'href'))
            ) {
                self::refuse();
            }
            if (\str_contains($attr, 'href')) {
                self::checkReference($attribute->value, $images);
            }
            self::checkText($attribute->value, 'style' === $attr, $images);
        }
    }

    /**
     * @param list<string> $images
     */
    private static function checkText(string $text, bool $css, array &$images): void
    {
        $flat = \strtolower((string) \preg_replace('/[\s\x00-\x1f]+/', '', $text));
        foreach (self::FORBIDDEN_TEXT as $needle) {
            if (\str_contains($flat, $needle)) {
                self::refuse();
            }
        }
        if ($css && \str_contains($text, '\\')) {
            self::refuse(); // CSS escapes can spell out any of the above
        }
        if (\preg_match_all('/url\s*\(\s*(["\']?)(.*?)\1\s*\)/is', $text, $matches)) {
            foreach ($matches[2] as $reference) {
                self::checkReference($reference, $images);
            }
        }
    }

    /**
     * @param list<string> $images
     */
    private static function checkReference(string $value, array &$images): void
    {
        $value = \trim($value);
        if (\preg_match('/^#[^\s]+$/', $value)) {
            return;
        }
        if (\preg_match('~^data:image/(?:png|jpeg|gif|webp);base64,([A-Za-z0-9+/=\s]*)$~i', $value, $m)) {
            $payload = \base64_decode((string) \preg_replace('/\s+/', '', $m[1]), true);
            if (false !== $payload && '' !== $payload) {
                if (\count($images) >= self::MAX_DATA_IMAGES) {
                    throw new SourceLimitExceededException('Source image has too many embedded images.');
                }
                $images[] = $payload; // the format and the size are validated by the caller from the bytes themselves

                return;
            }
        }

        self::refuse();
    }

    /**
     * @return ?array{float, float}
     */
    private static function size(\DOMElement $root): ?array
    {
        $box = null;
        $parts = \preg_split('/[\s,]+/', \trim($root->getAttribute('viewBox')));
        if (\is_array($parts) && 4 === \count($parts) && \is_numeric($parts[2]) && \is_numeric($parts[3]) && (float) $parts[2] > 0 && (float) $parts[3] > 0) {
            $box = [(float) $parts[2], (float) $parts[3]];
        }

        $w = self::length($root->getAttribute('width'));
        $h = self::length($root->getAttribute('height'));
        if (false === $w || false === $h) {
            return null;
        }

        $size = match (true) {
            null !== $w && null !== $h => [$w, $h],
            null === $box => null,
            // the spec derives the missing side from the aspect ratio, ImageMagick takes the viewBox side as it is: the larger wins
            null !== $w => self::larger([$w, $w * $box[1] / $box[0]], [$w, $box[1]]),
            null !== $h => self::larger([$h * $box[0] / $box[1], $h], [$box[0], $h]),
            default => $box,
        };

        // width="100000" style values, NAN and INF all fail the range check
        return null !== $size && \is_finite($size[0] * $size[1]) && $size[0] > 0 && $size[1] > 0 ? [\ceil(\round($size[0], 6)), \ceil(\round($size[1], 6))] : null;
    }

    /**
     * @param array{float, float} $a
     * @param array{float, float} $b
     *
     * @return array{float, float}
     */
    private static function larger(array $a, array $b): array
    {
        return $a[0] * $a[1] >= $b[0] * $b[1] ? $a : $b;
    }

    /**
     * @return float|false|null pixels; null when absent or a percentage (taken from the viewBox); false when invalid
     */
    private static function length(string $value): float|false|null
    {
        $value = \trim($value);
        if ('' === $value) {
            return null;
        }
        if (!\preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)\s*(px|pt|pc|mm|cm|in|em|ex|%)?$/i', $value, $m)) {
            return false;
        }
        $number = (float) $m[1];
        $unit = \strtolower($m[2] ?? '');
        if ('%' === $unit) {
            return null;
        }

        return $number > 0 && \is_finite($number) ? $number * self::UNITS[$unit] : false;
    }

    private static function refuse(): never
    {
        throw new UnsupportedSourceFormatException('Source image format is not allowed.');
    }
}
