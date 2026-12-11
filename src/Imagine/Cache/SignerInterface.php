<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Imagine\Cache;

interface SignerInterface
{
    /**
     * Return the hash for path and runtime config.
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $context filter, resolver and version (pipeline fingerprint) bound by the signature
     */
    public function sign(string $path, string $secret, array $config, array $context = []): string;

    /**
     * Returns base prefix for path (and filter) shared by every variant of that source.
     *
     * @param array<string, string> $context
     */
    public function getSignedPrefix(string $path, string $secret, array $context = []): string;

    /**
     * Check hash is correct.
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $context
     */
    public function check(string $hash, string $path, string $secret, array $config, array $context = []): bool;
}
