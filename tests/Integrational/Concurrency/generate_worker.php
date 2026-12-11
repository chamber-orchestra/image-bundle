<?php

declare(strict_types=1);

/*
 * Worker process of GenerationLockProcessTest: generates one image variant through the real
 * FilterService with a file-based lock store shared with its sibling processes.
 *
 * argv: <web root> <lock dir> <log file> <path> <delay ms> [no-lock]
 */

use ChamberOrchestra\ImageBundle\Binary\BinaryInterface;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\WebPathResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use ChamberOrchestra\ImageBundle\Imagine\Data\DataManager;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterManager;
use ChamberOrchestra\ImageBundle\Model\Binary;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

require __DIR__.'/../../../vendor/autoload.php';

[, $webRoot, $lockDir, $log, $path, $delay] = $argv;

$write = static fn (string $event) => \file_put_contents($log, \sprintf("%s %s %s %d\n", $event, $path, \microtime(true), \getmypid()), \FILE_APPEND | \LOCK_EX);

$filters = new FilterConfiguration(['f' => [
    'resolver' => 'default', 'loader' => 'default', 'secret' => 's', 'async' => false,
    'exposed' => false, 'processors' => [], 'post_processors' => [],
]]);

$router = new class implements RouterInterface {
    public function setContext(RequestContext $context): void
    {
    }

    public function getContext(): RequestContext
    {
        return new RequestContext();
    }

    public function getRouteCollection(): Symfony\Component\Routing\RouteCollection
    {
        return new Symfony\Component\Routing\RouteCollection();
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return '/_media';
    }

    public function match(string $pathinfo): array
    {
        return [];
    }
};

$cache = new CacheManager($filters, $router, new Signer());
$cache->addResolver(new WebPathResolver(new Filesystem(), new RequestContext(), $webRoot, 'media'), 'default');

$data = new class extends DataManager {
    public function __construct()
    {
    }

    public function find(string $filter, string $path): BinaryInterface
    {
        return new Binary('src', 'image/jpeg', 'jpeg');
    }
};

$manager = new class($write, (int) $delay) extends FilterManager {
    public function __construct(private readonly Closure $write, private readonly int $delay)
    {
    }

    public function applyFilter(BinaryInterface $binary, string $filter, array $config = []): BinaryInterface
    {
        ($this->write)('start');
        \usleep($this->delay * 1000);
        ($this->write)('end');

        return new Binary('generated', 'image/jpeg', 'jpeg');
    }
};

$lockFactory = 'no-lock' === ($argv[6] ?? null) ? null : new LockFactory(new FlockStore($lockDir));

$service = new FilterService($data, $manager, $cache, $filters, null, $lockFactory);
$service->getProcessedImageUrl($path, 'f', ['processors' => ['fit' => ['width' => 10]]]);
