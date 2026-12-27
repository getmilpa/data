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
        $bareInner = new class () implements RepositoryInterface {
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
