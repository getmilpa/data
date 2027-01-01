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
 * Array-backed {@see RepositoryInterface}: same contract as {@see FileRepository}, kept entirely in
 * process memory — for tests and zero-file consumers. Nothing is written to disk and nothing
 * survives past the instance's lifetime.
 *
 * @template T of EntityInterface
 *
 * @implements AtomicRepository<T>
 * @implements PagesResults<T>
 */
final class InMemoryRepository implements AtomicRepository, PagesResults
{
    /** @var array<int|string, array<string,mixed>> */
    private array $rows = [];

    /**
     * @param class-string<T> $entityClass the entity class rows are rehydrated into via `fromArray()`
     */
    public function __construct(private readonly string $entityClass)
    {
    }

    /**
     * The entity stored under `$id`, or `null` when no entity is stored under it.
     *
     * @return T|null
     */
    public function find(int|string $id): ?EntityInterface
    {
        return isset($this->rows[$id]) ? EntityDocument::hydrate($this->entityClass, $this->rows[$id]) : null;
    }

    /**
     * Persists `$entity` in memory. When `$entity->id()` is `null`, a fresh id is assigned via
     * {@see self::nextId()}. The stored row always carries the id actually used under the key
     * `'id'`, regardless of what `$entity->toArray()` returned for it.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): int|string
    {
        $id = $entity->id() ?? $this->nextId();
        $this->rows[$id] = EntityDocument::prepareRow($entity, $id);

        return $id;
    }

    /**
     * Removes the entity stored under `$id`. A no-op when no entity is stored under it.
     */
    public function delete(int|string $id): void
    {
        unset($this->rows[$id]);
    }

    /**
     * Atomically reads one entity by `$id`, invokes `$transition`, and persists only if it returns
     * a replacement entity. Returning `null` leaves memory untouched.
     *
     * @param callable(T|null): (T|null) $transition
     *
     * @return T|null
     */
    public function transition(int|string $id, callable $transition): ?EntityInterface
    {
        $current = isset($this->rows[$id]) ? EntityDocument::hydrate($this->entityClass, $this->rows[$id]) : null;
        $next = $transition($current);
        if ($next === null) {
            return null;
        }

        $validated = EntityDocument::validateTransition($next, $this->entityClass, $id, $current);
        $this->rows[$id] = EntityDocument::prepareRow($validated, $id);

        return $validated;
    }

    /**
     * Atomically reads all stored entities in insertion order, invokes `$transition` for each, and
     * commits the changed rows only after every callback and validation succeeds.
     *
     * @param callable(T): (T|null) $transition
     *
     * @return list<T>
     */
    public function transitionAll(callable $transition): array
    {
        [$updates, $transitioned] = EntityDocument::transitionRowMap($this->rows, $this->entityClass, $transition);
        foreach ($updates as $key => $row) {
            $this->rows[$key] = $row;
        }

        return $transitioned;
    }

    /**
     * Every stored entity, in insertion order.
     *
     * @return list<T>
     */
    public function all(): array
    {
        return EntityDocument::hydrateAll($this->entityClass, $this->rows);
    }

    /**
     * The id to assign to the next entity saved without one of its own — one past the highest
     * integer id currently stored, or `1` when the store holds no integer id.
     */
    public function nextId(): int
    {
        return EntityDocument::nextIntId($this->rows);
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
        return EntityDocument::queryEntities($this->entityClass, $this->rows, $criteria);
    }

    /**
     * At most `$limit` matching entities, skipping the first `$offset`.
     *
     * Nothing is pushed anywhere: this backend already holds every row in memory, so the page is a slice
     * of what is here. It implements the contract so a consumer can page any repository without asking
     * which backend it got.
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function page(array $criteria, int $limit, int $offset = 0): array
    {
        return EntityDocument::pageEntities($this->entityClass, $this->rows, $criteria, $limit, $offset);
    }
}
