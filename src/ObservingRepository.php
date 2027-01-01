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

namespace Milpa\Data;

/**
 * Composable repository decorator that notifies {@see WriteObserverInterface} subscribers after
 * every committed `save()`, `delete()`, `transition()`, or `transitionAll()` while keeping all
 * reads (`find`, `all`, `nextId`, `query`, `page`) and no-op transitions completely
 * side-effect-free.
 *
 * Notifications fire strictly AFTER the underlying backend commits: if the wrapped repository
 * throws during `save()`, `delete()`, `transition()`, or `transitionAll()`, no observer is called.
 * Conversely, because observers run post-commit, an exception thrown by an observer propagates
 * while leaving the already-committed storage change intact and stopping notification of any
 * remaining observers or batch events — callers must not blindly retry assuming a rollback. On
 * `delete()`, the event fires whenever the backend call returns cleanly (even if the id was absent)
 * so cache invalidators and downstream consumers stay O(1) and race-free without an extra
 * pre-delete read.
 *
 * @template T of EntityInterface
 *
 * @implements AtomicRepository<T>
 * @implements PagesResults<T>
 */
final class ObservingRepository implements AtomicRepository, PagesResults
{
    /** @var list<WriteObserverInterface> */
    private readonly array $observers;

    private bool $inTransition = false;

    /**
     * @param RepositoryInterface<T> $inner        the underlying repository backend
     * @param class-string<T>        $entityClass  the entity class bound to the repository
     * @param WriteObserverInterface ...$observers observers notified in registration order after committed writes
     */
    public function __construct(
        private readonly RepositoryInterface $inner,
        private readonly string $entityClass,
        WriteObserverInterface ...$observers,
    ) {
        $this->observers = array_values($observers);
    }

    /**
     * The entity stored under `$id`, or `null` when no entity is stored under it.
     *
     * @return T|null
     */
    public function find(int|string $id): ?EntityInterface
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inner->find($id);
    }

    /**
     * Persists `$entity` through the inner repository, then notifies all observers with the
     * authoritative id returned by the backend.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): int|string
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $id = $this->inner->save($entity);
        $this->notify(new WriteEvent(WriteKind::Saved, $this->entityClass, $id, $entity));

        return $id;
    }

    /**
     * Removes the entity stored under `$id` through the inner repository, then notifies all
     * observers.
     */
    public function delete(int|string $id): void
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $this->inner->delete($id);
        $this->notify(new WriteEvent(WriteKind::Deleted, $this->entityClass, $id));
    }

    /**
     * Atomically transitions the entity stored under `$id` through the inner repository, then
     * notifies all observers strictly after commit when a replacement entity was persisted. If an
     * observer throws, storage remains committed and remaining observers are not notified.
     *
     * @param callable(T|null): (T|null) $transition
     *
     * @return T|null
     */
    public function transition(int|string $id, callable $transition): ?EntityInterface
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $inner = $this->atomicInner();
        $this->inTransition = true;

        try {
            $persisted = $inner->transition($id, $transition);
        } finally {
            $this->inTransition = false;
        }

        if ($persisted !== null) {
            $this->notify(new WriteEvent(WriteKind::Saved, $this->entityClass, $id, $persisted));
        }

        return $persisted;
    }

    /**
     * Atomically transitions stored entities through the inner repository, then notifies all
     * observers in insertion order strictly after commit — only for entities that transitioned. If
     * an observer throws, the batch remains committed and remaining notifications are skipped.
     *
     * @param callable(T): (T|null) $transition
     *
     * @return list<T>
     */
    public function transitionAll(callable $transition): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $inner = $this->atomicInner();
        $this->inTransition = true;

        try {
            $persisted = $inner->transitionAll($transition);
        } finally {
            $this->inTransition = false;
        }

        foreach ($persisted as $entity) {
            $entityId = EntityDocument::requireStoredId($entity);
            $this->notify(new WriteEvent(WriteKind::Saved, $this->entityClass, $entityId, $entity));
        }

        return $persisted;
    }

    /**
     * Every stored entity, in insertion order.
     *
     * @return list<T>
     */
    public function all(): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inner->all();
    }

    /**
     * The id to assign to the next entity saved without one of its own.
     */
    public function nextId(): int|string
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inner->nextId();
    }

    /**
     * Stored entities matching every `$criteria` pair by strict equality.
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function query(array $criteria): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inner->query($criteria);
    }

    /**
     * At most `$limit` matching entities, skipping the first `$offset`.
     *
     * Delegates directly when the inner repository implements {@see PagesResults}; otherwise slices
     * {@see self::query()} after enforcing the same non-negative bound invariants.
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function page(array $criteria, int $limit, int $offset = 0): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        if ($this->inner instanceof PagesResults) {
            /** @var list<T> */
            return $this->inner->page($criteria, $limit, $offset);
        }

        EntityDocument::assertPageBounds($limit, $offset);

        return \array_slice($this->inner->query($criteria), $offset, $limit);
    }

    /**
     * Returns the inner repository as an {@see AtomicRepository}, failing closed if it does not
     * support atomic transitions.
     *
     * @return AtomicRepository<T>
     */
    private function atomicInner(): AtomicRepository
    {
        if (!$this->inner instanceof AtomicRepository) {
            throw new \LogicException(sprintf(
                'ObservingRepository cannot run atomic transitions because %s does not implement %s.',
                $this->inner::class,
                AtomicRepository::class,
            ));
        }

        /** @var AtomicRepository<T> $inner */
        $inner = $this->inner;

        return $inner;
    }

    /**
     * Delivers `$event` to every registered observer in registration order.
     *
     * @param WriteEvent<T> $event
     */
    private function notify(WriteEvent $event): void
    {
        foreach ($this->observers as $observer) {
            $observer->onWrite($event);
        }
    }
}
