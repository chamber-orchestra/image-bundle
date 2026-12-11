<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\ImageBundle\EventSubscriber;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Events\PostRemoveEvent;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;

/**
 * Drops the cached variants of a file that left its storage. Registered by the extension for
 * FileInvalidationEvent, which the file-bundle outbox delivers durably and without an entity; a file-bundle that
 * only knows PostRemoveEvent (delivered while the entity is alive) is served by __invoke. Purging is idempotent.
 */
readonly class FileRemoveSubscriber
{
    public function __construct(private CacheManager $manager)
    {
    }

    public function onInvalidate(FileInvalidationEvent $event): void
    {
        $this->purge($event->resolvedUri);
    }

    public function __invoke(PostRemoveEvent $event): void
    {
        $this->purge($event->resolvedUri);
    }

    private function purge(?string $uri): void
    {
        if (null !== $uri) {
            $this->manager->remove($uri);
        }
    }
}
