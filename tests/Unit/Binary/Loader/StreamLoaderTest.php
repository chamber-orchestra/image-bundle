<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Binary\Loader;

use ChamberOrchestra\ImageBundle\Binary\Loader\StreamLoader;
use ChamberOrchestra\ImageBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\ImageBundle\Exception\NotLoadableException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StreamLoaderTest extends TestCase
{
    #[Test]
    public function findReturnsContentFromDataWrapper(): void
    {
        $loader = new StreamLoader('data://text/plain,');

        $result = $loader->find('hello-world');

        self::assertSame('hello-world', $result);
    }

    #[Test]
    public function findThrowsNotLoadableExceptionWhenStreamNotFound(): void
    {
        $loader = new StreamLoader('file://');

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/could not be loaded/i');

        $loader->find('/nonexistent/path/missing-file');
    }

    #[Test]
    public function findThrowsNotLoadableExceptionForDisallowedScheme(): void
    {
        $loader = new StreamLoader('http://');

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/scheme "http" is not allowed/i');

        $loader->find('example.com/image.jpg');
    }

    #[Test]
    public function findAllowsCustomSchemes(): void
    {
        $loader = new StreamLoader('data://text/plain,', null, ['file', 'data', 'http']);

        $result = $loader->find('custom-test');

        self::assertSame('custom-test', $result);
    }

    #[Test]
    public function constructorThrowsInvalidArgumentExceptionForInvalidContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/no valid resource/i');

        new StreamLoader('data://', 'not-a-resource');
    }

    #[Test]
    public function constructorAcceptsNullContext(): void
    {
        $loader = new StreamLoader('data://text/plain,', null);

        $result = $loader->find('test');

        self::assertSame('test', $result);
    }

    #[Test]
    public function findUsesStreamContextWhenProvided(): void
    {
        $context = \stream_context_create([]);
        $loader = new StreamLoader('data://text/plain,', $context);

        $result = $loader->find('with-context');

        self::assertSame('with-context', $result);
    }

    #[Test]
    public function getNameReturnsStream(): void
    {
        $loader = new StreamLoader('data://');

        self::assertSame('stream', $loader->getName());
    }

    #[Test]
    public function findPrefixesPathWithWrapperPrefix(): void
    {
        $loader = new StreamLoader('data://text/plain,prefix-');

        $result = $loader->find('suffix');

        self::assertSame('prefix-suffix', $result);
    }

    #[Test]
    public function findRejectsCompactDataSchemeWhenNotAllowed(): void
    {
        // data: (without //) should be caught when data is not in the allowlist
        $loader = new StreamLoader('', null, ['file']);

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/scheme "data" is not allowed/i');

        $loader->find('data:text/plain,hello');
    }

    #[Test]
    public function findRejectsAbsolutePathWhenFileNotAllowed(): void
    {
        // Bare absolute paths are implicit "file" scheme
        $loader = new StreamLoader('', null, ['https']);

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/scheme "file" is not allowed/i');

        $loader->find('/etc/hosts');
    }

    #[Test]
    public function findRejectsRelativePathWhenFileNotAllowed(): void
    {
        $loader = new StreamLoader('', null, ['https']);

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/scheme "file" is not allowed/i');

        $loader->find('relative/path.jpg');
    }

    #[Test]
    public function findAllowsCompactDataSchemeWhenInAllowlist(): void
    {
        $loader = new StreamLoader('', null, ['data']);

        $result = $loader->find('data:text/plain,hello');

        self::assertSame('hello', $result);
    }

    #[Test]
    public function findRejectsPhpScheme(): void
    {
        $loader = new StreamLoader('', null, ['file']);

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessageMatches('/scheme "php" is not allowed/i');

        $loader->find('php://filter/convert.base64-encode/resource=/etc/passwd');
    }

    #[Test]
    public function findDoesNotReplaceTheGlobalErrorHandlerWhileLoading(): void
    {
        ProbeStreamWrapper::register();
        $mine = static fn (): bool => false;
        \set_error_handler($mine);

        try {
            (new StreamLoader('probe://', null, ['probe']))->find('image');
            $seen = ProbeStreamWrapper::$handlerDuringOpen;
        } finally {
            \restore_error_handler();
            ProbeStreamWrapper::unregister();
        }

        self::assertSame($mine, $seen, 'the loader must not install its own error handler');
    }

    #[Test]
    public function unrelatedDiagnosticsDuringALoadDoNotFailIt(): void
    {
        ProbeStreamWrapper::register();
        ProbeStreamWrapper::$emit = \E_USER_DEPRECATED;
        $handled = [];
        \set_error_handler(static function (int $severity, string $message) use (&$handled): bool {
            $handled[] = $message;

            return true;
        });

        try {
            $content = (new StreamLoader('probe://', null, ['probe']))->find('image');
        } finally {
            \restore_error_handler();
            ProbeStreamWrapper::unregister();
            ProbeStreamWrapper::$emit = null;
        }

        self::assertSame('probe-content', $content);
        self::assertSame(['probe deprecation'], $handled, 'the application error handler still sees the diagnostic');
    }

    #[Test]
    public function failedOpenReportsTheStreamReasonAndLeavesNoErrorBehind(): void
    {
        $loader = new StreamLoader('file://');

        try {
            $loader->find('/nonexistent/dir/missing');
            self::fail('NotLoadableException expected');
        } catch (NotLoadableException $e) {
            self::assertStringContainsString('/nonexistent/dir/missing', $e->getMessage());
            self::assertMatchesRegularExpression('/No such file|failed to open/i', $e->getMessage());
        }
    }
}

/**
 * @internal
 */
final class ProbeStreamWrapper
{
    public static ?int $emit = null;
    public static mixed $handlerDuringOpen = null;
    /** @var resource|null */
    public $context;
    private int $position = 0;

    public static function register(): void
    {
        \stream_wrapper_register('probe', self::class);
    }

    public static function unregister(): void
    {
        \stream_wrapper_unregister('probe');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$handlerDuringOpen = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();

        if (null !== self::$emit) {
            \trigger_error('probe deprecation', self::$emit);
        }

        return true;
    }

    public function stream_read(int $count): string|false
    {
        $data = \substr('probe-content', $this->position, $count);
        $this->position += \strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->position >= \strlen('probe-content');
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
