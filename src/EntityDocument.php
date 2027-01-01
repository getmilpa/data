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
 * Shared row serialization, hydration, strict-equality filtering, and pagination bounds used
 * across all persistence backends.
 *
 * @internal
 */
final class EntityDocument
{
    private function __construct()
    {
    }

    /**
     * Rehydrates one stored row array into an instance of `$entityClass`.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T>      $entityClass
     * @param array<string, mixed> $row
     *
     * @return T
     */
    public static function hydrate(string $entityClass, array $row): EntityInterface
    {
        return $entityClass::fromArray($row);
    }

    /**
     * Projects `$entity` to its storage row array with the authoritative `$id` stamped under `'id'`.
     *
     * @return array<string, mixed>
     */
    public static function prepareRow(EntityInterface $entity, int|string $id): array
    {
        $row = $entity->toArray();
        $row['id'] = $id;

        return $row;
    }

    /**
     * Encodes a row or collection to JSON, throwing on invalid UTF-8 or unencodable values.
     *
     * @param array<int|string, mixed> $payload
     */
    public static function encodeJson(array $payload, bool $pretty = false): string
    {
        $flags = \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR;

        return json_encode($payload, $pretty ? $flags | \JSON_PRETTY_PRINT : $flags);
    }

    /**
     * Decodes a stored JSON document into an associative row array, failing closed when tampered.
     *
     * @return array<string, mixed>
     */
    public static function decodeObject(string $doc, string $context): array
    {
        $row = json_decode($doc, true);

        if (!\is_array($row)) {
            throw new \RuntimeException(
                "Corrupt document in {$context}: expected a JSON object, got: {$doc}",
            );
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * Returns whether `$row` satisfies every `$criteria` pair by strict equality (`===`).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $criteria
     */
    public static function matches(array $row, array $criteria): bool
    {
        foreach ($criteria as $key => $value) {
            if (!array_key_exists($key, $row) || $row[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rehydrates an ordered list or keyed map of stored rows into instances of `$entityClass`.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T>                         $entityClass
     * @param array<int|string, array<string, mixed>> $rows
     *
     * @return list<T>
     */
    public static function hydrateAll(string $entityClass, array $rows): array
    {
        return array_values(array_map(
            static fn (array $row): EntityInterface => $entityClass::fromArray($row),
            $rows,
        ));
    }

    /**
     * Filters `$rows` by strict equality against `$criteria` and rehydrates the matches.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T>                         $entityClass
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed>                    $criteria
     *
     * @return list<T>
     */
    public static function queryEntities(string $entityClass, array $rows, array $criteria): array
    {
        return self::hydrateAll($entityClass, self::filterRows($rows, $criteria));
    }

    /**
     * Filters `$rows` by `$criteria`, bounds them to `$limit`/`$offset`, and rehydrates the page.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T>                         $entityClass
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed>                    $criteria
     *
     * @return list<T>
     */
    public static function pageEntities(
        string $entityClass,
        array $rows,
        array $criteria,
        int $limit,
        int $offset,
    ): array {
        self::assertPageBounds($limit, $offset);

        return self::hydrateAll(
            $entityClass,
            \array_slice(self::filterRows($rows, $criteria), $offset, $limit),
        );
    }

    /**
     * Filters `$rows` by strict equality against `$criteria`, returning matching rows in order.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @param array<string, mixed>                    $criteria
     *
     * @return list<array<string, mixed>>
     */
    private static function filterRows(array $rows, array $criteria): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => self::matches($row, $criteria),
        ));
    }

    /**
     * Refuses negative pagination bounds where they are passed instead of clamping silently.
     */
    public static function assertPageBounds(int $limit, int $offset): void
    {
        if ($limit < 0) {
            throw new \InvalidArgumentException('A page limit cannot be negative, got ' . $limit . '.');
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException('A page offset cannot be negative, got ' . $offset . '.');
        }
    }

    /**
     * Computes the next integer id from PHP-array keyed rows (one past the highest int key, or 1).
     *
     * @param array<int|string, array<string, mixed>> $rows
     */
    public static function nextIntId(array $rows): int
    {
        $intIds = array_filter(array_keys($rows), static fn (int|string $id): bool => is_int($id));

        return $intIds === [] ? 1 : max($intIds) + 1;
    }

    /**
     * Returns the entity's non-null id, failing closed if a stored row carries no identity.
     */
    public static function requireStoredId(EntityInterface $entity): int|string
    {
        $id = $entity->id();
        if ($id === null) {
            throw new \InvalidArgumentException('Cannot transition a stored entity with a null id.');
        }

        return $id;
    }

    /**
     * Validates that a non-null transition result matches `$entityClass` and `$expectedId` strictly.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T> $entityClass
     *
     * @return T
     */
    public static function validateTransition(
        mixed $candidate,
        string $entityClass,
        int|string $expectedId,
        ?EntityInterface $current = null,
    ): EntityInterface {
        if (!$candidate instanceof $entityClass) {
            throw new \InvalidArgumentException(sprintf(
                'Transition must return an instance of %s or null, got %s.',
                $entityClass,
                get_debug_type($candidate),
            ));
        }

        $nextId = $candidate->id();
        if ($nextId === null) {
            throw new \InvalidArgumentException(sprintf(
                'Transition for id %s returned an entity with a null id.',
                var_export($expectedId, true),
            ));
        }

        if ($nextId !== $expectedId) {
            throw new \InvalidArgumentException(sprintf(
                'Transition for id %s returned an entity with mismatched id %s.',
                var_export($expectedId, true),
                var_export($nextId, true),
            ));
        }

        if ($current !== null && $current->id() !== null && $current->id() !== $nextId) {
            throw new \InvalidArgumentException(sprintf(
                'Transition for stored id %s cannot change identity to %s.',
                var_export($current->id(), true),
                var_export($nextId, true),
            ));
        }

        return $candidate;
    }

    /**
     * Applies `$transition` across a keyed row map without mutating the input map on failure.
     *
     * @template T of EntityInterface
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @param class-string<T>                         $entityClass
     * @param callable(T): (T|null)                   $transition
     *
     * @return array{array<int|string, array<string, mixed>>, list<T>}
     */
    public static function transitionRowMap(array $rows, string $entityClass, callable $transition): array
    {
        $updates = [];
        $transitioned = [];

        foreach ($rows as $key => $row) {
            $current = self::hydrate($entityClass, $row);
            $next = $transition($current);

            if ($next === null) {
                continue;
            }

            $expectedId = self::requireStoredId($current);
            $validated = self::validateTransition($next, $entityClass, $expectedId, $current);
            $updates[$key] = self::prepareRow($validated, $expectedId);
            $transitioned[] = $validated;
        }

        return [$updates, $transitioned];
    }

    /**
     * Evaluates one SQL single-row transition, returning `[encodedJson, validatedEntity]` or `null`
     * when no transition occurred.
     *
     * @template T of EntityInterface
     *
     * @param class-string<T>                        $entityClass
     * @param callable(string): array<string, mixed> $decode
     * @param callable(T|null): (T|null)             $transition
     *
     * @return array{string, T}|null
     */
    public static function transitionSqlRow(
        ?string $doc,
        string $entityClass,
        int|string $id,
        callable $decode,
        callable $transition,
    ): ?array {
        $current = $doc !== null ? self::hydrate($entityClass, $decode($doc)) : null;
        $next = $transition($current);
        if ($next === null) {
            return null;
        }

        $validated = self::validateTransition($next, $entityClass, $id, $current);

        return [self::encodeJson(self::prepareRow($validated, $id)), $validated];
    }

    /**
     * Applies `$transition` to every encoded SQL document, validating and encoding every changed
     * row before any SQL UPDATE executes so failures abort atomically.
     *
     * @template T of EntityInterface
     *
     * @param list<string>                           $docs
     * @param class-string<T>                        $entityClass
     * @param callable(string): array<string, mixed> $decode
     * @param callable(T): (T|null)                  $transition
     *
     * @return array{list<array{id: string, doc: string}>, list<T>}
     */
    public static function transitionSqlBatch(
        array $docs,
        string $entityClass,
        callable $decode,
        callable $transition,
    ): array {
        $updates = [];
        $transitioned = [];

        foreach ($docs as $doc) {
            $current = self::hydrate($entityClass, $decode($doc));
            $next = $transition($current);

            if ($next === null) {
                continue;
            }

            $expectedId = self::requireStoredId($current);
            $validated = self::validateTransition($next, $entityClass, $expectedId, $current);
            $updates[] = [
                'id' => (string) $expectedId,
                'doc' => self::encodeJson(self::prepareRow($validated, $expectedId)),
            ];
            $transitioned[] = $validated;
        }

        return [$updates, $transitioned];
    }
}
