<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Concurrency;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Real parallel PHP processes sharing a file lock store and a web root.
 */
class GenerationLockProcessTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir().'/image_bundle_genlock_'.\uniqid();
        \mkdir($this->dir.'/web', 0755, true);
        \mkdir($this->dir.'/locks', 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Test]
    public function sameKeyIsGeneratedOnceAcrossProcesses(): void
    {
        $this->runWorkers(\array_fill(0, 4, 'scores/a.jpg'));

        self::assertSame(1, $this->countEvents('start', 'scores/a.jpg'));
        self::assertSame(1, $this->countEvents('end', 'scores/a.jpg'));
    }

    #[Test]
    public function differentKeysAreGeneratedInParallel(): void
    {
        $this->runWorkers(['scores/a.jpg', 'scores/b.jpg']);

        $events = $this->events();
        self::assertCount(4, $events);
        // both started before either finished => the lock does not serialise unrelated keys
        $starts = \array_column(\array_filter($events, static fn (array $e): bool => 'start' === $e[0]), 2);
        $ends = \array_column(\array_filter($events, static fn (array $e): bool => 'end' === $e[0]), 2);
        self::assertLessThan(\min($ends), \max($starts));
    }

    #[Test]
    public function withoutLockSameKeyIsGeneratedByEveryProcess(): void
    {
        $this->runWorkers(\array_fill(0, 4, 'scores/a.jpg'), true);

        self::assertGreaterThan(1, $this->countEvents('start', 'scores/a.jpg'));
    }

    /**
     * @param list<string> $paths
     */
    private function runWorkers(array $paths, bool $noLock = false): void
    {
        $processes = [];
        foreach ($paths as $path) {
            $args = [\PHP_BINARY, __DIR__.'/generate_worker.php', $this->dir.'/web', $this->dir.'/locks', $this->dir.'/log', $path, '600'];
            if ($noLock) {
                $args[] = 'no-lock';
            }
            $processes[] = $process = new Process($args);
            $process->start();
        }

        foreach ($processes as $process) {
            $process->wait();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        }
    }

    /**
     * @return list<array{string, string, float}>
     */
    private function events(): array
    {
        $events = [];
        foreach (\file($this->dir.'/log', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$event, $path, $time] = \explode(' ', $line);
            $events[] = [$event, $path, (float) $time];
        }

        return $events;
    }

    private function countEvents(string $event, string $path): int
    {
        return \count(\array_filter($this->events(), static fn (array $e): bool => $e[0] === $event && $e[1] === $path));
    }
}
