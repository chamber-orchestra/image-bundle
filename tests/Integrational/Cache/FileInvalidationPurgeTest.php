<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Cache;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Handler\Handler;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use ChamberOrchestra\FileBundle\Storage\FileSystemStorage;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use ChamberOrchestra\ImageBundle\EventSubscriber\FileRemoveSubscriber;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\WebPathResolver;
use ChamberOrchestra\ImageBundle\Imagine\Cache\Signer;
use ChamberOrchestra\ImageBundle\Imagine\Filter\FilterConfiguration;
use ChamberOrchestra\ImageBundle\Model\Binary;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Tests\Support\FailingOnceStorage;

/**
 * file-bundle outbox + image-bundle cache purge, both current sources: a removed source never leaves its public
 * variants behind, whatever happened to the first attempt. Every "process" below is a fresh Outbox/Handler/
 * dispatcher over the same database file and disk; no ORM entity is involved after the row was written.
 */
class FileInvalidationPurgeTest extends TestCase
{
    private string $root;
    private Filesystem $fs;
    private FailingOnceStorage $storage;
    private Connection $conn;
    /** @var array<string, mixed> */
    private array $filters;
    /** number of variant removals that fail */
    private int $failPurge = 0;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir().'/image_outbox_'.\bin2hex(\random_bytes(4));
        $this->fs = new Filesystem();
        $this->fs->mkdir([$this->root.'/uploads', $this->root.'/web']);

        $this->conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->root.'/outbox.sqlite']);
        $schema = new Schema();
        Outbox::configureSchema($schema);
        $this->conn->createSchemaManager()->createTable($schema->getTable(Outbox::TABLE));

        $this->filters = [];
        foreach (['aria', 'nocturne'] as $name) {
            $this->filters[$name] = ['resolver' => 'default', 'loader' => 'default', 'secret' => $name.'-secret-key-2024', 'async' => false, 'exposed' => false, 'processors' => [], 'post_processors' => []];
        }
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    /** a new process: nothing in memory but the database file and the disk */
    private function process(): Outbox
    {
        $cache = new CacheManager(new FilterConfiguration($this->filters), $this->createStub(RouterInterface::class), new Signer());
        $failures = &$this->failPurge;
        $cache->addResolver(new class($this->fs, $this->root.'/web', $failures) extends WebPathResolver {
            public function __construct(Filesystem $fs, string $webRoot, private int &$failures)
            {
                parent::__construct($fs, new RequestContext(), $webRoot, 'media/cache');
            }

            public function remove(string $prefix): void
            {
                if ($this->failures > 0) {
                    --$this->failures;

                    throw new \RuntimeException('purge down');
                }
                parent::remove($prefix);
            }
        }, 'default');
        $this->cache = $cache;

        $this->storage = new FailingOnceStorage(new FileSystemStorage($this->root.'/uploads', '/uploads'));
        $resolver = new StorageResolver();
        $resolver->add('default', $this->storage);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FileInvalidationEvent::class, [new FileRemoveSubscriber($cache), 'onInvalidate']);

        return new Outbox(new Handler($resolver, $dispatcher, $this->root.'/archive'));
    }

    private CacheManager $cache;

    /** @return list<string> the cache paths of the variants created for the source URI */
    private function variants(string $uri): array
    {
        $paths = [];
        foreach (\array_keys($this->filters) as $filter) {
            $path = $this->cache->getPath(\ltrim($uri, '/'), ['fit' => ['width' => 100]], $filter);
            $this->cache->store(new Binary('variant', 'image/jpeg', 'jpeg'), $path, $filter);
            $paths[] = $path;
        }

        return $paths;
    }

    private function stored(string $uri): int
    {
        $n = 0;
        foreach (\array_keys($this->filters) as $filter) {
            $n += $this->cache->isStored($this->cache->getPath(\ltrim($uri, '/'), ['fit' => ['width' => 100]], $filter), $filter) ? 1 : 0;
        }

        return $n;
    }

    private function source(string $name, string $content = 'source'): void
    {
        \file_put_contents($this->root.'/uploads/'.$name, $content);
    }

    private function enqueue(Outbox $outbox, string $name, bool $transaction = false): void
    {
        $transaction && $this->conn->beginTransaction();
        $outbox->enqueue($this->conn, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/'.$name);
        $transaction && $this->conn->commit();
    }

    private function rows(): int
    {
        return (int) $this->conn->fetchOne('SELECT COUNT(*) FROM '.Outbox::TABLE);
    }

    #[Test]
    public function aRetryInAnotherProcessRemovesTheSourceAndEveryVariant(): void
    {
        $this->source('a.jpg');
        $first = $this->process();
        $this->variants('/uploads/a.jpg');
        $this->variants('/uploads/b.jpg');
        $this->enqueue($first, 'a.jpg');

        $this->storage->failRemove = 1;
        self::assertSame(0, $first->drain($this->conn));
        self::assertFileExists($this->root.'/uploads/a.jpg');
        self::assertSame(2, $this->stored('/uploads/a.jpg'), 'nothing was invalidated while the source is there');

        $retry = $this->process();
        self::assertSame(1, $retry->drain($this->conn, \time() + 86400));

        self::assertFileDoesNotExist($this->root.'/uploads/a.jpg');
        self::assertSame(0, $this->stored('/uploads/a.jpg'));
        self::assertSame(2, $this->stored('/uploads/b.jpg'), 'variants of other sources stay');
        self::assertSame(0, $this->rows());
    }

    #[Test]
    public function aFailingPurgeKeepsTheRowAndTheRetryRepeatsIt(): void
    {
        $this->source('a.jpg');
        $first = $this->process();
        $this->variants('/uploads/a.jpg');
        $this->enqueue($first, 'a.jpg');

        $this->failPurge = 1;
        self::assertSame(0, $first->drain($this->conn));
        self::assertFileDoesNotExist($this->root.'/uploads/a.jpg', 'the source is gone');
        self::assertSame(2, $this->stored('/uploads/a.jpg'), 'the public copy is still served');
        self::assertSame(1, $this->rows(), 'the task is not complete before the purge is');

        // a newer object takes the freed name before the retry
        $this->source('a.jpg', 'a newer, different object');
        $retry = $this->process();
        self::assertSame(1, $retry->drain($this->conn, \time() + 86400));

        self::assertSame('a newer, different object', \file_get_contents($this->root.'/uploads/a.jpg'));
        self::assertSame(0, $this->stored('/uploads/a.jpg'));
        self::assertSame(0, $this->rows());
        // redelivery of a finished row is a no-op
        self::assertSame(0, $retry->drain($this->conn, \time() + 86400));
    }

    #[Test]
    public function outerTransactionRollbackPublishesNothingAndCommitDoes(): void
    {
        $this->source('a.jpg');
        $outbox = $this->process();
        $this->variants('/uploads/a.jpg');

        $this->conn->beginTransaction();
        $outbox->enqueue($this->conn, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/a.jpg');
        self::assertSame(0, $outbox->drain($this->conn), 'rows are not processed inside a transaction');
        $this->conn->rollBack();
        $outbox->drainWritten();

        self::assertSame(0, $this->rows());
        self::assertFileExists($this->root.'/uploads/a.jpg');
        self::assertSame(2, $this->stored('/uploads/a.jpg'));

        $this->conn->beginTransaction();
        $outbox->enqueue($this->conn, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/a.jpg');
        $this->conn->commit();
        $outbox->drainWritten();

        self::assertFileDoesNotExist($this->root.'/uploads/a.jpg');
        self::assertSame(0, $this->stored('/uploads/a.jpg'));
    }

    #[Test]
    public function aQueueOfMoreThanOneBatchIsCompletedEvenWhenTheFirstBatchFails(): void
    {
        $outbox = $this->process();
        $this->conn->beginTransaction();
        for ($i = 0; $i < 130; ++$i) {
            $this->source('f'.$i.'.jpg');
            $outbox->enqueue($this->conn, Outbox::REMOVE, 'default', new \stdClass(), \stdClass::class, '/f'.$i.'.jpg');
        }
        $this->conn->commit();
        $this->conn->executeStatement('UPDATE chamber_file_outbox SET created_at = CAST(SUBSTR(path, 3) AS INTEGER)');
        $this->variants('/uploads/f129.jpg');

        $this->storage->failRemove = 100;
        self::assertSame(30, $outbox->drainAll($this->conn));
        self::assertSame(100, $this->rows());
        self::assertSame(0, $this->stored('/uploads/f129.jpg'));

        $this->conn->executeStatement('UPDATE chamber_file_outbox SET available_at = 0');
        self::assertSame(100, $this->process()->drainAll($this->conn));
        self::assertSame(0, $this->rows());
    }
}
