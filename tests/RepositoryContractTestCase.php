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
use Milpa\Data\PagesResults;
use Milpa\Data\RepositoryInterface;
use Milpa\Data\Tests\Fixtures\Alt\TestEntity as AltTestEntity;
use Milpa\Data\Tests\Fixtures\TestEntity;
use PHPUnit\Framework\TestCase;

/**
 * Behavior every {@see RepositoryInterface} implementation must satisfy, regardless of storage
 * medium. Concrete test cases supply {@see self::createRepository()}; implementation-specific
 * behavior (e.g. file durability) lives in the concrete test case, not here.
 */
abstract class RepositoryContractTestCase extends TestCase
{
    /** @return RepositoryInterface<TestEntity> */
    abstract protected function createRepository(): RepositoryInterface;

    public function testSaveAssignsAnIdWhenTheEntityHasNoneAndPersists(): void
    {
        $repo = $this->createRepository();

        $id = $repo->save(new TestEntity(null, 'First', 'draft'));

        $this->assertNotNull($id);
        $found = $repo->find($id);
        $this->assertNotNull($found);
        $this->assertSame($id, $found->id());
        $this->assertSame('First', $found->name);
        $this->assertSame('draft', $found->status);
    }

    public function testSaveWithAPresetIdKeepsIt(): void
    {
        $repo = $this->createRepository();

        $id = $repo->save(new TestEntity('custom-id', 'Fixed', 'draft'));

        $this->assertSame('custom-id', $id);
        $this->assertSame('custom-id', $repo->find('custom-id')?->id());
    }

    public function testFindReturnsNullForAnUnknownId(): void
    {
        $repo = $this->createRepository();

        $this->assertNull($repo->find(999));
    }

    public function testAllReturnsEveryStoredEntity(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));
        $repo->save(new TestEntity(null, 'B', 'published'));

        $all = $repo->all();

        $this->assertCount(2, $all);
        $this->assertSame(['A', 'B'], array_map(static fn (TestEntity $e): string => $e->name, $all));
    }

    public function testAllReturnsEntitiesInInsertionOrderNotIdOrder(): void
    {
        $repo = $this->createRepository();

        $repo->save(new TestEntity('z', 'First', 'draft'));
        $repo->save(new TestEntity('a', 'Second', 'draft'));
        $repo->save(new TestEntity(null, 'Third', 'draft'));

        $this->assertSame(
            ['First', 'Second', 'Third'],
            array_map(static fn (TestEntity $e): string => $e->name, $repo->all()),
            'all() must return entities in insertion order — the order they were first saved — not id order',
        );
    }

    public function testResavingAnExistingIdUpdatesInPlaceWithoutMovingItsPosition(): void
    {
        $repo = $this->createRepository();

        $repo->save(new TestEntity('a', 'First', 'draft'));
        $repo->save(new TestEntity('b', 'Second', 'draft'));
        $repo->save(new TestEntity('c', 'Third', 'draft'));

        $repo->save(new TestEntity('a', 'First, revised', 'published'));

        $all = $repo->all();
        $this->assertCount(3, $all, 're-saving an existing id must update the stored entity, not append a new one');
        $this->assertSame(
            ['First, revised', 'Second', 'Third'],
            array_map(static fn (TestEntity $e): string => $e->name, $all),
            'a re-saved entity keeps the position of its first save in all()',
        );
        $this->assertSame('published', $repo->find('a')?->status);
    }

    public function testAllIsEmptyForAnEmptyRepository(): void
    {
        $repo = $this->createRepository();

        $this->assertSame([], $repo->all());
    }

    public function testQueryMatchesEntitiesByEqualityCriteria(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));
        $repo->save(new TestEntity(null, 'B', 'published'));
        $repo->save(new TestEntity(null, 'C', 'published'));

        $published = $repo->query(['status' => 'published']);

        $this->assertCount(2, $published);
        $this->assertSame(['B', 'C'], array_map(static fn (TestEntity $e): string => $e->name, $published));
    }

    public function testQueryWithEmptyCriteriaMatchesEveryEntity(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));
        $repo->save(new TestEntity(null, 'B', 'published'));

        $this->assertCount(2, $repo->query([]));
    }

    public function testQueryWithNoMatchesReturnsAnEmptyList(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));

        $this->assertSame([], $repo->query(['status' => 'archived']));
    }

    public function testDeleteRemovesTheEntity(): void
    {
        $repo = $this->createRepository();
        $id = $repo->save(new TestEntity(null, 'A', 'draft'));

        $repo->delete($id);

        $this->assertNull($repo->find($id));
        $this->assertSame([], $repo->all());
    }

    public function testDeleteOfAnUnknownIdIsANoOp(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));

        $repo->delete('does-not-exist');

        $this->assertCount(1, $repo->all());
    }

    public function testNextIdIsOneForAnEmptyRepository(): void
    {
        $repo = $this->createRepository();

        $this->assertSame(1, $repo->nextId());
    }

    public function testNextIdIsMonotonic(): void
    {
        $repo = $this->createRepository();

        $first = $repo->save(new TestEntity(null, 'A', 'draft'));
        $second = $repo->save(new TestEntity(null, 'B', 'draft'));
        $third = $repo->save(new TestEntity(null, 'C', 'draft'));

        $this->assertSame([1, 2, 3], [$first, $second, $third]);
        $this->assertSame(4, $repo->nextId());
    }

    public function testTwoEntitiesDoNotBleedIntoEachOther(): void
    {
        $repo = $this->createRepository();

        $idA = $repo->save(new TestEntity(null, 'A', 'draft'));
        $idB = $repo->save(new TestEntity(null, 'B', 'published'));

        $foundA = $repo->find($idA);
        $foundB = $repo->find($idB);

        $this->assertNotNull($foundA);
        $this->assertNotNull($foundB);
        $this->assertSame('A', $foundA->name);
        $this->assertSame('draft', $foundA->status);
        $this->assertSame('B', $foundB->name);
        $this->assertSame('published', $foundB->status);
    }

    public function testAPageIsBoundedAndKeepsInsertionOrder(): void
    {
        $repo = $this->createRepository();
        foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
            $repo->save(new TestEntity(null, $name, 'draft'));
        }

        $this->assertInstanceOf(PagesResults::class, $repo, 'every backend in this package pages');
        $this->assertSame(['A', 'B'], $this->names($repo->page([], 2)));
        $this->assertSame(['C', 'D'], $this->names($repo->page([], 2, 2)));
        $this->assertSame(['E'], $this->names($repo->page([], 2, 4)), 'a short last page is a page');
        $this->assertSame([], $this->names($repo->page([], 2, 99)), 'past the end is empty, not an error');
    }

    public function testAPageOfAFilteredCollectionFiltersFirstAndBoundsAfter(): void
    {
        // The order matters and is the reason the SQL backends do NOT push a LIMIT here: bounding before
        // filtering would answer a short page, or the wrong rows entirely.
        $repo = $this->createRepository();
        foreach ([['A', 'draft'], ['B', 'published'], ['C', 'draft'], ['D', 'published'], ['E', 'published']] as $row) {
            $repo->save(new TestEntity(null, $row[0], $row[1]));
        }

        $this->assertSame(['B', 'D'], $this->names($repo->page(['status' => 'published'], 2)));
        $this->assertSame(['E'], $this->names($repo->page(['status' => 'published'], 2, 2)));
        $this->assertSame([], $this->names($repo->page(['status' => 'archived'], 10)));
    }

    public function testAZeroLimitAnswersAnEmptyPageAndTouchesNothing(): void
    {
        $repo = $this->createRepository();
        $repo->save(new TestEntity(null, 'A', 'draft'));

        $this->assertSame([], $repo->page([], 0));
        $this->assertSame([], $repo->page(['status' => 'draft'], 0));
    }

    public function testANegativeBoundIsRefusedRatherThanClamped(): void
    {
        $repo = $this->createRepository();

        foreach ([[-1, 0], [0, -1]] as $bounds) {
            try {
                $repo->page([], $bounds[0], $bounds[1]);
                $this->fail('a negative bound must be refused, not clamped to an empty page');
            } catch (\InvalidArgumentException $refused) {
                $this->assertMatchesRegularExpression('/cannot be negative/', $refused->getMessage());
            }
        }
    }

    public function testAPageOfEverythingIsTheSameAsAll(): void
    {
        $repo = $this->createRepository();
        foreach (['A', 'B', 'C'] as $name) {
            $repo->save(new TestEntity(null, $name, 'draft'));
        }

        $this->assertSame($this->names($repo->all()), $this->names($repo->page([], 100)));
    }

    public function testRepositoryImplementsAtomicRepository(): void
    {
        $this->assertInstanceOf(AtomicRepository::class, $this->createRepository());
    }

    public function testTransitionAtomicallyUpdatesExistingEntityAndPreservesOrder(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity('a', 'First', 'draft'));
        $repo->save(new TestEntity('b', 'Second', 'draft'));
        $repo->save(new TestEntity('c', 'Third', 'draft'));

        $updated = $repo->transition('a', static function (?TestEntity $current): ?TestEntity {
            self::assertNotNull($current);
            self::assertSame('First', $current->name);

            return new TestEntity($current->id, 'First, published', 'published');
        });

        $this->assertNotNull($updated);
        $this->assertSame('a', $updated->id());
        $this->assertSame('First, published', $updated->name);
        $this->assertSame('published', $repo->find('a')?->status);
        $this->assertSame(['First, published', 'Second', 'Third'], $this->names($repo->all()));
    }

    public function testTransitionReturningNullLeavesStorageUntouched(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity('a', 'Original', 'draft'));

        $this->assertNull($repo->transition('a', static fn (?TestEntity $current): ?TestEntity => null));
        $this->assertSame('Original', $repo->find('a')?->name);
        $this->assertSame('draft', $repo->find('a')?->status);

        $seen = 'not-called';
        $missing = $repo->transition('missing', static function (?TestEntity $current) use (&$seen): ?TestEntity {
            $seen = $current;

            return null;
        });

        $this->assertNull($seen);
        $this->assertNull($missing);
        $this->assertNull($repo->find('missing'));
    }

    public function testTransitionSupportsAtomicInsertIfAbsentIncludingZeroId(): void
    {
        $repo = $this->atomicRepository();

        $created = $repo->transition('slot-1', static fn (?TestEntity $current): ?TestEntity => $current === null
            ? new TestEntity('slot-1', 'Claimed', 'active')
            : null);

        $this->assertNotNull($created);
        $this->assertSame('slot-1', $created->id());
        $this->assertSame('Claimed', $repo->find('slot-1')?->name);

        $second = $repo->transition('slot-1', static fn (?TestEntity $current): ?TestEntity => $current === null
            ? new TestEntity('slot-1', 'Duplicate', 'active')
            : null);
        $this->assertNull($second);
        $this->assertSame('Claimed', $repo->find('slot-1')?->name);

        $zero = $repo->transition(0, static fn (?TestEntity $current): ?TestEntity => $current === null
            ? new TestEntity(0, 'Zero', 'active')
            : null);
        $this->assertNotNull($zero);
        $this->assertSame(0, $zero->id());
        $this->assertSame('Zero', $repo->find(0)?->name);
    }

    public function testTransitionFailsClosedOnInvalidClassNullIdOrMismatchedId(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity(1, 'Original', 'draft'));

        $cases = [
            'wrong entity class' => [1, static fn (?TestEntity $c): AltTestEntity => new AltTestEntity(1, 'Wrong', 'live')],
            'non-entity return' => [1, static fn (?TestEntity $c): string => 'not-an-entity'],
            'null id' => [1, static fn (?TestEntity $c): TestEntity => new TestEntity(null, 'NoId', 'live')],
            'different int id' => [1, static fn (?TestEntity $c): TestEntity => new TestEntity(2, 'Other', 'live')],
            'string id for int key' => [1, static fn (?TestEntity $c): TestEntity => new TestEntity('1', 'Coerced', 'live')],
            'int key mutated via string lookup' => ['1', static fn (?TestEntity $c): TestEntity => new TestEntity('1', 'Coerced', 'live')],
            'insert-if-absent mismatched id' => ['new-a', static fn (?TestEntity $c): TestEntity => new TestEntity('new-b', 'Wrong', 'live')],
        ];

        foreach ($cases as $label => [$targetId, $callback]) {
            try {
                /** @phpstan-ignore-next-line intentional runtime contract violation test */
                $repo->transition($targetId, $callback);
                $this->fail("Expected InvalidArgumentException for {$label}.");
            } catch (\InvalidArgumentException) {
                // fail-closed rejection expected
            }
        }

        $stored = $repo->find(1);
        $this->assertNotNull($stored);
        $this->assertSame(1, $stored->id());
        $this->assertSame('Original', $stored->name);
        $this->assertSame('draft', $stored->status);
        $this->assertCount(1, $repo->all());
    }

    public function testTransitionReleasesLockAndLeavesStorageUntouchedWhenCallbackThrows(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity(1, 'Original', 'draft'));

        try {
            $repo->transition(1, static function (?TestEntity $current): ?TestEntity {
                throw new \RuntimeException('transition aborted');
            });
            $this->fail('Expected callback exception to propagate.');
        } catch (\RuntimeException $error) {
            $this->assertSame('transition aborted', $error->getMessage());
        }

        $this->assertSame('Original', $repo->find(1)?->name);

        // Lock / transaction must be cleanly released so subsequent writes succeed.
        $recovered = $repo->transition(1, static fn (?TestEntity $current): ?TestEntity => $current === null
            ? null
            : new TestEntity($current->id, 'Recovered', 'published'));
        $this->assertSame('Recovered', $recovered?->name);
        $this->assertSame('Recovered', $repo->find(1)?->name);
    }

    public function testTransitionAllPersistsOnlyTransitionedEntitiesInInsertionOrder(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity('z', 'First', 'draft'));
        $repo->save(new TestEntity('a', 'Second', 'published'));
        $repo->save(new TestEntity(42, 'Third', 'draft'));
        $repo->save(new TestEntity('003', 'Fourth', 'archived'));

        $changed = $repo->transitionAll(static fn (TestEntity $entity): ?TestEntity => $entity->status === 'draft'
            ? new TestEntity($entity->id, $entity->name . '!', 'published')
            : null);

        $this->assertSame(['z', 42], array_map(static fn (TestEntity $e): int|string|null => $e->id(), $changed));
        $this->assertSame(['First!', 'Third!'], $this->names($changed));
        $this->assertSame(['First!', 'Second', 'Third!', 'Fourth'], $this->names($repo->all()));
        $this->assertSame('published', $repo->find('z')?->status);
        $this->assertSame('published', $repo->find(42)?->status);
        $this->assertSame('archived', $repo->find('003')?->status);
    }

    public function testTransitionAllNoOpAndEmptyStoreReturnEmptyList(): void
    {
        $repo = $this->atomicRepository();

        $calls = 0;
        $this->assertSame([], $repo->transitionAll(static function (TestEntity $entity) use (&$calls): ?TestEntity {
            ++$calls;

            return null;
        }));
        $this->assertSame(0, $calls);

        $repo->save(new TestEntity(1, 'One', 'draft'));
        $repo->save(new TestEntity(2, 'Two', 'published'));

        $this->assertSame([], $repo->transitionAll(static fn (TestEntity $entity): ?TestEntity => null));
        $this->assertSame(['One', 'Two'], $this->names($repo->all()));
    }

    public function testTransitionAllRollsBackAtomicallyOnMidBatchExceptionOrValidationFailure(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity(1, 'One', 'draft'));
        $repo->save(new TestEntity(2, 'Two', 'draft'));
        $repo->save(new TestEntity(3, 'Three', 'draft'));

        // Mid-batch callback exception after row 1 already returned a replacement.
        try {
            $repo->transitionAll(static function (TestEntity $entity): ?TestEntity {
                if ($entity->id === 2) {
                    throw new \RuntimeException('mid-batch failure');
                }

                return new TestEntity($entity->id, $entity->name, 'published');
            });
            $this->fail('Expected mid-batch exception to propagate.');
        } catch (\RuntimeException $error) {
            $this->assertSame('mid-batch failure', $error->getMessage());
        }

        $this->assertSame(['draft', 'draft', 'draft'], array_map(static fn (TestEntity $e): string => $e->status, $repo->all()));

        // Mid-batch validation failures after row 1 already returned a valid replacement.
        $invalidMidBatch = [
            'mismatched id' => static fn (TestEntity $e): TestEntity => $e->id === 2
                ? new TestEntity(99, $e->name, 'published')
                : new TestEntity($e->id, $e->name, 'published'),
            'null id' => static fn (TestEntity $e): TestEntity => $e->id === 2
                ? new TestEntity(null, $e->name, 'published')
                : new TestEntity($e->id, $e->name, 'published'),
            'wrong class' => static fn (TestEntity $e): AltTestEntity|TestEntity => $e->id === 2
                ? new AltTestEntity(2, $e->name, 'published')
                : new TestEntity($e->id, $e->name, 'published'),
        ];

        foreach ($invalidMidBatch as $label => $callback) {
            try {
                /** @phpstan-ignore-next-line intentional runtime contract violation test */
                $repo->transitionAll($callback);
                $this->fail("Expected InvalidArgumentException for mid-batch {$label}.");
            } catch (\InvalidArgumentException) {
                // whole batch must roll back cleanly
            }

            $this->assertSame(
                ['draft', 'draft', 'draft'],
                array_map(static fn (TestEntity $e): string => $e->status, $repo->all()),
                "Mid-batch {$label} must leave every entity untouched.",
            );
        }

        // Subsequent transition still succeeds after rollbacks.
        $recovered = $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => $e->id === 3
            ? new TestEntity(3, 'Three', 'published')
            : null);
        $this->assertCount(1, $recovered);
        $this->assertSame('published', $repo->find(3)?->status);
    }

    public function testReEntrantReadOrWriteInsideTransitionFailsClosedWithoutDeadlocking(): void
    {
        $repo = $this->atomicRepository();
        $repo->save(new TestEntity(1, 'One', 'draft'));
        $repo->save(new TestEntity(2, 'Two', 'draft'));

        $reEntrantOps = [
            'find' => static fn () => $repo->find(2),
            'all' => static fn () => $repo->all(),
            'save' => static fn () => $repo->save(new TestEntity(3, 'Three', 'draft')),
            'transition' => static fn () => $repo->transition(2, static fn (?TestEntity $e): ?TestEntity => null),
        ];

        foreach ($reEntrantOps as $label => $op) {
            try {
                $repo->transition(1, static function (?TestEntity $current) use ($op): ?TestEntity {
                    $op();

                    return $current;
                });
                $this->fail("Expected LogicException for re-entrant {$label} inside transition().");
            } catch (\LogicException $error) {
                $this->assertStringContainsString('re-enter', $error->getMessage());
            }
        }

        try {
            $repo->transitionAll(static function (TestEntity $current) use ($repo): ?TestEntity {
                $repo->find(2);

                return $current;
            });
            $this->fail('Expected LogicException for re-entrant find() inside transitionAll().');
        } catch (\LogicException $error) {
            $this->assertStringContainsString('re-enter', $error->getMessage());
        }

        // Lock and guard must be released cleanly so subsequent calls succeed.
        $this->assertSame('One', $repo->find(1)?->name);
        $this->assertSame('Two', $repo->find(2)?->name);
        $this->assertCount(2, $repo->all());
    }

    /** @return AtomicRepository<TestEntity> */
    private function atomicRepository(): AtomicRepository
    {
        $repo = $this->createRepository();
        $this->assertInstanceOf(AtomicRepository::class, $repo);

        /** @var AtomicRepository<TestEntity> $repo */
        return $repo;
    }

    /**
     * @param list<TestEntity> $entities
     *
     * @return list<string>
     */
    private function names(array $entities): array
    {
        return array_map(static fn (TestEntity $e): string => $e->name, $entities);
    }
}
