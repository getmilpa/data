<?php

/**
 * This file is part of Milpa Data — the runtime-native persistence primitive of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/data
 */

declare(strict_types=1);

namespace Milpa\Data\Tests;

use Milpa\Data\AtomicRepository;
use Milpa\Data\EntityInterface;
use Milpa\Data\FileRepository;
use Milpa\Data\InMemoryRepository;
use Milpa\Data\ObservingRepository;
use Milpa\Data\SqliteRepository;
use Milpa\Data\Tests\Fixtures\FloatTestEntity;
use Milpa\Data\Tests\Fixtures\MutableTestEntity;
use Milpa\Data\WriteEvent;
use Milpa\Data\WriteObserverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adversarial edge-case verification for {@see AtomicRepository} across mutable entities, nested
 * objects, reused instances, and PHP Fibers.
 */
final class AtomicEdgeCasesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/milpa-data-edge-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'file' => ['file'];
        yield 'sqlite' => ['sqlite'];
        yield 'observing-memory' => ['observing-memory'];
    }

    #[DataProvider('backends')]
    public function testInPlaceIdMutationOfMutableEntityIsRejectedBeforeWriting(string $driver): void
    {
        $repo = $this->createMutableRepository($driver);
        $repo->save(new MutableTestEntity(1, 'One', 'draft'));
        $repo->save(new MutableTestEntity(2, 'Two', 'draft'));

        // Mutating $entity->id from 1 -> 2 in place during transitionAll() must fail closed.
        try {
            $repo->transitionAll(static function (MutableTestEntity $entity): ?MutableTestEntity {
                if ($entity->id === 1) {
                    $entity->id = 2;
                    $entity->name = 'Hijacked';

                    return $entity;
                }

                return null;
            });
            self::fail('Expected InvalidArgumentException when mutable entity changes id in place.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        self::assertSame('One', $repo->find(1)?->name);
        self::assertSame('Two', $repo->find(2)?->name);

        // Mutating stored int(1) -> string('1') in place during transition('1', ...) must fail closed.
        try {
            $repo->transition('1', static function (?MutableTestEntity $entity): MutableTestEntity {
                self::assertNotNull($entity);
                $entity->id = '1';
                $entity->name = 'TypeFlipped';

                return $entity;
            });
            self::fail('Expected InvalidArgumentException when mutable entity flips stored int id to string.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $after = $repo->find(1);
        self::assertInstanceOf(MutableTestEntity::class, $after);
        self::assertSame(1, $after->id());
        self::assertSame('One', $after->name);
    }

    #[DataProvider('backends')]
    public function testReusedMutableEntityInstanceInTransitionAllSnapshotsEachIteration(string $driver): void
    {
        $recorder = $this->createRecorder();
        $repo = new ObservingRepository(
            $this->createMutableRepository($driver),
            MutableTestEntity::class,
            $recorder,
        );
        $repo->save(new MutableTestEntity(1, 'Init-1', 'draft'));
        $repo->save(new MutableTestEntity(2, 'Init-2', 'draft'));
        $recorder->reset();

        $shared = new MutableTestEntity(0, '', 'draft');
        $transitioned = $repo->transitionAll(static function (MutableTestEntity $current) use ($shared): MutableTestEntity {
            $shared->id = $current->id;
            $shared->name = 'step-' . (string) $current->id;
            $shared->status = 'published';
            $shared->meta->version = (int) $current->id + 10;

            return $shared;
        });

        // Mutating $shared after transitionAll() must not affect returned snapshots or WriteEvents.
        $shared->id = 999;
        $shared->name = 'corrupted-after';
        $shared->meta->version = 999;

        self::assertCount(2, $transitioned);
        self::assertSame([1, 2], [$transitioned[0]->id(), $transitioned[1]->id()]);
        self::assertSame(['step-1', 'step-2'], [$transitioned[0]->name, $transitioned[1]->name]);
        self::assertSame([11, 12], [$transitioned[0]->meta->version, $transitioned[1]->meta->version]);

        self::assertCount(2, $recorder->events);
        $firstEventEntity = $recorder->events[0]->entity;
        $secondEventEntity = $recorder->events[1]->entity;
        self::assertInstanceOf(MutableTestEntity::class, $firstEventEntity);
        self::assertInstanceOf(MutableTestEntity::class, $secondEventEntity);
        self::assertSame([1, 2], [$recorder->events[0]->id, $recorder->events[1]->id]);
        self::assertSame(['step-1', 'step-2'], [$firstEventEntity->name, $secondEventEntity->name]);
        self::assertSame([11, 12], [$firstEventEntity->meta->version, $secondEventEntity->meta->version]);

        self::assertSame('step-1', $repo->find(1)?->name);
        self::assertSame('step-2', $repo->find(2)?->name);
    }

    #[DataProvider('backends')]
    public function testNestedStdClassMutationNeverLeaksOnNullReturnOrMidBatchError(string $driver): void
    {
        $recorder = $this->createRecorder();
        $repo = new ObservingRepository(
            $this->createMutableRepository($driver),
            MutableTestEntity::class,
            $recorder,
        );
        $repo->save(new MutableTestEntity(1, 'One', 'draft', (object) ['version' => 1]));
        $repo->save(new MutableTestEntity(2, 'Two', 'draft', (object) ['version' => 1]));
        $recorder->reset();

        // Mutating nested stdClass then returning null must leave storage untouched with 0 events.
        $noop = $repo->transition(1, static function (?MutableTestEntity $current): ?MutableTestEntity {
            self::assertNotNull($current);
            $current->meta->version = 777;

            return null;
        });
        self::assertNull($noop);
        self::assertSame(1, $repo->find(1)?->meta->version);
        self::assertSame([], $recorder->events);

        // Mutating nested stdClass on item #1 then throwing Error on item #2 must roll back completely.
        $caught = null;
        try {
            $repo->transitionAll(static function (MutableTestEntity $current): MutableTestEntity {
                if ($current->id === 2) {
                    throw new \Error('fatal mid-batch error');
                }
                $current->meta->version = 888;
                $current->status = 'published';

                return $current;
            });
        } catch (\Throwable $error) {
            $caught = $error;
        }

        self::assertInstanceOf(\Error::class, $caught);
        self::assertSame('fatal mid-batch error', $caught->getMessage());
        $afterOne = $repo->find(1);
        $afterTwo = $repo->find(2);
        self::assertSame(1, $afterOne->meta->version);
        self::assertSame('draft', $afterOne->status);
        self::assertNotNull($afterTwo);
        self::assertSame(1, $afterTwo->meta->version);
        self::assertSame([], $recorder->events);
    }

    public function testInMemoryRepositoryRejectsConcurrentFiberInterleavingDuringTransition(): void
    {
        $repo = new InMemoryRepository(MutableTestEntity::class);
        $repo->save(new MutableTestEntity(1, 'One', 'draft'));
        $repo->save(new MutableTestEntity(2, 'Two', 'draft'));

        $fiber = new \Fiber(static function () use ($repo): ?MutableTestEntity {
            return $repo->transition(1, static function (?MutableTestEntity $current): MutableTestEntity {
                \Fiber::suspend('inside-transition');
                self::assertNotNull($current);
                $current->status = 'published';

                return $current;
            });
        });

        self::assertSame('inside-transition', $fiber->start());

        foreach ([
            static fn () => $repo->find(2),
            static fn () => $repo->save(new MutableTestEntity(2, 'Hijack', 'live')),
            static fn () => $repo->transition(2, static fn (?MutableTestEntity $e): ?MutableTestEntity => null),
        ] as $call) {
            try {
                $call();
                self::fail('Expected LogicException while Fiber transition is suspended.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('re-enter', $error->getMessage());
            }
        }

        $fiber->resume();
        $result = $fiber->getReturn();
        self::assertInstanceOf(MutableTestEntity::class, $result);
        self::assertSame('published', $result->status);
        self::assertSame('published', $repo->find(1)?->status);
        self::assertSame('Two', $repo->find(2)?->name);
    }

    #[DataProvider('backends')]
    public function testZeroFractionFloatValuesPreserveStrictTypeAcrossReadsQueriesAndTransitions(string $driver): void
    {
        $recorder = $this->createRecorder();
        $repo = new ObservingRepository(
            $this->createFloatRepository($driver),
            FloatTestEntity::class,
            $recorder,
        );

        $repo->save(new FloatTestEntity(1, 1.0, 1));
        $recorder->reset();

        $found = $repo->find(1);
        self::assertNotNull($found);
        self::assertSame(1.0, $found->score);
        self::assertSame(1, $found->count);
        self::assertCount(1, $repo->query(['score' => 1.0]));
        self::assertCount(0, $repo->query(['score' => 1]));
        self::assertCount(1, $repo->page(['score' => 1.0], 10));
        self::assertCount(0, $repo->page(['score' => 1], 10));

        $updated = $repo->transition(1, static fn (?FloatTestEntity $e): FloatTestEntity => new FloatTestEntity(1, 2.0, 2));
        self::assertNotNull($updated);
        self::assertSame(2.0, $updated->score);
        self::assertCount(1, $recorder->events);
        self::assertInstanceOf(FloatTestEntity::class, $recorder->events[0]->entity);
        self::assertSame(2.0, $recorder->events[0]->entity->score);
        self::assertCount(1, $repo->query(['score' => 2.0]));
        self::assertCount(0, $repo->query(['score' => 2]));

        $batch = $repo->transitionAll(static fn (FloatTestEntity $e): FloatTestEntity => new FloatTestEntity($e->id, 3.0, $e->count + 1));
        self::assertCount(1, $batch);
        self::assertSame(3.0, $batch[0]->score);
        self::assertCount(2, $recorder->events);
        self::assertInstanceOf(FloatTestEntity::class, $recorder->events[1]->entity);
        self::assertSame(3.0, $recorder->events[1]->entity->score);
        self::assertSame(3.0, $repo->find(1)?->score);
    }

    /** @return AtomicRepository<FloatTestEntity> */
    private function createFloatRepository(string $driver): AtomicRepository
    {
        return match ($driver) {
            'memory' => new InMemoryRepository(FloatTestEntity::class),
            'file' => new FileRepository($this->dir . '/float.json', FloatTestEntity::class),
            'sqlite' => new SqliteRepository($this->dir . '/float.db', FloatTestEntity::class),
            'observing-memory' => new ObservingRepository(
                new InMemoryRepository(FloatTestEntity::class),
                FloatTestEntity::class,
            ),
            default => throw new \InvalidArgumentException("Unknown test backend: {$driver}"),
        };
    }

    /** @return AtomicRepository<MutableTestEntity> */
    private function createMutableRepository(string $driver): AtomicRepository
    {
        return match ($driver) {
            'memory' => new InMemoryRepository(MutableTestEntity::class),
            'file' => new FileRepository($this->dir . '/mutable.json', MutableTestEntity::class),
            'sqlite' => new SqliteRepository($this->dir . '/mutable.db', MutableTestEntity::class),
            'observing-memory' => new ObservingRepository(
                new InMemoryRepository(MutableTestEntity::class),
                MutableTestEntity::class,
            ),
            default => throw new \InvalidArgumentException("Unknown test backend: {$driver}"),
        };
    }

    private function createRecorder(): RecordingWriteObserver
    {
        return new RecordingWriteObserver();
    }
}

/** @internal */
final class RecordingWriteObserver implements WriteObserverInterface
{
    /** @var list<WriteEvent<EntityInterface>> */
    public array $events = [];

    public function onWrite(WriteEvent $event): void
    {
        $this->events[] = $event;
    }

    public function reset(): void
    {
        $this->events = [];
    }
}
