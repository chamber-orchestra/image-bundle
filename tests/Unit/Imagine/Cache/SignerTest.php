<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Imagine\Cache;

use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SignerTest extends TestCase
{
    private Signer $signer;

    protected function setUp(): void
    {
        $this->signer = new Signer();
    }

    #[Test]
    public function signReturnsConsistentHash(): void
    {
        $hash1 = $this->signer->sign('images/photo.jpg', 'test-secret', []);
        $hash2 = $this->signer->sign('images/photo.jpg', 'test-secret', []);

        self::assertSame($hash1, $hash2);
    }

    #[Test]
    public function signReturnsDifferentHashForDifferentPaths(): void
    {
        $hash1 = $this->signer->sign('images/photo1.jpg', 'test-secret', []);
        $hash2 = $this->signer->sign('images/photo2.jpg', 'test-secret', []);

        self::assertNotSame($hash1, $hash2);
    }

    #[Test]
    public function signWithRuntimeConfigReturnsDifferentHash(): void
    {
        $hash1 = $this->signer->sign('images/photo.jpg', 'test-secret', []);
        $hash2 = $this->signer->sign('images/photo.jpg', 'test-secret', ['fit' => ['width' => 100]]);

        self::assertNotSame($hash1, $hash2);
    }

    #[Test]
    public function checkReturnsTrueForValidHash(): void
    {
        $hash = $this->signer->sign('images/photo.jpg', 'test-secret', []);

        self::assertTrue($this->signer->check($hash, 'images/photo.jpg', 'test-secret', []));
    }

    #[Test]
    public function checkReturnsFalseForInvalidHash(): void
    {
        self::assertFalse($this->signer->check('invalid-hash', 'images/photo.jpg', 'test-secret', []));
    }

    #[Test]
    public function checkWithRuntimeConfigValidates(): void
    {
        $config = ['fit' => ['width' => 200, 'height' => 150]];
        $hash = $this->signer->sign('images/photo.jpg', 'test-secret', $config);

        self::assertTrue($this->signer->check($hash, 'images/photo.jpg', 'test-secret', $config));
        self::assertFalse($this->signer->check($hash, 'images/photo.jpg', 'test-secret', []));
    }

    #[Test]
    public function getSignedPrefixIsConsistent(): void
    {
        $prefix1 = $this->signer->getSignedPrefix('images/photo.jpg', 'test-secret');
        $prefix2 = $this->signer->getSignedPrefix('images/photo.jpg', 'test-secret');

        self::assertSame($prefix1, $prefix2);
    }

    #[Test]
    public function getSignedPrefixDiffersForDifferentPaths(): void
    {
        $prefix1 = $this->signer->getSignedPrefix('images/photo1.jpg', 'test-secret');
        $prefix2 = $this->signer->getSignedPrefix('images/photo2.jpg', 'test-secret');

        self::assertNotSame($prefix1, $prefix2);
    }

    #[Test]
    public function signContainsPrefix(): void
    {
        $prefix = $this->signer->getSignedPrefix('images/photo.jpg', 'test-secret');
        $sign = $this->signer->sign('images/photo.jpg', 'test-secret', []);

        self::assertStringStartsWith($prefix.'/', $sign);
    }

    #[Test]
    public function differentSecretProducesDifferentHashes(): void
    {
        $hash1 = $this->signer->sign('images/photo.jpg', 'test-secret', []);
        $hash2 = $this->signer->sign('images/photo.jpg', 'different-secret', []);

        self::assertNotSame($hash1, $hash2);
    }

    #[Test]
    public function signStripsLeadingSlash(): void
    {
        $hash1 = $this->signer->sign('/images/photo.jpg', 'test-secret', []);
        $hash2 = $this->signer->sign('images/photo.jpg', 'test-secret', []);

        self::assertSame($hash1, $hash2);
    }

    #[Test]
    public function differentSecretProducesDifferentPrefixes(): void
    {
        $prefix1 = $this->signer->getSignedPrefix('images/photo.jpg', 'test-secret');
        $prefix2 = $this->signer->getSignedPrefix('images/photo.jpg', 'other-secret');

        self::assertNotSame($prefix1, $prefix2);
    }

    #[Test]
    public function hashSegmentsAre16CharactersLong(): void
    {
        $hash = $this->signer->sign('images/photo.jpg', 'test-secret', []);
        [$pathHash, $optionsHash] = \explode('/', $hash);

        self::assertSame(16, \strlen($pathHash));
        self::assertSame(16, \strlen($optionsHash));
    }

    #[Test]
    public function hashUsesBase64urlCharactersOnly(): void
    {
        $hash = $this->signer->sign('images/photo.jpg', 'test-secret', ['fit' => ['width' => 100]]);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}\/[A-Za-z0-9_-]{16}$/', $hash);
    }

    #[Test]
    public function prefixIs16CharactersLong(): void
    {
        $prefix = $this->signer->getSignedPrefix('images/photo.jpg', 'test-secret');

        self::assertSame(16, \strlen($prefix));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}$/', $prefix);
    }

    #[Test]
    public function halvesOfDifferentSignaturesCannotBeCombined(): void
    {
        [$pathHash] = \explode('/', $this->signer->sign('a.jpg', 'secret', ['fit' => ['width' => 1]]));
        [, $optionsHash] = \explode('/', $this->signer->sign('b.jpg', 'secret', ['fit' => ['width' => 2]]));

        self::assertFalse($this->signer->check($pathHash.'/'.$optionsHash, 'a.jpg', 'secret', ['fit' => ['width' => 2]]));
    }

    #[Test]
    public function contextIsBoundBySignature(): void
    {
        $context = ['filter' => 'thumbnail', 'resolver' => 'default', 'version' => '1'];
        $hash = $this->signer->sign('a.jpg', 'secret', ['fit' => ['width' => 1]], $context);

        self::assertTrue($this->signer->check($hash, 'a.jpg', 'secret', ['fit' => ['width' => 1]], $context));
        foreach (['filter' => 'hero', 'resolver' => 's3', 'version' => '2'] as $key => $value) {
            self::assertFalse(
                $this->signer->check($hash, 'a.jpg', 'secret', ['fit' => ['width' => 1]], [$key => $value] + $context),
                $key,
            );
        }
    }

    #[Test]
    public function pathHalfIsStablePrefixIndependentOfConfigResolverAndVersion(): void
    {
        $context = ['filter' => 'thumbnail', 'resolver' => 'default', 'version' => '1'];

        self::assertSame(
            \explode('/', $this->signer->sign('/a.jpg', 'secret', ['fit' => ['width' => 1]], $context))[0],
            $this->signer->getSignedPrefix('a.jpg', 'secret', ['filter' => 'thumbnail']),
        );
        self::assertNotSame(
            $this->signer->getSignedPrefix('a.jpg', 'secret', ['filter' => 'thumbnail']),
            $this->signer->getSignedPrefix('a.jpg', 'secret', ['filter' => 'hero']),
        );
    }

    #[Test]
    public function fieldBoundariesAreUnambiguous(): void
    {
        self::assertNotSame(
            $this->signer->sign('a.jpg', 'secret', [], ['filter' => 'x', 'resolver' => 'y']),
            $this->signer->sign('a.jpg', 'secret', [], ['filter' => 'xy', 'resolver' => '']),
        );
        self::assertNotSame(
            $this->signer->sign('a.jpg', 'secret', ['a' => ['b' => '1']]),
            $this->signer->sign('a.jpg', 'secret', ['a' => '1', 'b' => '1']),
        );
    }

    #[Test]
    public function scalarTypesAreCanonicalisedAsStringsAndKeysAreSorted(): void
    {
        self::assertSame(
            $this->signer->sign('a.jpg', 'secret', ['fit' => ['width' => '800', 'height' => '600']]),
            $this->signer->sign('a.jpg', 'secret', ['fit' => ['height' => 600, 'width' => 800]]),
        );
    }

    /**
     * Test vector shared with the README client implementations (TypeScript, Swift, Kotlin).
     */
    #[Test]
    public function matchesTheDocumentedTestVector(): void
    {
        self::assertSame(
            '6LlT6NfdwpMvhO76/6Y7BuxFd2Z-X-c7M',
            $this->signer->sign(
                '/scores/moonlight_sonata.jpg',
                'client-secret',
                ['processors' => ['fit' => ['width' => 800, 'height' => 600, 'density' => 2]], 'output' => ['quality' => 85, 'format' => 'webp']],
                ['filter' => 'client', 'resolver' => 'default', 'version' => '1'],
            ),
        );
    }
}
