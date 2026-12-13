<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\Service;

use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Exception\NonExistingFilterException;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Message\ProcessImageMessage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

readonly class FilterService
{
    public function __construct(
        private DataManager $dataManager,
        private FilterManager $filterManager,
        private CacheManager $cacheManager,
        private FilterConfiguration $filterConfig,
        private ?MessageBusInterface $messageBus = null,
        private ?LockFactory $lockFactory = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function processImage(string $path, string $filter, array $config, ?string $resolver = null): FilterResult
    {
        $cachePath = $this->cacheManager->getPath($path, $config, $filter, $resolver);

        // One existence lookup for a ready preview (was isStored() + getBrowserPath(): two S3 requests on a cold URL cache).
        $url = $this->cacheManager->resolveIfStored($cachePath, $filter, $resolver);
        if (null !== $url) {
            CacheManager::assertSafePath(\ltrim($path, '/'));

            return FilterResult::resolved($url);
        }

        if ($this->isAsync($filter) && null !== $this->messageBus) {
            $binary = $this->dataManager->find($filter, $path);

            if ($this->acquireDispatchLock($cachePath)) {
                $this->messageBus->dispatch(new ProcessImageMessage($path, $filter, $config, $resolver));
            }

            return FilterResult::deferred($binary);
        }

        // The miss is already established above: go straight to the lock (re-checked once it is held).
        return FilterResult::resolved($this->generateUnderLock($path, $filter, $config, $resolver, $cachePath));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function getProcessedImageUrl(string $path, string $filter, array $config, ?string $resolver = null): string
    {
        $cachePath = $this->cacheManager->getPath($path, $config, $filter, $resolver);
        $url = $this->cacheManager->resolveIfStored($cachePath, $filter, $resolver);

        if (null !== $url) {
            return $url;
        }

        return $this->generateUnderLock($path, $filter, $config, $resolver, $cachePath);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function generateUnderLock(string $path, string $filter, array $config, ?string $resolver, string $cachePath): string
    {
        // One generation per cache key across processes: the lock covers generation and publication,
        // and the cache is checked again once the lock is held (another process may have finished).
        $lock = $this->lockFactory?->createLock(
            'image_generate_'.\sha1(($resolver ?? $this->filterConfig->get($filter)['resolver']).'|'.$cachePath),
            ttl: 600,
        );
        $lock?->acquire(blocking: true);

        try {
            $url = $this->cacheManager->resolveIfStored($cachePath, $filter, $resolver);

            if (null === $url) {
                $this->cacheManager->store($this->createFilteredBinary($path, $filter, $config), $cachePath, $filter, $resolver);
                $url = $this->cacheManager->getBrowserPath($path, $filter, $config, $resolver);
            }
        } finally {
            $lock?->release();
        }

        return $url;
    }

    private function acquireDispatchLock(string $cachePath): bool
    {
        if (null === $this->lockFactory) {
            return true;
        }

        $lock = $this->lockFactory->createLock('image_dispatch_'.\sha1($cachePath), ttl: 300, autoRelease: false);

        return $lock->acquire(blocking: false);
    }

    private function isAsync(string $filter): bool
    {
        $config = $this->filterConfig->get($filter);

        return !empty($config['async']);
    }

    public function getDefaultImageUrl(string $filter): ?string
    {
        return $this->dataManager->getDefaultImageUrl($filter);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @throws NonExistingFilterException
     */
    public function createFilteredBinary(string $path, string $filter, array $config = []): BinaryInterface
    {
        $binary = $this->dataManager->find($filter, $path);

        try {
            return $this->filterManager->applyFilter($binary, $filter, $config);
        } catch (NonExistingFilterException $e) {
            $this->logger->debug(\sprintf('Could not locate filter "%s" for path "%s". Reason: %s', $filter, $path, $e->getMessage()));

            throw $e;
        }
    }
}
