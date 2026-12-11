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
 * SVG validation is pure PHP (libxml): none of these tests needs Imagick.
 */
class SvgSourceTest extends TestCase
{
    /** SVG is an option: the tests that exercise it enable it the way an application does. */
    private const array FORMATS = ['png', 'webp', 'jpeg', 'svg', 'avif', 'heic'];

    private const NS = 'xmlns="http://www.w3.org/2000/svg"';
    private const XLINK = 'xmlns:xlink="http://www.w3.org/1999/xlink"';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/image_bundle_svg_'.\uniqid();
        \mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private static function png(int $w = 1, int $h = 1): string
    {
        $chunk = static fn (string $t, string $d): string => \pack('N', \strlen($d)).$t.$d.\pack('N', \crc32($t.$d));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', \pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)).$chunk('IDAT', (string) \gzcompress($w * $h > 1_000_000 ? '' : \str_repeat("\0", $h * ($w + 1)))).$chunk('IEND', '');
    }

    private static function jpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xC0\x00\x0B\x08\x00\x01\x00\x01\x01\x01\x11\x00\xFF\xD9";
    }

    private static function gif(): string
    {
        return 'GIF89a'.\pack('vv', 1, 1)."\x00\x00\x00;";
    }

    private static function webp(): string
    {
        return (string) \base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==', true);
    }

    private static function data(string $bytes, string $type = 'png'): string
    {
        return 'data:image/'.$type.';base64,'.\base64_encode($bytes);
    }

    private static function svg(string $attributes = 'viewBox="0 0 10 10"', string $body = ''): string
    {
        return '<svg '.self::NS.' '.self::XLINK.' '.$attributes.'>'.$body.'</svg>';
    }

    /**
     * @return iterable<string, array{string, int}> source and its exact pixel count
     */
    public static function accepted(): iterable
    {
        yield 'viewBox only' => [self::svg('viewBox="0 0 100 50"'), 5000];
        yield 'px' => [self::svg('width="100px" height="50px"'), 5000];
        yield 'unitless' => [self::svg('width="100" height="50"'), 5000];
        yield 'mm' => [self::svg('width="25.4mm" height="25.4mm"'), 96 * 96];
        yield 'cm' => [self::svg('width="2.54cm" height="2.54cm"'), 96 * 96];
        yield 'in' => [self::svg('width="1in" height="1in"'), 96 * 96];
        yield 'pt' => [self::svg('width="72pt" height="72pt"'), 96 * 96];
        yield 'em' => [self::svg('width="2em" height="1em"'), 32 * 16];
        yield 'percent falls back to the viewBox' => [self::svg('width="100%" height="100%" viewBox="0 0 100 50"'), 5000];
        yield 'width only, height from the viewBox ratio' => [self::svg('width="200" viewBox="0 0 100 50"'), 200 * 100];
        yield 'height only' => [self::svg('height="50" viewBox="0 0 100 50"'), 5000];
        yield 'viewBox with commas' => [self::svg('viewBox="0,0,100,50"'), 5000];
        yield 'BOM, xml declaration and comment' => ["\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"no\"?>\n<!-- made by hand -->\n  ".self::svg('viewBox="0 0 100 50"'), 5000];
        yield 'processing instruction before the root' => ['<?xml version="1.0"?><?xml-stylesheet href="http://evil.example/a.css"?>'.self::svg('viewBox="0 0 100 50"'), 5000];
        yield 'whitespace before the root' => ["\n\t ".self::svg('viewBox="0 0 100 50"'), 5000];
        yield 'internal fragment references' => [self::svg('viewBox="0 0 100 50"', '<defs><linearGradient id="g"/><path id="p" d="M0 0"/></defs><use href="#p"/><use xlink:href="#p"/><rect fill="url(#g)" style="fill:url(#g);stroke:url( \'#g\' )"/>'), 5000];
        yield 'data png image counts its pixels' => [self::svg('viewBox="0 0 100 50"', '<image href="'.self::data(self::png(3, 2)).'" width="1" height="1"/>'), 5006];
        yield 'data jpeg image' => [self::svg('viewBox="0 0 100 50"', '<image xlink:href="'.self::data(self::jpeg(), 'jpeg').'"/>'), 5001];
        yield 'data webp image' => [self::svg('viewBox="0 0 100 50"', '<image href="'.self::data(self::webp(), 'webp').'"/>'), 5001];
        yield 'style element and text' => [self::svg('viewBox="0 0 100 50"', '<style>.a{fill:red}</style><text>hi</text>'), 5000];
        yield 'CDATA style' => [self::svg('viewBox="0 0 100 50"', '<style><![CDATA[.a > b {fill:red}]]></style>'), 5000];
        yield 'namespace prefix' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg" viewBox="0 0 100 50"/>', 5000];
    }

    /**
     * @return iterable<string, array{string}> unsafe or not an SVG: UnsupportedSourceFormatException
     */
    public static function refused(): iterable
    {
        $xxe = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'.self::svg('viewBox="0 0 10 10"', '<text>&xxe;</text>');
        yield 'XXE file' => [$xxe];
        yield 'XXE http' => ['<!DOCTYPE svg [<!ENTITY x SYSTEM "http://evil.example/x">]>'.self::svg('viewBox="0 0 10 10"', '<text>&x;</text>')];
        yield 'parameter entity' => ['<!DOCTYPE svg [<!ENTITY % p SYSTEM "http://evil.example/p.dtd"> %p;]>'.self::svg()];
        yield 'billion laughs' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]>'.self::svg('viewBox="0 0 10 10"', '<text>&c;</text>')];
        yield 'doctype without subset' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'.self::svg()];
        yield 'lowercase doctype' => ['<!doctype svg>'.self::svg()];
        yield 'entity declaration alone' => ['<!ENTITY x "y">'.self::svg()];
        yield 'file href' => [self::svg('viewBox="0 0 10 10"', '<image xlink:href="file:///etc/passwd" width="10" height="10"/>')];
        yield 'http href' => [self::svg('viewBox="0 0 10 10"', '<image xlink:href="http://evil.example/a.png"/>')];
        yield 'https href (SVG2 attribute)' => [self::svg('viewBox="0 0 10 10"', '<image href="https://evil.example/a.png"/>')];
        yield 'ftp href' => [self::svg('viewBox="0 0 10 10"', '<image href="ftp://evil.example/a.png"/>')];
        yield 'php stream href' => [self::svg('viewBox="0 0 10 10"', '<image href="php://filter/resource=/etc/passwd"/>')];
        yield 'relative path href' => [self::svg('viewBox="0 0 10 10"', '<image href="../../etc/passwd"/>')];
        yield 'protocol-relative href' => [self::svg('viewBox="0 0 10 10"', '<image href="//evil.example/a.png"/>')];
        yield 'use of another file' => [self::svg('viewBox="0 0 10 10"', '<use href="other.svg#a"/>')];
        yield 'use with xlink:href of another file' => [self::svg('viewBox="0 0 10 10"', '<use xlink:href="http://evil.example/a.svg#a"/>')];
        yield 'href in a foreign prefix' => [self::svg('viewBox="0 0 10 10" xmlns:x="http://www.w3.org/1999/xlink"', '<image x:href="http://evil.example/a.png"/>')];
        yield 'href with entity-encoded scheme' => [self::svg('viewBox="0 0 10 10"', '<image href="&#x68;ttp://evil.example/a.png"/>')];
        yield 'empty href' => [self::svg('viewBox="0 0 10 10"', '<image href=""/>')];
        yield 'data svg image' => [self::svg('viewBox="0 0 10 10"', '<image href="data:image/svg+xml;base64,PHN2Zy8+"/>')];
        yield 'data text/html' => [self::svg('viewBox="0 0 10 10"', '<image href="data:text/html;base64,PGh0bWw+"/>')];
        yield 'data png with a non-png payload' => [self::svg('viewBox="0 0 10 10"', '<image href="data:image/png;base64,'.\base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>').'"/>')];
        yield 'data png not base64' => [self::svg('viewBox="0 0 10 10"', '<image href="data:image/png,abc"/>')];
        yield 'css url http' => [self::svg('viewBox="0 0 10 10"', '<rect style="fill:url(http://evil.example/a.svg#x)"/>')];
        yield 'css url quoted file' => [self::svg('viewBox="0 0 10 10"', '<rect style="background:url(\'file:///etc/passwd\')"/>')];
        yield 'url in a presentation attribute' => [self::svg('viewBox="0 0 10 10"', '<rect fill="url(http://evil.example/a.svg#x)"/>')];
        yield 'url in a style element' => [self::svg('viewBox="0 0 10 10"', '<style>rect{fill:url(http://evil.example/a)}</style>')];
        yield 'css import' => [self::svg('viewBox="0 0 10 10"', '<style>@import url(#a);</style>')];
        yield 'css import with a string' => [self::svg('viewBox="0 0 10 10"', '<style>@import "http://evil.example/a.css";</style>')];
        yield 'css escape' => [self::svg('viewBox="0 0 10 10"', '<style>@\\69mport "http://evil.example/a.css";</style>')];
        yield 'css image-set' => [self::svg('viewBox="0 0 10 10"', '<rect style="background:image-set(\'http://evil.example/a.png\' 1x)"/>')];
        yield 'script' => [self::svg('viewBox="0 0 10 10"', '<script>alert(1)</script>')];
        yield 'script with CDATA' => [self::svg('viewBox="0 0 10 10"', '<script><![CDATA[alert(1)]]></script>')];
        yield 'uppercase-ish script in another prefix' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><s:script>1</s:script></s:svg>'];
        yield 'foreignObject' => [self::svg('viewBox="0 0 10 10"', '<foreignObject width="10" height="10"><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject>')];
        yield 'iframe' => [self::svg('viewBox="0 0 10 10"', '<iframe src="http://evil.example/"/>')];
        yield 'embed' => [self::svg('viewBox="0 0 10 10"', '<embed src="a"/>')];
        yield 'object' => [self::svg('viewBox="0 0 10 10"', '<object data="a"/>')];
        yield 'audio' => [self::svg('viewBox="0 0 10 10"', '<audio src="a"/>')];
        yield 'video' => [self::svg('viewBox="0 0 10 10"', '<video src="a"/>')];
        yield 'onload on the root' => ['<svg '.self::NS.' viewBox="0 0 10 10" onload="alert(1)"/>'];
        yield 'onclick on a child' => [self::svg('viewBox="0 0 10 10"', '<rect onclick="alert(1)"/>')];
        yield 'onbegin on an animation' => [self::svg('viewBox="0 0 10 10"', '<animate onbegin="alert(1)"/>')];
        yield 'javascript: in href' => [self::svg('viewBox="0 0 10 10"', '<a href="javascript:alert(1)"><rect/></a>')];
        yield 'javascript: with whitespace in a value' => [self::svg('viewBox="0 0 10 10"', '<a title="java&#9;script:alert(1)"><rect/></a>')];
        yield 'animate that sets an href' => [self::svg('viewBox="0 0 10 10"', '<a><animate attributeName="href" to="http://evil.example/"/></a>')];
        yield 'set of xlink:href' => [self::svg('viewBox="0 0 10 10"', '<a><set attributeName="xlink:href" to="http://evil.example/"/></a>')];
        yield 'svg only inside a comment' => ['<!-- <svg '.self::NS.' viewBox="0 0 1 1"/> -->'];
        yield 'svg only inside a comment after text' => ['<?xml version="1.0"?><!-- <svg --><html/>'];
        yield 'svg only inside CDATA' => ['<root><![CDATA[<svg '.self::NS.' viewBox="0 0 1 1"/>]]></root>'];
        yield 'html document with an inline svg' => ['<html><body>'.self::svg().'</body></html>'];
        yield 'xhtml document with an inline svg' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body>'.self::svg().'</body></html>'];
        yield 'html5 doctype with an svg' => ['<!DOCTYPE html><html><body>'.self::svg().'</body></html>'];
        yield 'text before the svg' => ['hello '.self::svg()];
        yield 'root without the svg namespace' => ['<svg viewBox="0 0 10 10"/>'];
        yield 'root in another namespace' => ['<svg xmlns="http://example.com/ns" viewBox="0 0 10 10"/>'];
        yield 'svg with a trailing PDF' => [self::svg().'%PDF-1.4 1 0 obj <</Type /Catalog>> endobj'];
        yield 'svg with trailing garbage' => [self::svg().'xyz'];
        yield 'second root element' => [self::svg().self::svg()];
        yield 'PDF with an svg body' => ['%PDF-1.4 '.self::svg()];
        yield 'MVG polyglot' => ["push graphic-context\nviewbox 0 0 640 480\nfill 'url(https://evil.example/x.jpg)'\npop graphic-context"];
        yield 'MSL polyglot' => ['<?xml version="1.0"?><image><read filename="http://evil.example/x"/></image>'];
        yield 'xlink:href with an undeclared prefix' => ['<svg '.self::NS.' width="20" height="20"><image width="20" height="20" xlink:href="/tmp/secret.png"/></svg>'];
        yield 'XLINK:HREF uppercase, undeclared' => ['<svg '.self::NS.' width="20" height="20"><image XLINK:HREF="/tmp/secret.png"/></svg>'];
        yield 'HREF uppercase' => [self::svg('viewBox="0 0 10 10"', '<image HREF="/tmp/secret.png"/>')];
        yield 'href behind two prefixes' => ['<svg '.self::NS.' width="20" height="20"><image foo:xlink:href="/tmp/secret.png"/></svg>'];
        yield 'undeclared prefix on href of a use' => ['<svg '.self::NS.' width="20" height="20"><use a:href="/tmp/x.svg#a"/></svg>'];
        yield 'xlink:image element, undeclared' => ['<svg '.self::NS.' width="20" height="20"><xlink:image href="/tmp/secret.png"/></svg>'];
        yield 'svg:script undeclared prefix' => ['<svg '.self::NS.' width="20" height="20"><svg:script>1</svg:script></svg>'];
        yield 'Script mixed case' => [self::svg('viewBox="0 0 10 10"', '<Script>1</Script>')];
        yield 'FOREIGNOBJECT uppercase' => [self::svg('viewBox="0 0 10 10"', '<FOREIGNOBJECT/>')];
        yield 'foreignObject undeclared prefix' => ['<svg '.self::NS.' width="20" height="20"><x:foreignObject/></svg>'];
        yield 'ONLOAD uppercase' => [self::svg('viewBox="0 0 10 10"', '<rect ONLOAD="1"/>')];
        yield 'onload with a prefix' => [self::svg('viewBox="0 0 10 10"', '<rect x:onload="1"/>')];
        yield 'filter url' => [self::svg('viewBox="0 0 10 10"', '<rect filter="url(/tmp/x.svg#f)"/>')];
        yield 'mask url uppercase' => [self::svg('viewBox="0 0 10 10"', '<rect mask="URL(/tmp/x.svg#f)"/>')];
        yield 'clip-path url' => [self::svg('viewBox="0 0 10 10"', '<rect clip-path="url(file:///etc/passwd)"/>')];
        yield 'marker url' => [self::svg('viewBox="0 0 10 10"', '<path marker-start="url(http://evil.example/m.svg#m)"/>')];
        yield 'stroke url' => [self::svg('viewBox="0 0 10 10"', '<path stroke="url(/tmp/x.svg#m)"/>')];
        yield 'data gif image is not allowed without gif' => [self::svg('viewBox="0 0 10 10"', '<image href="'.self::data(self::gif(), 'gif').'"/>')];
        yield 'data webp with a plain RIFF payload' => [self::svg('viewBox="0 0 10 10"', '<image href="'.self::data('RIFF'.\pack('V', 12).'WAVEfmt '.\str_repeat("\0", 8), 'webp').'"/>')];
        yield 'data png with invalid base64' => [self::svg('viewBox="0 0 10 10"', '<image href="data:image/png;base64,iVBORw0K!!!!"/>')];
        yield 'not well formed' => ['<svg '.self::NS.' viewBox="0 0 10 10"><g></svg>'];
        yield 'NUL byte' => [self::svg('viewBox="0 0 10 10"', "<g\0/>")];
        yield 'UTF-16 BOM' => ["\xFF\xFE<\0s\0v\0g\0/\0>\0"];
        yield 'declared UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>'.self::svg()];
        yield 'declared UTF-16 in an 8-bit stream' => ['<?xml version="1.0" encoding="UTF-16"?>'.self::svg()];
        yield 'just an open angle bracket' => ['<'];
        yield 'empty element tag only' => ['<a/>'];
    }

    /**
     * @return iterable<string, array{string}> dimensions over the pixel limit or unreadable
     */
    public static function overLimit(): iterable
    {
        yield 'width and height 100000' => [self::svg('width="100000" height="100000"')];
        yield 'viewBox bomb' => [self::svg('viewBox="0 0 100000 100000"')];
        yield 'width only against a wide viewBox (rendered as 16000x16000)' => [self::svg('width="16000" viewBox="0 0 1600000 16000"')];
        yield 'height only against a tall viewBox' => [self::svg('height="16000" viewBox="0 0 16000 1600000"')];
        yield 'too many elements' => [self::svg('viewBox="0 0 1 1"', \str_repeat('<g/>', 10_001))];
        yield 'too many data images' => [self::svg('viewBox="0 0 1 1"', \str_repeat('<image href="'.self::data(self::png()).'"/>', 17))];
        yield 'data png with a signature and a broken header' => [self::svg('viewBox="0 0 10 10"', '<image href="'.self::data("\x89PNG\r\n\x1a\n".\str_repeat("\0", 16)).'"/>')];
        yield 'data image bomb' => [self::svg('viewBox="0 0 1 1"', '<image href="'.self::data(self::png(20000, 20000)).'"/>')];
        yield 'viewBox bomb with width only' => [self::svg('width="100000" viewBox="0 0 1 1"')];
        yield 'in units' => [self::svg('width="1000in" height="1000in"')];
        yield 'exponent' => [self::svg('width="1e9" height="1e9"')];
        yield 'overflowing exponent' => [self::svg('width="1e999" height="1"')];
        yield 'no size at all' => [self::svg('')];
        yield 'percent without a viewBox' => [self::svg('width="100%" height="100%"')];
        yield 'width only without a viewBox' => [self::svg('width="10"')];
        yield 'garbage width' => [self::svg('width="abc" height="10"')];
        yield 'negative width' => [self::svg('width="-10" height="10"')];
        yield 'zero width' => [self::svg('width="0" height="10"')];
        yield 'width with a calc' => [self::svg('width="calc(1px+1px)" height="10"')];
        yield 'width with a trailing junk unit' => [self::svg('width="10pxx" height="10"')];
        yield 'degenerate viewBox' => [self::svg('viewBox="0 0 0 0"')];
        yield 'viewBox with three numbers' => [self::svg('viewBox="0 0 10"')];
    }

    #[Test]
    #[DataProvider('accepted')]
    public function aSafeSvgPassesAtTheExactPixelBoundaryForFileAndString(string $svg, int $pixels): void
    {
        $limits = new SourceLimits(maxPixels: $pixels, formats: self::FORMATS);

        foreach ([new Binary($svg, 'image/png', 'png'), new FileBinary($this->write($svg, 'a.png'), 'image/png', 'png')] as $binary) {
            $clean = $limits->assertAcceptable($binary);
            self::assertNotNull($clean);
            self::assertStringStartsWith('<', $clean);
            self::assertStringNotContainsString('<?', $clean);
            self::assertStringNotContainsString('<!--', $clean);
        }
    }

    #[Test]
    #[DataProvider('accepted')]
    public function oneBelowTheBoundaryIsALimitBreach(string $svg, int $pixels): void
    {
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxPixels: $pixels - 1, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
    }

    #[Test]
    #[DataProvider('refused')]
    public function unsafeOrNotSvgIsRefusedForFileAndString(string $source): void
    {
        foreach ([new Binary($source, 'image/svg+xml', 'svg'), new FileBinary($this->write($source, 'a.svg'), 'image/svg+xml', 'svg')] as $binary) {
            try {
                (new SourceLimits(formats: self::FORMATS))->assertAcceptable($binary);
                self::fail('The source must be refused.');
            } catch (UnsupportedSourceFormatException $e) {
                self::assertSame('Source image format is not allowed.', $e->getMessage());
            }
        }
    }

    #[Test]
    #[DataProvider('overLimit')]
    public function bombsAndUnreadableSizesAreALimitBreach(string $svg): void
    {
        foreach ([new Binary($svg, 'image/svg+xml', 'svg'), new FileBinary($this->write($svg, 'a.svg'), 'image/svg+xml', 'svg')] as $binary) {
            try {
                (new SourceLimits(formats: self::FORMATS))->assertAcceptable($binary);
                self::fail('The source must be refused.');
            } catch (SourceLimitExceededException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function safetyIsCheckedEvenWhenAllLimitsAreOff(): void
    {
        $limits = new SourceLimits(0, 0, 0, formats: self::FORMATS);

        self::assertNotNull($limits->assertAcceptable(new Binary(self::svg(''), 'image/svg+xml', 'svg')));

        $this->expectException(UnsupportedSourceFormatException::class);
        $limits->assertAcceptable(new Binary(self::svg('viewBox="0 0 1 1"', '<script/>'), 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function theSvgByteLimitIsItsOwnAndBounded(): void
    {
        $svg = self::svg('viewBox="0 0 1 1"', '<!--'.\str_repeat('x', 2000).'-->');

        (new SourceLimits(maxSvgBytes: 3000, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
        $this->addToAssertionCount(1);

        // over its own limit, although far under source_bytes
        try {
            (new SourceLimits(maxSvgBytes: 1000, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
            self::fail('The source must be refused.');
        } catch (SourceLimitExceededException) {
            $this->addToAssertionCount(1);
        }

        // the default svg limit is 1 MiB
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary(self::svg('viewBox="0 0 1 1"', '<!--'.\str_repeat('x', 1_048_576).'-->'), 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function svgByteLimitZeroFallsBackToSourceBytes(): void
    {
        $svg = self::svg('viewBox="0 0 1 1"', '<!--'.\str_repeat('x', 2000).'-->');

        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxBytes: 1000, maxSvgBytes: 0, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function sourceBytesStillCapsAnSvg(): void
    {
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxBytes: 100, maxSvgBytes: 10_000, formats: self::FORMATS))->assertAcceptable(new Binary(self::svg(), 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function svgIsRefusedWhenNotInTheAllowlist(): void
    {
        $this->expectException(UnsupportedSourceFormatException::class);
        (new SourceLimits(formats: ['png', 'webp', 'jpeg', 'avif', 'heic']))->assertAcceptable(new Binary(self::svg(), 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function theReSerialisedDocumentDropsEverythingOutsideTheRoot(): void
    {
        $clean = (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary(
            "\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<?xml-stylesheet href=\"http://evil.example/a.css\"?><!-- c -->".self::svg('viewBox="0 0 10 10"', '<rect/>').'<!-- tail -->',
            'image/svg+xml',
            'svg',
        ));

        self::assertNotNull($clean);
        self::assertStringStartsWith('<svg ', $clean);
        self::assertStringNotContainsString('stylesheet', $clean);
        self::assertStringNotContainsString('tail', $clean);
        self::assertStringContainsString('<rect/>', $clean);
    }

    #[Test]
    public function aPngSignatureWithAnSvgBodyIsNotAnSvgAndNotAPng(): void
    {
        $polyglot = "\x89PNG\r\n\x1a\n".self::svg('width="10" height="10"');

        // decided by the signature as PNG, whose header does not parse
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary($polyglot, 'image/png', 'png'));
    }

    #[Test]
    public function aPngNamedSvgIsAPngAndAnSvgNamedPngIsAnSvg(): void
    {
        $limits = new SourceLimits(formats: self::FORMATS);

        self::assertNotNull($limits->assertAcceptable(new FileBinary($this->write(self::svg(), 'a.png'), 'image/png', 'png')));
        $this->expectException(UnsupportedSourceFormatException::class);
        $limits->assertAcceptable(new FileBinary($this->write('GIF89a'.\str_repeat("\0", 20), 'a.svg'), 'image/svg+xml', 'svg'));
    }

    #[Test]
    #[DataProvider('refused')]
    public function theDecoderIsNeverCalledForARefusal(string $source): void
    {
        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method(self::anything());

        $this->expectException(UnsupportedSourceFormatException::class);
        $this->manager($imagine)->applyFilter(new Binary($source, 'image/svg+xml', 'svg'), 'f');
    }

    #[Test]
    #[DataProvider('overLimit')]
    public function theDecoderIsNeverCalledForALimitBreach(string $source): void
    {
        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method(self::anything());

        $this->expectException(SourceLimitExceededException::class);
        $this->manager($imagine)->applyFilter(new FileBinary($this->write($source, 'a.svg'), 'image/svg+xml', 'svg'), 'f');
    }

    #[Test]
    public function theDecoderReceivesTheValidatedDocumentNotThePath(): void
    {
        $source = '<?xml version="1.0"?><!-- c -->'.self::svg('viewBox="0 0 10 10"', '<rect/>');
        $clean = (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary($source, 'image/svg+xml', 'svg'));

        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::never())->method('open');
        $imagine->expects(self::once())->method('load')->with($clean)->willThrowException(new \RuntimeException('stop'));

        $this->expectExceptionMessage('stop');
        $this->manager($imagine)->applyFilter(new FileBinary($this->write($source, 'a.svg'), 'image/svg+xml', 'svg'), 'f');
    }

    #[Test]
    public function dataImagesAndTheRasterShareOnePixelBudget(): void
    {
        $svg = self::svg('width="10" height="10"', '<image href="'.self::data(self::png(6, 6)).'"/><image href="'.self::data(self::png(6, 6)).'"/>');

        (new SourceLimits(maxPixels: 172, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxPixels: 171, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function aDataImageOfAnUnlistedFormatIsRefusedButAllowedWithTheFormat(): void
    {
        $svg = self::svg('viewBox="0 0 10 10"', '<image href="'.self::data(self::gif(), 'gif').'"/>');

        self::assertNotNull((new SourceLimits(formats: ['svg', 'gif']))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg')));
        $this->expectException(UnsupportedSourceFormatException::class);
        (new SourceLimits(formats: ['svg', 'png']))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function theElementCapIsConfigurable(): void
    {
        $svg = self::svg('viewBox="0 0 1 1"', \str_repeat('<g/>', 20));

        self::assertNotNull((new SourceLimits(maxSvgElements: 21, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg')));
        $this->expectException(SourceLimitExceededException::class);
        (new SourceLimits(maxSvgElements: 20, formats: self::FORMATS))->assertAcceptable(new Binary($svg, 'image/svg+xml', 'svg'));
    }

    #[Test]
    public function theRenderedSizeIsWrittenExplicitlyOnTheRoot(): void
    {
        $clean = (string) (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary(self::svg('width="200" viewBox="0 0 100 50"', '<rect/>'), 'image/svg+xml', 'svg'));
        $root = (new \DOMDocument());
        $root->loadXML($clean);

        self::assertSame('200', $root->documentElement?->getAttribute('width'));
        self::assertSame('100', $root->documentElement?->getAttribute('height'));

        $clean = (string) (new SourceLimits(formats: self::FORMATS))->assertAcceptable(new Binary(self::svg('viewBox="0 0 100 50"'), 'image/svg+xml', 'svg'));
        self::assertStringContainsString('width="100"', $clean);
        self::assertStringContainsString('height="50"', $clean);
    }

    #[Test]
    public function aPathIsNeverHandedToTheDecoderRelative(): void
    {
        $png = $this->write(self::png(), 'a.png');
        $imagine = $this->createMock(ImagineInterface::class);
        $imagine->expects(self::once())->method('open')->with(\realpath($png))->willThrowException(new \RuntimeException('stop'));

        $this->expectExceptionMessage('stop');
        $this->manager($imagine)->applyFilter(new FileBinary($this->dir.'/./a.png', 'image/png', 'png'), 'f');
    }

    private function manager(ImagineInterface $imagine): FilterManager
    {
        return new FilterManager(
            new FilterConfiguration(['f' => ['resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false, 'exposed' => false, 'processors' => [], 'post_processors' => [], 'output' => ['format' => 'png']]]),
            new ServiceLocator([]),
            new ServiceLocator([]),
            $imagine,
            new MimeTypes(),
            new SourceLimits(formats: self::FORMATS),
        );
    }

    private function write(string $bytes, string $name): string
    {
        \file_put_contents($this->dir.'/'.$name, $bytes);

        return $this->dir.'/'.$name;
    }
}
