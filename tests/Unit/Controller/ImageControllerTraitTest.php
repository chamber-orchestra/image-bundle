<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Controller;

use ChamberOrchestra\ImageBundle\Controller\ImageControllerTrait;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Exception\UnsupportedSourceFormatException;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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
        }
    }
}
