<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Imagine\Filter;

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
 * href / xlink:href / CSS url() that is not a #fragment or a data:image/png|jpeg|gif|webp;base64 URI whose payload starts
 * with the signature of that format; @import; animate/set of an href attribute.
 */
final class SvgInspector
{
    private const NS = 'http://www.w3.org/2000/svg';
    private const FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'audio', 'video'];
    private const FORBIDDEN_TEXT = ['javascript:', 'vbscript:', '@import', 'image-set(', 'expression('];
    private const UNITS = ['' => 1.0, 'px' => 1.0, 'pt' => 4 / 3, 'pc' => 16.0, 'mm' => 96 / 25.4, 'cm' => 96 / 2.54, 'in' => 96.0, 'em' => 16.0, 'ex' => 8.0];

    /**
     * @return array{string, ?array{float, float}} the re-serialised root element (what must be rasterised: no prolog, comments
     *                                             or processing instructions) and its size in pixels, null when it cannot be determined
     *
     * @throws UnsupportedSourceFormatException
     */
    public static function inspect(string $xml): array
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

        foreach ($dom->getElementsByTagName('*') as $element) {
            self::checkElement($element);
        }

        return [(string) $dom->saveXML($root), self::size($root)];
    }

    private static function checkElement(\DOMElement $element): void
    {
        $name = \strtolower($element->localName ?? '');
        if (\in_array($name, self::FORBIDDEN_ELEMENTS, true)) {
            self::refuse();
        }
        if ('style' === $name) {
            self::checkText($element->textContent, true);
        }

        foreach ($element->attributes ?? [] as $attribute) {
            $attr = \strtolower($attribute->localName ?? '');
            if (\str_starts_with($attr, 'on')
                || ('attributename' === $attr && \str_contains(\strtolower($attribute->value), 'href'))
            ) {
                self::refuse();
            }
            if ('href' === $attr) {
                self::checkReference($attribute->value);
            }
            self::checkText($attribute->value, 'style' === $attr);
        }
    }

    private static function checkText(string $text, bool $css): void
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
        if (\preg_match_all('/url\(\s*(["\']?)(.*?)\1\s*\)/is', $text, $matches)) {
            foreach ($matches[2] as $reference) {
                self::checkReference($reference);
            }
        }
    }

    private static function checkReference(string $value): void
    {
        $value = \trim($value);
        if (\preg_match('/^#[^\s]+$/', $value)) {
            return;
        }
        if (\preg_match('~^data:image/(png|jpeg|gif|webp);base64,([A-Za-z0-9+/=\s]*)$~i', $value, $m)) {
            $head = (string) \base64_decode(\substr((string) \preg_replace('/\s+/', '', $m[2]), 0, 24), true);
            $signature = ['png' => "\x89PNG", 'jpeg' => "\xFF\xD8\xFF", 'gif' => 'GIF8', 'webp' => 'RIFF'][\strtolower($m[1])];
            if (\str_starts_with($head, $signature)) {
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
            null !== $w => [$w, $w * $box[1] / $box[0]],
            null !== $h => [$h * $box[0] / $box[1], $h],
            default => $box,
        };

        // width="100000" style values, NAN and INF all fail the range check
        return null !== $size && \is_finite($size[0] * $size[1]) && $size[0] > 0 && $size[1] > 0 ? [\ceil(\round($size[0], 6)), \ceil(\round($size[1], 6))] : null;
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
