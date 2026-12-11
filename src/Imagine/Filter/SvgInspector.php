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
    private const UNITS = ['' => 1.0, 'px' => 1.0, 'pt' => 4 / 3, 'pc' => 16.0, 'mm' => 96 / 25.4, 'cm' => 96 / 2.54, 'in' => 96.0, 'em' => 16.0, 'ex' => 8.0, 'rem' => 16.0, '%' => 1.0];
    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?';
    // geometry numbers that cost ImageMagick memory out of proportion to the output (measured, see the README)
    private const GEOMETRY = ['stroke-width', 'font-size', 'font', 'r', 'rx', 'ry'];
    private const KEYWORDS = ['inherit', 'initial', 'unset', 'normal', 'auto', 'none', 'medium', 'smaller', 'larger', 'xx-small', 'x-small', 'small', 'large', 'x-large', 'xx-large'];
    private const SIZING = ['width', 'height', 'viewbox', 'preserveaspectratio'];

    /**
     * @return array{string, ?array{float, float}, list<string>} the re-serialised root element (what must be rasterised: no
     *                                                           prolog, comments or processing instructions, the size written
     *                                                           explicitly), its size in pixels (null when it cannot be
     *                                                           determined) and the decoded data: images
     *
     * @throws UnsupportedSourceFormatException
     * @throws SourceLimitExceededException
     */
    public static function inspect(string $xml, int $maxElements = 10_000, int $maxNumber = 10_000): array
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

        // ImageMagick compares attribute names case-insensitively and the last one wins: refuse any ambiguity
        $sizing = [];
        foreach ($root->attributes ?? [] as $attribute) {
            $name = self::bare($attribute->nodeName);
            if (\in_array($name, self::SIZING, true)) {
                if (isset($sizing[$name])) {
                    self::refuse();
                }
                $sizing[$name] = $attribute;
            }
        }
        $box = self::box((string) ($sizing['viewbox']->value ?? ''));
        $size = self::size((string) ($sizing['width']->value ?? ''), (string) ($sizing['height']->value ?? ''), $box);
        self::checkNumbers($root, \max(1.0, null !== $size && null !== $box ? \max($size[0] / $box[2], $size[1] / $box[3]) : 1.0), (float) $maxNumber);

        foreach ($sizing as $attribute) {
            $root->removeAttributeNode($attribute);
        }
        if (null !== $size) {
            // ImageMagick renders exactly this, whatever it would derive from the viewBox
            $root->setAttribute('width', \number_format($size[0], 0, '', ''));
            $root->setAttribute('height', \number_format($size[1], 0, '', ''));
            if (null !== $box) {
                $root->setAttribute('viewBox', \sprintf('%.12G %.12G %.12G %.12G', ...$box));
            }
        }

        // Comments, processing instructions and CDATA are not content: only elements, attributes and plain text are rendered
        foreach (\iterator_to_array((new \DOMXPath($dom))->query('//comment()|//processing-instruction()|//text()') ?: []) as $node) {
            if ($node instanceof \DOMCdataSection) {
                $node->parentNode?->replaceChild($dom->createTextNode($node->data), $node);
            } elseif ($node instanceof \DOMComment || $node instanceof \DOMProcessingInstruction) {
                $node->parentNode?->removeChild($node);
            }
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
     * @return ?array{float, float, float, float} x, y, width and height of a valid viewBox
     */
    private static function box(string $viewBox): ?array
    {
        $parts = \preg_split('/[\s,]+/', \trim($viewBox));
        if (\is_array($parts) && 4 === \count($parts) && \array_filter($parts, 'is_numeric') === $parts && (float) $parts[2] > 0 && (float) $parts[3] > 0) {
            return [(float) $parts[0], (float) $parts[1], (float) $parts[2], (float) $parts[3]];
        }

        return null;
    }

    /**
     * @param ?array{float, float, float, float} $box
     *
     * @return ?array{float, float}
     */
    private static function size(string $width, string $height, ?array $box): ?array
    {
        $w = self::length($width);
        $h = self::length($height);
        if (false === $w || false === $h) {
            return null;
        }
        $box = null !== $box ? [$box[2], $box[3]] : null;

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

    /**
     * Fail closed on geometry numbers that make ImageMagick allocate memory out of proportion to the output: measured, a
     * stroke costs ~46 bytes per pixel of its (scaled) width, a circle radius ~4 KiB per unit between 1e4 and 1e7. Every
     * stroke-width, font-size, r, rx, ry and transform factor, in an attribute, a style attribute or a style block, must be
     * a plain number (unit and exponent allowed) up to $max; the product of the largest cumulative scale (viewBox
     * and transform factors, never below 1) and the largest stroke-width or font-size must stay under $max too, whatever
     * inherits what. Anything that is not a plain number or a CSS keyword is refused: ImageMagick reads it with strtod
     * (hex floats, inf, nan).
     */
    private static function checkNumbers(\DOMElement $root, float $rootScale, float $max): void
    {
        $scale = $rootScale;
        $widest = 1.0; // the default stroke-width is 1
        $styles = [];
        $walk = static function (\DOMElement $element, float $inherited) use (&$walk, &$scale, &$widest, &$styles, $max, $root): void {
            $name = self::bare($element->nodeName);
            if ('style' === $name) {
                $styles[] = $element->textContent;
            }
            $declarations = [];
            foreach ($element->attributes ?? [] as $attribute) {
                $attr = self::bare($attribute->nodeName);
                if ('style' === $attr) {
                    $declarations = [...$declarations, ...self::declarations($attribute->value, true)];
                } else {
                    $declarations[] = [$attr, $attribute->value];
                }
                if ('svg' === $name && $element !== $root && \in_array($attr, self::SIZING, true)) {
                    self::refuse(); // a nested svg that sizes itself rescales everything below it
                }
            }
            foreach ($declarations as [$property, $value]) {
                if (\str_ends_with($property, 'transform')) {
                    $inherited *= self::transformScale($value, $max);
                } elseif (\in_array($property, self::GEOMETRY, true)) {
                    $largest = self::largestNumber($property, $value, $max);
                    if ('stroke-width' === $property || 'font-size' === $property || 'font' === $property) {
                        $widest = \max($widest, $largest);
                    }
                }
            }
            $scale = \max($scale, $inherited);
            foreach ($element->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $walk($child, $inherited);
                }
            }
        };
        $walk($root, $rootScale);

        foreach ($styles as $css) {
            foreach (self::declarations($css, false) as [$property, $value]) {
                if (\str_ends_with($property, 'transform')) {
                    self::refuse(); // applies to unknown elements: its factors cannot be accumulated
                }
                if (\in_array($property, self::GEOMETRY, true)) {
                    $widest = \max($widest, self::largestNumber($property, $value, $max));
                }
            }
        }

        if ($scale > $max || $scale * $widest > $max) {
            self::tooLarge();
        }
    }

    /**
     * @return list<array{string, string}> lower-cased property and its value of every declaration
     */
    private static function declarations(string $css, bool $attribute): array
    {
        if ($attribute && \str_contains($css, '/*')) {
            self::refuse();
        }
        $css = (string) \preg_replace('~/\*.*?(?:\*/|$)~s', ' ', $css);

        \preg_match_all('/([a-z-]+)\s*:\s*([^;{}]*)/i', $css, $m, \PREG_SET_ORDER);

        return \array_map(static fn (array $d): array => [\strtolower($d[1]), \trim((string) \preg_replace('/!\s*important\s*$/i', '', $d[2]))], $m);
    }

    /**
     * @return float the largest pixel value of a length list (0 for a keyword)
     */
    private static function largestNumber(string $property, string $value, float $max): float
    {
        $value = \trim($value);
        if (\in_array(\strtolower($value), self::KEYWORDS, true)) {
            return 0.0;
        }
        $number = '('.self::NUMBER.')(px|pt|pc|mm|cm|in|em|ex|rem|%)?';
        // the font shorthand may carry a style, a family and a line height around its size: every number in it counts
        $list = '/^'.$number.'(?:[\s,]+'.$number.')*$/i';
        if (!\preg_match($list, $value) && ('font' !== $property || !\preg_match('~^[\w\s,./"\'%+-]*$~', $value) || \preg_match('/\b(?:0x|inf|nan)/i', $value))) {
            self::refuse();
        }
        \preg_match_all('~(?<![\w.])'.$number.'~i', $value, $found, \PREG_SET_ORDER);
        $largest = 0.0;
        foreach ($found as $one) {
            $pixels = \abs((float) $one[1]) * self::UNITS[\strtolower($one[2] ?? '')];
            if (!\is_finite($pixels) || $pixels > $max) {
                self::tooLarge();
            }
            $largest = \max($largest, $pixels);
        }

        return $largest;
    }

    /**
     * @return float the factor by which the transform list can enlarge geometry (never below 1)
     */
    private static function transformScale(string $value, float $max): float
    {
        $value = \trim($value);
        $function = '(matrix|translate|scale|rotate|skewx|skewy)\s*\(([^()]*)\)';
        if ('' === $value || !\preg_match('/^(?:'.$function.'[\s,]*)+$/i', $value)) {
            self::refuse();
        }
        \preg_match_all('/'.$function.'/i', $value, $m, \PREG_SET_ORDER);

        $factor = 1.0;
        foreach ($m as [, $name, $arguments]) {
            $numbers = [];
            foreach (\preg_split('/[\s,]+/', \trim($arguments)) ?: [] as $argument) {
                if (!\preg_match('/^('.self::NUMBER.')(?:px|deg)?$/i', $argument, $one)) {
                    self::refuse();
                }
                if (\abs((float) $one[1]) > $max) {
                    self::tooLarge();
                }
                $numbers[] = (float) $one[1];
            }
            $name = \strtolower($name);
            $one = match ($name) {
                'matrix' => 6 === \count($numbers) ? \sqrt($numbers[0] ** 2 + $numbers[1] ** 2 + $numbers[2] ** 2 + $numbers[3] ** 2) : self::refuse(),
                'scale' => \count($numbers) > 0 && \count($numbers) <= 2 ? \max(\array_map('abs', $numbers)) : self::refuse(),
                'skewx', 'skewy' => 1 === \count($numbers) ? \abs(\tan(\deg2rad($numbers[0]))) : self::refuse(),
                default => 1.0,
            };
            if (!\is_finite($one) || $one > $max) {
                self::tooLarge();
            }
            $factor *= \max(1.0, $one);
        }

        return $factor;
    }

    private static function tooLarge(): never
    {
        throw new SourceLimitExceededException('Source image uses geometry numbers above the limit.');
    }

    private static function refuse(): never
    {
        throw new UnsupportedSourceFormatException('Source image format is not allowed.');
    }
}
