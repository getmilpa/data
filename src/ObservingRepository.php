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
 * every committed `save()` or `delete()` while keeping all reads (`find`, `all`, `nextId`, `query`,
 * `page`) completely side-effect-free.
 *
 * Notifications fire strictly AFTER the underlying backend succeeds: if the wrapped repository
 * throws during `save()` or `delete()`, no observer is called. On `delete()`, the event fires
 * whenever the backend call returns cleanly (even if the id was absent) so cache invalidators and
 * downstream consumers stay O(1) and race-free without an extra pre-delete read.
 *
 * @template T of EntityInterface
 *
 * @implements RepositoryInterface<T>
 * @implements PagesResults<T>
 */
final class ObservingRepository implements RepositoryInterface, PagesResults
{
    /** @var list<WriteObserverInterface> */
    private readonly array $observers;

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
        $this->inner->delete($id);
        $this->notify(new WriteEvent(WriteKind::Deleted, $this->entityClass, $id));
    }

    /**
     * Every stored entity, in insertion order.
     *
     * @return list<T>
     */
    public function all(): array
    {
        return $this->inner->all();
    }

    /**
     * The id to assign to the next entity saved without one of its own.
     */
    public function nextId(): int|string
    {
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
        if ($this->inner instanceof PagesResults) {
            return $this->inner->page($criteria, $limit, $offset);
        }

        if ($limit < 0) {
            throw new \InvalidArgumentException('A page limit cannot be negative, got ' . $limit . '.');
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException('A page offset cannot be negative, got ' . $offset . '.');
        }

        return \array_slice($this->inner->query($criteria), $offset, $limit);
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
