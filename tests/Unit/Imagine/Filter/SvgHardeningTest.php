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
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SvgInspector;
use ChamberOrchestra\ImageBundle\Model\Binary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Second review round: case variants of the sizing attributes, geometry numbers outside the pixel budget, comments and
 * processing instructions inside the root. Pure PHP (libxml): no Imagick needed.
 */
class SvgHardeningTest extends TestCase
{
    /** SVG is an option: the tests that exercise it enable it the way an application does. */
    private const array FORMATS = ['png', 'webp', 'jpeg', 'svg', 'avif', 'heic'];

    private const NS = 'xmlns="http://www.w3.org/2000/svg"';

    private static function svg(string $attributes, string $body = ''): string
    {
        return '<svg '.self::NS.' '.$attributes.'>'.$body.'</svg>';
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function duplicateSizing(): iterable
    {
        yield 'WIDTH after' => ['width="1" height="1" WIDTH="12000" HEIGHT="12000"'];
        yield 'WIDTH before' => ['WIDTH="12000" HEIGHT="12000" width="1" height="1"'];
        yield 'viewbox twice' => ['viewBox="0 0 10 10" viewbox="0 0 12000 12000"'];
        yield 'prefixed duplicate' => ['xmlns:x="urn:x" width="1" height="1" x:width="12000"'];
        yield 'preserveAspectRatio twice' => ['viewBox="0 0 1 1" preserveAspectRatio="none" PRESERVEASPECTRATIO="xMidYMid"'];
    }

    #[Test]
    #[DataProvider('duplicateSizing')]
    public function twoSizingAttributesOfTheSameLowerCasedNameAreRefused(string $attributes): void
    {
        $this->expectException(UnsupportedSourceFormatException::class);
        SvgInspector::inspect(self::svg($attributes));
    }

    #[Test]
    public function aSingleCaseVariantIsMeasuredAndRewrittenToLowerCase(): void
    {
        // ImageMagick compares attribute names case-insensitively: the pixel budget must see WIDTH too
        $limits = new SourceLimits(maxPixels: 1_000_000, formats: self::FORMATS);
        try {
            $limits->assertAcceptable(new Binary(self::svg('WIDTH="3000" HEIGHT="3000"'), 'image/svg+xml', 'svg'));
            self::fail('3000x3000 exceeds 1,000,000 pixels');
        } catch (SourceLimitExceededException) {
        }

        [$xml, $size] = SvgInspector::inspect(self::svg('Width="30" HEIGHT="20" ViewBox="0 0 3 2" preserveASPECTratio="none"'));
        self::assertSame([30.0, 20.0], $size);
        self::assertStringContainsString(' width="30"', $xml);
        self::assertStringContainsString(' height="20"', $xml);
        self::assertStringContainsString('viewBox="0 0 3 2"', $xml);
        self::assertDoesNotMatchRegularExpression('/Width|HEIGHT|ViewBox|preserve/i', \str_replace(['width="30"', 'height="20"', 'viewBox="0 0 3 2"'], '', $xml));
    }

    #[Test]
    public function aNestedSvgThatSizesItselfIsRefused(): void
    {
        $this->expectException(UnsupportedSourceFormatException::class);
        SvgInspector::inspect(self::svg('width="20" height="20"', '<svg width="20000" height="20000" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>'));
    }

    #[Test]
    public function aNestedSvgWithoutSizingIsAccepted(): void
    {
        self::assertNotNull(SvgInspector::inspect(self::svg('width="20" height="20"', '<svg x="1" y="1"><rect width="1" height="1"/></svg>')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bombs(): iterable
    {
        $o = 'width="20" height="20"';
        yield 'stroke-width attribute' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="1e8"/>')];
        yield 'stroke-width just over' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="10001"/>')];
        yield 'stroke-width with a unit' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="1e8px"/>')];
        yield 'stroke-width in inches' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="200in"/>')];
        yield 'stroke-width in the style attribute' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" style="stroke-width:1e8"/>')];
        yield 'stroke-width in the style attribute, upper case' => [self::svg($o, '<path d="M0 0 L20 20" style="STROKE-WIDTH : 1E8 !important"/>')];
        yield 'stroke-width in a style block' => [self::svg($o, '<style>path{stroke:black;stroke-width:1e8}</style><path d="M0 0 L20 20"/>')];
        yield 'stroke-width in a CDATA style block' => [self::svg($o, '<style><![CDATA[.a>b{stroke-width:1e8}]]></style>')];
        yield 'scale' => [self::svg($o, '<rect width="20" height="20" transform="scale(1e8)" stroke="black"/>')];
        yield 'scale on a group' => [self::svg($o, '<g transform="scale(1e8)"><rect width="20" height="20" stroke="black"/></g>')];
        yield 'matrix' => [self::svg($o, '<rect width="20" height="20" transform="matrix(1e8 0 0 1 0 0)"/>')];
        yield 'translate' => [self::svg($o, '<rect width="20" height="20" transform="translate(1e8)"/>')];
        yield 'skewX' => [self::svg($o, '<rect width="20" height="20" transform="skewX(89.99999)"/>')];
        yield 'transform in the style attribute' => [self::svg($o, '<rect width="20" height="20" style="transform:scale(1e8)"/>')];
        yield 'two factors inside the bound that multiply past it' => [self::svg($o, '<g transform="scale(9000)"><g transform="scale(9000)"><rect width="1" height="1"/></g></g>')];
        yield 'stroke times scale' => [self::svg($o, '<g transform="scale(5000)"><path d="M0 0 L1 1" stroke-width="5000" stroke="black"/></g>')];
        yield 'inherited stroke times scale' => [self::svg($o, '<g stroke-width="5000"><g transform="scale(5000)"><path d="M0 0 L1 1" stroke="black"/></g></g>')];
        yield 'viewBox scale times stroke' => [self::svg('width="20" height="20" viewBox="0 0 0.002 0.002"', '<path d="M0 0 L1 1" stroke-width="5000" stroke="black"/>')];
        yield 'circle radius' => [self::svg($o, '<circle r="1e6" fill="red"/>')];
        yield 'ellipse ry' => [self::svg($o, '<ellipse rx="1" ry="1e6" fill="red"/>')];
        yield 'rect rx' => [self::svg($o, '<rect width="20" height="20" rx="1e6"/>')];
        yield 'font-size' => [self::svg($o, '<text font-size="1e6">A</text>')];
        yield 'font shorthand' => [self::svg($o, '<text style="font: 1e6px serif">A</text>')];
        yield 'font-size in a style block' => [self::svg($o, '<style>text{font-size:1e6em}</style><text>A</text>')];
    }

    #[Test]
    #[DataProvider('bombs')]
    public function geometryNumbersBeyondTheBoundAreALimitBreach(string $xml): void
    {
        $this->expectException(SourceLimitExceededException::class);
        SvgInspector::inspect($xml);
    }

    /**
     * @return iterable<string, array{string}> ImageMagick would read them with strtod or apply them somewhere unknown
     */
    public static function unreadable(): iterable
    {
        $o = 'width="20" height="20"';
        yield 'stroke-width not a number' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="0x1p40"/>')];
        yield 'stroke-width inf' => [self::svg($o, '<path d="M0 0 L20 20" stroke="black" stroke-width="inf"/>')];
        yield 'stroke-width through a comment in the style' => [self::svg($o, '<path d="M0 0 L20 20" style="stroke-width:1/**/e8"/>')];
        yield 'transform in a style block' => [self::svg($o, '<style>rect{transform:scale(2)}</style><rect width="20" height="20"/>')];
        yield 'transform garbage' => [self::svg($o, '<rect width="20" height="20" transform="scale(1e8) foo"/>')];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function numbersThatAreNotPlainAreRefused(string $xml): void
    {
        $this->expectException(UnsupportedSourceFormatException::class);
        SvgInspector::inspect($xml);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function legitimate(): iterable
    {
        yield 'icon' => [self::svg('width="24" height="24" viewBox="0 0 24 24"', '<path d="M0 0 L2000000 2000000" stroke="black" stroke-width="2" fill="none"/><circle cx="12" cy="12" r="10"/>')];
        yield 'scaled up icon' => [self::svg('width="512" height="512" viewBox="0 0 24 24"', '<g transform="translate(1 2) scale(.5) rotate(45)"><rect width="10" height="10" rx="2" stroke-width="2"/></g>')];
        yield 'matrix with commas' => [self::svg('width="20" height="20"', '<rect width="2" height="2" transform="matrix(1,0,0,1,5,5)"/>')];
        yield 'keywords and styles' => [self::svg('width="20" height="20"', '<style>.a{fill:red;stroke-width:inherit;font:12px/1.5 sans-serif}</style><text style="font-size:larger;stroke-width:2px">A</text>')];
        yield 'bound exactly' => [self::svg('width="20" height="20"', '<circle r="10000"/>')];
    }

    #[Test]
    #[DataProvider('legitimate')]
    public function ordinaryDocumentsStillPass(string $xml): void
    {
        self::assertNotNull(SvgInspector::inspect($xml));
    }

    #[Test]
    public function theBoundIsConfigurable(): void
    {
        $xml = self::svg('width="20" height="20"', '<path d="M0 0 L20 20" stroke="black" stroke-width="500"/>');
        self::assertNotNull(SvgInspector::inspect($xml));

        $this->expectException(SourceLimitExceededException::class);
        SvgInspector::inspect($xml, 10_000, 100);
    }

    #[Test]
    public function sourceLimitsPassesTheBoundOn(): void
    {
        $xml = self::svg('width="20" height="20"', '<path d="M0 0 L20 20" stroke="black" stroke-width="500"/>');
        $binary = new Binary($xml, 'image/svg+xml', 'svg');
        self::assertNotNull((new SourceLimits(maxSvgNumber: 1000, formats: self::FORMATS))->assertAcceptable($binary));

        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxSvgNumber: 100, formats: self::FORMATS))->assertAcceptable($binary);
    }

    #[Test]
    public function commentsProcessingInstructionsAndCdataDoNotSurviveInsideTheRoot(): void
    {
        $xml = self::svg('viewBox="0 0 10 10"', '<!-- secret --><?php echo 1; ?><?xml-stylesheet href="x"?><style><![CDATA[.a>b{fill:red}]]></style><g><!-- deeper --><text><![CDATA[<b>&]]></text></g>');
        [$clean] = SvgInspector::inspect($xml);

        self::assertStringNotContainsString('<!--', $clean);
        self::assertStringNotContainsString('<?', $clean);
        self::assertStringNotContainsString('CDATA', $clean);
        self::assertStringContainsString('&lt;b&gt;&amp;', $clean);

        $again = new \DOMDocument();
        self::assertTrue($again->loadXML($clean));
        self::assertSame('<b>&', $again->getElementsByTagName('text')->item(0)?->textContent);
    }
}
