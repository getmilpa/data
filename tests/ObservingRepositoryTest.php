<?php

/**
 * This file is part of the Milpa framework.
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
use Milpa\Data\RepositoryFactory;
use Milpa\Data\RepositoryInterface;
use Milpa\Data\SqliteRepository;
use Milpa\Data\Tests\Fixtures\TestEntity;
use Milpa\Data\WriteEvent;
use Milpa\Data\WriteKind;
use Milpa\Data\WriteObserverInterface;
use PHPUnit\Framework\TestCase;

final class ObservingRepositoryTest extends TestCase
{
    public function testSaveEmitsCommittedEventWithAssignedIdAndEntity(): void
    {
        $events = [];
        $observer = $this->recordingObserver($events);
        $repo = new ObservingRepository(
            new InMemoryRepository(TestEntity::class),
            TestEntity::class,
            $observer,
        );

        $created = new TestEntity(null, 'Draft', 'draft');
        $assignedId = $repo->save($created);

        self::assertSame(1, $assignedId);
        self::assertCount(1, $events);
        self::assertSame(WriteKind::Saved, $events[0]->kind);
        self::assertTrue($events[0]->isSaved());
        self::assertFalse($events[0]->isDeleted());
        self::assertSame(TestEntity::class, $events[0]->entityClass);
        self::assertSame(1, $events[0]->id);
        self::assertSame($created, $events[0]->entity);

        $updated = new TestEntity('slug-7', 'Published', 'live');
        $returnedId = $repo->save($updated);

        self::assertSame('slug-7', $returnedId);
        self::assertCount(2, $events);
        self::assertSame('slug-7', $events[1]->id);
        self::assertSame($updated, $events[1]->entity);
    }

    public function testDeleteEmitsDeletedEventWithNullEntity(): void
    {
        $events = [];
        $repo = new ObservingRepository(
            new InMemoryRepository(TestEntity::class),
            TestEntity::class,
            $this->recordingObserver($events),
        );

        $repo->save(new TestEntity(10, 'Alpha', 'active'));
        $repo->delete(10);
        $repo->delete('missing-id');

        self::assertCount(3, $events);
        self::assertSame(WriteKind::Deleted, $events[1]->kind);
        self::assertFalse($events[1]->isSaved());
        self::assertTrue($events[1]->isDeleted());
        self::assertSame(TestEntity::class, $events[1]->entityClass);
        self::assertSame(10, $events[1]->id);
        self::assertNull($events[1]->entity);

        self::assertSame(WriteKind::Deleted, $events[2]->kind);
        self::assertSame('missing-id', $events[2]->id);
        self::assertNull($events[2]->entity);
    }

    public function testReadsNeverEmitWriteEvents(): void
    {
        $events = [];
        $inner = new InMemoryRepository(TestEntity::class);
        $inner->save(new TestEntity(1, 'One', 'open'));
        $inner->save(new TestEntity(2, 'Two', 'open'));

        $repo = new ObservingRepository($inner, TestEntity::class, $this->recordingObserver($events));

        self::assertNotNull($repo->find(1));
        self::assertCount(2, $repo->all());
        self::assertSame(3, $repo->nextId());
        self::assertCount(2, $repo->query(['status' => 'open']));
        self::assertCount(1, $repo->page(['status' => 'open'], 1, 1));

        self::assertSame([], $events);
    }

    public function testMultipleObserversReceiveEventsInRegistrationOrder(): void
    {
        $order = [];
        $first = new class ($order) implements WriteObserverInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function onWrite(WriteEvent $event): void
            {
                $this->order[] = 'first:' . $event->kind->value . ':' . $event->id;
            }
        };
        $second = new class ($order) implements WriteObserverInterface {
            /** @param list<string> $order */
            public function __construct(private array &$order)
            {
            }

            public function onWrite(WriteEvent $event): void
            {
                $this->order[] = 'second:' . $event->kind->value . ':' . $event->id;
            }
        };

        $repo = new ObservingRepository(
            new InMemoryRepository(TestEntity::class),
            TestEntity::class,
            $first,
            $second,
        );

        $repo->save(new TestEntity(5, 'Item', 'open'));
        $repo->delete(5);

        self::assertSame([
            'first:saved:5',
            'second:saved:5',
            'first:deleted:5',
            'second:deleted:5',
        ], $order);
    }

    public function testFailedBackendWritesNeverNotifyObservers(): void
    {
        $events = [];
        $failingInner = new class () implements RepositoryInterface {
            public function find(int|string $id): ?EntityInterface
            {
                return null;
            }

            public function save(EntityInterface $entity): int|string
            {
                throw new \RuntimeException('disk full on save');
            }

            public function delete(int|string $id): void
            {
                throw new \RuntimeException('disk full on delete');
            }

            public function all(): array
            {
                return [];
            }

            public function nextId(): int|string
            {
                return 1;
            }

            public function query(array $criteria): array
            {
                return [];
            }
        };

        $repo = new ObservingRepository(
            $failingInner,
            TestEntity::class,
            $this->recordingObserver($events),
        );

        try {
            $repo->save(new TestEntity(1, 'Fail', 'open'));
            self::fail('Expected save exception to propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('disk full on save', $error->getMessage());
        }

        try {
            $repo->delete(1);
            self::fail('Expected delete exception to propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('disk full on delete', $error->getMessage());
        }

        self::assertSame([], $events, 'An uncommitted write must never trigger an observer.');
    }

    public function testPageFallbackWorksAndRejectsNegativeBoundsWhenInnerDoesNotImplementPagesResults(): void
    {
        /** @var RepositoryInterface<TestEntity> $bareInner */
        $bareInner = new /** @implements RepositoryInterface<TestEntity> */ class () implements RepositoryInterface {
            /** @var list<TestEntity> */
            private array $items = [];

            public function find(int|string $id): ?EntityInterface
            {
                return null;
            }

            public function save(EntityInterface $entity): int|string
            {
                \assert($entity instanceof TestEntity);
                $this->items[] = $entity;

                return $entity->id() ?? \count($this->items);
            }

            public function delete(int|string $id): void
            {
            }

            public function all(): array
            {
                return $this->items;
            }

            public function nextId(): int|string
            {
                return \count($this->items) + 1;
            }

            public function query(array $criteria): array
            {
                return $this->items;
            }
        };

        $repo = new ObservingRepository($bareInner, TestEntity::class);
        $repo->save(new TestEntity(1, 'A', 'open'));
        $repo->save(new TestEntity(2, 'B', 'open'));
        $repo->save(new TestEntity(3, 'C', 'open'));

        $page = $repo->page([], 2, 1);
        self::assertCount(2, $page);
        self::assertSame(2, $page[0]->id());
        self::assertSame(3, $page[1]->id());

        try {
            $repo->page([], -1, 0);
            self::fail('Expected negative limit to throw.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('limit', $error->getMessage());
        }

        try {
            $repo->page([], 1, -2);
            self::fail('Expected negative offset to throw.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('offset', $error->getMessage());
        }
    }

    public function testWriteEventEnforcesEntityPayloadInvariants(): void
    {
        try {
            new WriteEvent(WriteKind::Saved, TestEntity::class, 1, null);
            self::fail('Expected Saved without entity to throw.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('saved', strtolower($error->getMessage()));
        }

        try {
            new WriteEvent(WriteKind::Deleted, TestEntity::class, 1, new TestEntity(1, 'A', 'open'));
            self::fail('Expected Deleted with entity to throw.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('deleted', strtolower($error->getMessage()));
        }
    }

    public function testRepositoryFactoryReturnsConcreteBackendWithoutObserverAndWrapsWhenProvided(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-data-obs-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0777, true);

        try {
            $memoryPlain = RepositoryFactory::fromConfig(['driver' => 'memory'], TestEntity::class);
            self::assertInstanceOf(InMemoryRepository::class, $memoryPlain);

            $filePlain = RepositoryFactory::fromConfig(['driver' => 'file', 'path' => $tmpDir . '/plain.json'], TestEntity::class);
            self::assertInstanceOf(FileRepository::class, $filePlain);

            $sqlitePlain = RepositoryFactory::fromConfig(['driver' => 'sqlite', 'path' => $tmpDir . '/plain.sqlite'], TestEntity::class);
            self::assertInstanceOf(SqliteRepository::class, $sqlitePlain);

            $events = [];
            $observer = $this->recordingObserver($events);

            $configs = [
                ['driver' => 'memory'],
                ['driver' => 'file', 'path' => $tmpDir . '/obs.json'],
                ['driver' => 'sqlite', 'path' => $tmpDir . '/obs.sqlite'],
            ];

            foreach ($configs as $index => $config) {
                $repo = RepositoryFactory::fromConfig($config, TestEntity::class, $observer);
                self::assertInstanceOf(ObservingRepository::class, $repo);
                $id = $repo->save(new TestEntity(null, 'Row ' . $index, 'open'));
                $repo->delete($id);
            }

            self::assertCount(6, $events);
            self::assertSame([
                WriteKind::Saved,
                WriteKind::Deleted,
                WriteKind::Saved,
                WriteKind::Deleted,
                WriteKind::Saved,
                WriteKind::Deleted,
            ], array_map(static fn (WriteEvent $e): WriteKind => $e->kind, $events));
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    public function testTransitionAndTransitionAllEmitEventsStrictlyAfterCommitAndSkipNoOps(): void
    {
        $inner = new InMemoryRepository(TestEntity::class);
        $inner->save(new TestEntity(1, 'One', 'draft'));
        $inner->save(new TestEntity(2, 'Two', 'published'));
        $inner->save(new TestEntity(3, 'Three', 'draft'));

        $events = [];
        $observedInnerStates = [];
        $observer = new class ($inner, $events, $observedInnerStates) implements WriteObserverInterface {
            /**
             * @param InMemoryRepository<TestEntity>    $inner
             * @param list<WriteEvent<EntityInterface>> $events
             * @param list<array<int|string, string>>   $observedInnerStates
             */
            public function __construct(
                private InMemoryRepository $inner,
                private array &$events,
                private array &$observedInnerStates,
            ) {
            }

            public function onWrite(WriteEvent $event): void
            {
                $this->events[] = $event;
                $snapshot = [];
                foreach ($this->inner->all() as $row) {
                    $snapshot[$row->id()] = $row->status;
                }
                $this->observedInnerStates[] = $snapshot;
            }
        };

        $repo = new ObservingRepository($inner, TestEntity::class, $observer);

        // No-op transition emits zero events.
        self::assertNull($repo->transition(1, static fn (?TestEntity $e): ?TestEntity => null));
        self::assertNull($repo->transition('missing', static fn (?TestEntity $e): ?TestEntity => null));
        self::assertSame([], $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => null));
        self::assertSame([], $events);

        // Single transition commits before notifying observers.
        $transitioned = $repo->transition(1, static fn (?TestEntity $e): ?TestEntity => $e === null
            ? null
            : new TestEntity($e->id, 'One-v2', 'review'));
        self::assertNotNull($transitioned);
        self::assertCount(1, $events);
        self::assertSame(WriteKind::Saved, $events[0]->kind);
        self::assertSame(1, $events[0]->id);
        self::assertSame($transitioned, $events[0]->entity);
        self::assertSame('review', $observedInnerStates[0][1]);

        // Batch transition emits events only for transitioned entities, AFTER the whole batch commits.
        $batch = $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => $e->status !== 'published'
            ? new TestEntity($e->id, $e->name, 'published')
            : null);
        self::assertCount(2, $batch);
        self::assertCount(3, $events);
        self::assertSame([1, 3], [$events[1]->id, $events[2]->id]);
        self::assertSame([1 => 'published', 2 => 'published', 3 => 'published'], $observedInnerStates[1]);
        self::assertSame([1 => 'published', 2 => 'published', 3 => 'published'], $observedInnerStates[2]);

        // Atomic insert-if-absent via transition() also emits Saved after commit.
        $inserted = $repo->transition('slot-9', static fn (?TestEntity $e): ?TestEntity => $e === null
            ? new TestEntity('slot-9', 'Created', 'open')
            : null);
        self::assertNotNull($inserted);
        self::assertCount(4, $events);
        self::assertSame(WriteKind::Saved, $events[3]->kind);
        self::assertSame('slot-9', $events[3]->id);
        self::assertSame($inserted, $events[3]->entity);
    }

    public function testFailedOrInvalidTransitionsNeverNotifyObservers(): void
    {
        $events = [];
        $inner = new InMemoryRepository(TestEntity::class);
        $inner->save(new TestEntity(1, 'One', 'draft'));
        $inner->save(new TestEntity(2, 'Two', 'draft'));

        $repo = new ObservingRepository($inner, TestEntity::class, $this->recordingObserver($events));

        try {
            $repo->transition(1, static function (?TestEntity $e): ?TestEntity {
                throw new \RuntimeException('abort single');
            });
            self::fail('Expected exception from transition().');
        } catch (\RuntimeException $error) {
            self::assertSame('abort single', $error->getMessage());
        }

        try {
            $repo->transition(1, static fn (?TestEntity $e): TestEntity => new TestEntity(99, 'Wrong', 'live'));
            self::fail('Expected mismatched id exception.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        try {
            $repo->transitionAll(static function (TestEntity $e): ?TestEntity {
                if ($e->id === 2) {
                    throw new \RuntimeException('abort batch');
                }

                return new TestEntity($e->id, $e->name, 'published');
            });
            self::fail('Expected exception from transitionAll().');
        } catch (\RuntimeException $error) {
            self::assertSame('abort batch', $error->getMessage());
        }

        self::assertSame([], $events, 'Rolled-back transitions must emit zero observer events.');
        self::assertSame(['draft', 'draft'], array_map(static fn (TestEntity $e): string => $e->status, $inner->all()));
    }

    public function testAtomicTransitionsFailClosedWhenInnerDoesNotImplementAtomicRepository(): void
    {
        $events = [];
        /** @var RepositoryInterface<TestEntity> $bareInner */
        $bareInner = new /** @implements RepositoryInterface<TestEntity> */ class () implements RepositoryInterface {
            /** @return TestEntity|null */
            public function find(int|string $id): ?EntityInterface
            {
                return null;
            }

            /** @param TestEntity $entity */
            public function save(EntityInterface $entity): int
            {
                return 1;
            }

            public function delete(int|string $id): void
            {
            }

            /** @return list<TestEntity> */
            public function all(): array
            {
                return [];
            }

            public function nextId(): int
            {
                return 1;
            }

            /**
             * @param array<string, mixed> $criteria
             *
             * @return list<TestEntity>
             */
            public function query(array $criteria): array
            {
                return [];
            }
        };

        $repo = new ObservingRepository($bareInner, TestEntity::class, $this->recordingObserver($events));

        try {
            $repo->transition(1, static fn (?TestEntity $e): ?TestEntity => null);
            self::fail('Expected LogicException when inner repository is not atomic.');
        } catch (\LogicException $error) {
            self::assertStringContainsString(AtomicRepository::class, $error->getMessage());
        }

        try {
            $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => null);
            self::fail('Expected LogicException when inner repository is not atomic.');
        } catch (\LogicException $error) {
            self::assertStringContainsString(AtomicRepository::class, $error->getMessage());
        }

        self::assertSame([], $events);
    }

    public function testObserverExceptionLeavesCommittedTransitionIntactAndStopsFurtherNotifications(): void
    {
        $inner = new InMemoryRepository(TestEntity::class);
        $inner->save(new TestEntity(1, 'One', 'draft'));
        $inner->save(new TestEntity(2, 'Two', 'draft'));

        $secondObserverCalls = 0;
        $failingObserver = new class () implements WriteObserverInterface {
            public function onWrite(WriteEvent $event): void
            {
                throw new \RuntimeException('cache invalidator offline');
            }
        };
        $secondObserver = new class ($secondObserverCalls) implements WriteObserverInterface {
            public function __construct(private int &$calls)
            {
            }

            public function onWrite(WriteEvent $event): void
            {
                ++$this->calls;
            }
        };

        $repo = new ObservingRepository($inner, TestEntity::class, $failingObserver, $secondObserver);

        try {
            $repo->transitionAll(static fn (TestEntity $e): TestEntity => new TestEntity($e->id, $e->name, 'published'));
            self::fail('Expected observer exception to propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('cache invalidator offline', $error->getMessage());
        }

        // Commit already landed before observers ran; remaining observers/events did not fire.
        self::assertSame('published', $inner->find(1)?->status);
        self::assertSame('published', $inner->find(2)?->status);
        self::assertSame(0, $secondObserverCalls);
    }

    /**
     * @param list<WriteEvent<EntityInterface>> $events
     */
    private function recordingObserver(array &$events): WriteObserverInterface
    {
        return new class ($events) implements WriteObserverInterface {
            /** @param list<WriteEvent<EntityInterface>> $events */
            public function __construct(private array &$events)
            {
            }

            public function onWrite(WriteEvent $event): void
            {
                $this->events[] = $event;
            }
        };
    }
}
