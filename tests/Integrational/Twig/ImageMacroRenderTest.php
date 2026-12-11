<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Twig;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Integrational\TwigKernel;
use Twig\Environment;

/**
 * The macros of the bundle rendered by the real Twig of a Symfony kernel in the debug mode (the filters of the bundle, asset(), trans, strict variables).
 * The same scenarios run on the stable Twig 3 and on the Twig 4 beta.
 */
final class ImageMacroRenderTest extends KernelTestCase
{
    private const string EVIL = '<img src=x onerror=alert(1)>';
    private const string IMPORT = '{% import "@ChamberOrchestraImage/macro/image.html.twig" as image %}';

    protected static function getKernelClass(): string
    {
        return TwigKernel::class;
    }

    private function render(string $template, array $context = []): string
    {
        self::bootKernel(['debug' => true]);
        /** @var Environment $twig */
        $twig = self::getContainer()->get('test.twig');

        return $twig->createTemplate(self::IMPORT.$template)->render($context);
    }

    #[Test]
    public function fitRendersThePictureWithTheSignedUrlsOfTheCache(): void
    {
        $html = $this->render('{{ image.fit(src, 100, 50, {alt: "A"}) }}', ['src' => 'a/b c.jpg']);

        self::assertSame(1, \substr_count($html, '<picture'));
        self::assertSame(3, \substr_count($html, '<source'));
        self::assertStringContainsString('type="image/avif"', $html);
        self::assertStringContainsString('type="image/webp"', $html);
        self::assertStringContainsString('src="/_media/default/', $html);
        self::assertStringContainsString('a/b%20c.jpg', $html);
        self::assertStringContainsString('alt="A" width="100" height="50"', \str_replace(['style="height: auto" loading="lazy" decoding="async"'], '', $html));
    }

    #[Test]
    public function theOptionalArgumentsOfTheMacrosAreOptional(): void
    {
        $html = $this->render('{{ image.fit(src, 100, 50) }}{{ image.fill(src, 100, 50) }}', ['src' => 'a.jpg']);

        self::assertSame(2, \substr_count($html, '<picture'));
        self::assertStringContainsString('width="100" height="50"', $html);
    }

    #[Test]
    public function aFileObjectIsReadByItsUri(): void
    {
        $file = new class {
            public string $uri = 'dir/photo.png';
        };
        $html = $this->render('{{ image.fill(file, 10, 10) }}', ['file' => $file]);

        self::assertStringContainsString('dir/photo.png', $html);
    }

    #[Test]
    public function valuesOfTheAttributesAreEscaped(): void
    {
        $html = $this->render('{{ image.fit(src, 100, 50, {alt: evil, title: evil}, {class: evil}) }}', ['src' => 'a.jpg', 'evil' => self::EVIL]);

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('alt="&lt;img src=x onerror=alert(1)&gt;"', $html);
        // `title` goes through the translator, the domain of the macro is its own (the default one)
        self::assertStringContainsString('title="&lt;img src=x onerror=alert(1)&gt;"', $html);
        self::assertMatchesRegularExpression('#<picture\s+class="&lt;img src=x onerror=alert\(1\)&gt;"#', $html);
    }

    #[Test]
    public function aBooleanAttributeIsWrittenOnceAndFalseIsOmitted(): void
    {
        $html = $this->render('{{ image.attributes({hidden: true, disabled: false, id: "x"}) }}');

        self::assertSame(' hidden="hidden" id="x"', \preg_replace('/\s+/', ' ', $html));
    }

    #[Test]
    public function theSourceOfTheCssVariantsIsEscapedForCssAndHtml(): void
    {
        $html = $this->render('<i {{ image.css_fit(src, 10, 10) }}></i><i {{ image.css_fill(src, 10, 10, false) }}></i>', ['src' => "a'\"><script>.jpg"]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('--bg-url:', $html);
        self::assertStringContainsString('--bg-url-3x:', $html);
        self::assertSame(1, \substr_count($html, '--bg-url-3x:'));
    }
}
