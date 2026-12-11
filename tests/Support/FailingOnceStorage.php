<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Support;

use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use ChamberOrchestra\FileBundle\Storage\FileSystemStorage;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\VersionAwareStorageInterface;
use Symfony\Component\HttpFoundation\File\File;

/**
 * A file system storage whose next $failRemove removals throw.
 */
final class FailingOnceStorage implements StorageInterface, VersionAwareStorageInterface
{
    public int $failRemove = 0;

    public function __construct(private readonly FileSystemStorage $inner)
    {
    }

    public function upload(File $file, NamingStrategyInterface $namingStrategy, string $prefix = ''): string
    {
        return $this->inner->upload($file, $namingStrategy, $prefix);
    }

    public function remove(string $resolvedPath): bool
    {
        if ($this->failRemove > 0) {
            --$this->failRemove;

            throw new \RuntimeException('storage down');
        }

        return $this->inner->remove($resolvedPath);
    }

    public function resolvePath(string $path): string
    {
        return $this->inner->resolvePath($path);
    }

    public function resolveRelativePath(string $path, string $prefix = ''): string
    {
        return $this->inner->resolveRelativePath($path, $prefix);
    }

    public function resolveUri(string $path): ?string
    {
        return $this->inner->resolveUri($path);
    }

    public function download(string $relativePath, string $targetPath): void
    {
        $this->inner->download($relativePath, $targetPath);
    }

    public function version(string $resolvedPath): string
    {
        return $this->inner->version($resolvedPath);
    }
}
