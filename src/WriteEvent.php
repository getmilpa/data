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
 * Immutable persistence notification emitted strictly after a repository write commits.
 *
 * A {@see WriteKind::Saved} event always carries the saved entity and the authoritative id returned
 * by the repository (including newly assigned ids when the input entity carried `null`). A
 * {@see WriteKind::Deleted} event carries only the deleted id and `null` for the entity.
 *
 * @template-covariant T of EntityInterface
 */
final readonly class WriteEvent
{
    /**
     * @param WriteKind       $kind        whether the entity was saved or deleted
     * @param class-string<T> $entityClass the entity class bound to the repository
     * @param int|string      $id          the persisted or deleted entity identifier
     * @param T|null          $entity      the saved entity when `$kind` is `Saved`, or `null` when `Deleted`
     *
     * @throws \InvalidArgumentException when the entity presence disagrees with `$kind`
     */
    public function __construct(
        public WriteKind $kind,
        public string $entityClass,
        public int|string $id,
        public ?EntityInterface $entity = null,
    ) {
        if ($kind === WriteKind::Saved && $entity === null) {
            throw new \InvalidArgumentException('A saved write event must carry the saved entity.');
        }

        if ($kind === WriteKind::Deleted && $entity !== null) {
            throw new \InvalidArgumentException('A deleted write event cannot carry an entity payload.');
        }
    }

    /**
     * Whether this event reports a committed save operation.
     */
    public function isSaved(): bool
    {
        return $this->kind === WriteKind::Saved;
    }

    /**
     * Whether this event reports a committed delete operation.
     */
    public function isDeleted(): bool
    {
        return $this->kind === WriteKind::Deleted;
    }
}
