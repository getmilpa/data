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
 * A {@see RepositoryInterface} that supports atomic read-modify-write transitions over its store.
 *
 * Whereas `find()` followed by `save()` releases the backend lock between read and write — allowing
 * concurrent processes to observe the same state and double-transition an entity —
 * {@see self::transition()} and {@see self::transitionAll()} hold the backend's own exclusion
 * boundary (exclusive `flock` in {@see FileRepository}, `BEGIN IMMEDIATE` in
 * {@see SqliteRepository}, `SELECT … FOR UPDATE` inside a transaction in {@see MysqlRepository},
 * and atomic snapshot application in {@see InMemoryRepository}) across the entire read, callback,
 * validation, and write.
 *
 * Returning `null` from a transition callback is a first-class no-op: storage is not rewritten and
 * no {@see WriteEvent} is emitted. Returning an invalid entity type or a `null`/mismatched id fails
 * closed before any write commits.
 *
 * @template T of EntityInterface
 *
 * @extends RepositoryInterface<T>
 */
interface AtomicRepository extends RepositoryInterface
{
    /**
     * Atomically reads one entity by `$id`, invokes `$transition`, and persists only if it returns
     * a replacement entity.
     *
     * When no entity is stored under `$id`, `$transition` receives `null`. Returning `null` leaves
     * storage untouched (no write, no write observer event) and returns `null`. Returning a
     * replacement entity whose `id()` strictly matches `$id` persists it under the same locked id
     * — supporting both atomic updates and atomic insert-if-absent — and returns a detached
     * snapshot of the persisted entity.
     *
     * Fails closed with `\InvalidArgumentException` before writing anything if `$transition`
     * returns a value that is not an instance of this repository's entity class, carries a `null`
     * id, or carries an id that does not strictly match `$id` (or the pre-captured stored id when
     * the row already existed). If `$transition` throws, the lock or transaction rolls back
     * cleanly with storage untouched and zero write observer events emitted.
     *
     * Callbacks must be synchronous (never suspending across fibers) and must not invoke any
     * method — read or write — on the same repository instance while running; re-entrant calls
     * fail closed with `\LogicException`.
     *
     * @param callable(T|null): (T|null) $transition
     *
     * @throws \InvalidArgumentException when `$transition` returns an invalid entity type or mismatched id
     * @throws \LogicException           when the callback re-enters the same repository instance
     *
     * @return T|null a snapshot of the persisted entity when a transition occurred, or `null` otherwise
     */
    public function transition(int|string $id, callable $transition): ?EntityInterface;

    /**
     * Atomically reads all stored entities in insertion order, invokes `$transition` for each, and
     * persists only those returning a replacement entity.
     *
     * Returning `null` for an entity skips it. If no entity transitions, storage is not rewritten
     * and zero write observer events are emitted. Returns detached snapshots of the persisted
     * entities that actually transitioned, in insertion order.
     *
     * Every replacement entity is validated and serialized before committing the batch: if any
     * callback throws, returns an invalid entity class, or returns a `null` or mismatched id, the
     * entire batch rolls back atomically with storage untouched and zero write observer events
     * emitted.
     *
     * Callbacks must be synchronous (never suspending across fibers) and must not invoke any
     * method — read or write — on the same repository instance while running; re-entrant calls
     * fail closed with `\LogicException`.
     *
     * @param callable(T): (T|null) $transition
     *
     * @throws \InvalidArgumentException when any `$transition` result has an invalid entity type or mismatched id
     * @throws \LogicException           when the callback re-enters the same repository instance
     *
     * @return list<T> snapshots of persisted entities that actually transitioned, in insertion order
     */
    public function transitionAll(callable $transition): array;
}
