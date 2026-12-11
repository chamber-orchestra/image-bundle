<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Controller;

use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Controller\ImageControllerTrait;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Model\FileBinary;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ImageControllerTraitTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function refusals(): iterable
    {
        yield 'limit' => [new SourceLimitExceededException('Source image is 9 bytes, the limit is 1.')];
        yield 'format' => [new UnsupportedSourceFormatException('Source image format is not allowed.')];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function refusedSourceIsAClientError(\Throwable $refusal): void
    {
        $service = $this->createStub(FilterService::class);
        $service->method('processImage')->willThrowException($refusal);

        $controller = new class {
            use ImageControllerTrait;

            public function run(FilterService $service): mixed
            {
                return $this->processAndRespond($service, 'a/b.tif', 'thumb', []);
            }
        };

        try {
            $controller->run($service);
            self::fail('A refused source must not be a success or a server error.');
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertSame($refusal, $e->getPrevious());
            self::assertSame('Source image is not processable.', $e->getMessage());
            self::assertStringNotContainsString('a/b.tif', $e->getMessage());
        }
    }

    #[Test]
    public function aSourceResponseCannotRunScriptOrBeSniffed(): void
    {
        $controller = new class {
            use ImageControllerTrait;

            public function respond(BinaryInterface $binary): Response
            {
                return $this->respondWithSourceBinary($binary);
            }
        };

        $file = \sys_get_temp_dir().'/image_bundle_src_'.\uniqid().'.svg';
        \file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg"/>');

        try {
            foreach ([new Binary('<svg/>', 'image/svg+xml', 'svg'), new FileBinary($file, 'image/svg+xml', 'svg')] as $binary) {
                $response = $controller->respond($binary);

                self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
                self::assertSame("sandbox; default-src 'none'; style-src 'unsafe-inline'", $response->headers->get('Content-Security-Policy'));
                self::assertSame('image/svg+xml', $response->headers->get('Content-Type'));
            }
        } finally {
            @\unlink($file);
        }
    }
}
