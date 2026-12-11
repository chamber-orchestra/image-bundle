<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Imagine\Cache;

/**
 * Signing protocol v2.
 *
 * Both halves of the hash (`pathHash/optionsHash`) are HMAC-SHA256 over a canonical,
 * length-prefixed payload (see README "Signing protocol"):
 *
 *   pathHash    = H(enc("chamber-image-v2") enc("path")    enc(path) enc(filter))
 *   optionsHash = H(enc("chamber-image-v2") enc("options") enc(path) enc(filter) enc(resolver) enc(version) node(config))
 *
 * where enc(s) = "<byte length>:<s>", node(array) = "m<count>:" + sorted(enc(key) node(value)) and
 * node(scalar) = "s" enc((string) value). The options half binds the path, so halves of different
 * signatures cannot be combined; the path half depends only on path and filter, so it stays a stable
 * prefix for invalidating every variant of a source.
 */
readonly class Signer implements SignerInterface
{
    private const string DOMAIN = 'chamber-image-v2';

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $context filter, resolver and version (pipeline fingerprint) bound by the signature
     */
    public function sign(string $path, string $secret, array $config, array $context = []): string
    {
        $path = \ltrim($path, '/');
        $filter = $context['filter'] ?? '';

        return $this->hash(self::enc(self::DOMAIN).self::enc('path').self::enc($path).self::enc($filter), $secret)
            .'/'
            .$this->hash(
                self::enc(self::DOMAIN).self::enc('options').self::enc($path).self::enc($filter)
                .self::enc($context['resolver'] ?? '').self::enc($context['version'] ?? '').self::node($config),
                $secret,
            );
    }

    /**
     * @param array<string, string> $context
     */
    public function getSignedPrefix(string $path, string $secret, array $context = []): string
    {
        return \explode('/', $this->sign($path, $secret, [], $context), 2)[0];
    }

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $context
     */
    public function check(string $hash, string $path, string $secret, array $config, array $context = []): bool
    {
        return \hash_equals($this->sign($path, $secret, $config, $context), $hash);
    }

    private function hash(string $payload, string $secret): string
    {
        $raw = \hash_hmac('sha256', $payload, $secret, true);

        // base64url encoding (RFC 4648 §5) — no character stripping needed
        return \substr(\rtrim(\strtr(\base64_encode($raw), '+/', '-_'), '='), 0, 16);
    }

    private static function enc(string $value): string
    {
        return \strlen($value).':'.$value;
    }

    private static function node(mixed $value): string
    {
        if (!\is_array($value)) {
            return 's'.self::enc(\is_scalar($value) ? (string) $value : '');
        }

        $entries = [];
        foreach ($value as $key => $item) {
            $entries[(string) $key] = $item;
        }
        \ksort($entries, \SORT_STRING);

        $out = 'm'.\count($entries).':';
        foreach ($entries as $key => $item) {
            $out .= self::enc((string) $key).self::node($item);
        }

        return $out;
    }
}
