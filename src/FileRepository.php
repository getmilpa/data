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
 * File-JSON {@see RepositoryInterface}: the whole collection lives in one JSON file, keyed by id,
 * read-modify-write on every mutation — the pattern the `example-agent-ready-blog`'s
 * `JsonPostStorage` proved for a single entity, generalized here to any {@see EntityInterface}. Zero
 * DB, zero dependency: a flat file is the entire durability story.
 *
 * A fresh `FileRepository` pointed at the same path — a different process, a different request —
 * reads back exactly what the last write left, because every read and write goes through the file
 * itself rather than an in-memory cache.
 *
 * Every mutation runs under an exclusive `flock` held across the whole read-modify-write cycle,
 * and every read takes a shared lock — so concurrent processes over the same file can neither
 * observe a torn write nor lose each other's rows.
 *
 * @template T of EntityInterface
 *
 * @implements AtomicRepository<T>
 * @implements PagesResults<T>
 */
final class FileRepository implements AtomicRepository, PagesResults
{
    private bool $inTransition = false;

    /**
     * @param string          $file        path to the JSON collection file; its directory is created on first save if missing
     * @param class-string<T> $entityClass the entity class rows are rehydrated into via `fromArray()`
     */
    public function __construct(
        private readonly string $file,
        private readonly string $entityClass,
    ) {
    }

    /**
     * The entity stored under `$id`, or `null` when no entity is stored under it.
     *
     * @return T|null
     */
    public function find(int|string $id): ?EntityInterface
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $row = $this->load()[$id] ?? null;

        return $row === null ? null : EntityDocument::hydrate($this->entityClass, $row);
    }

    /**
     * Persists `$entity` to the file, under one exclusive lock held across the whole
     * read-modify-write cycle — so a concurrent writer to the same file can neither steal the
     * assigned id nor be overwritten. When `$entity->id()` is `null`, a fresh id is assigned via
     * {@see self::nextId()}. The written row always carries the id actually used under the key
     * `'id'`, regardless of what `$entity->toArray()` returned for it.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): int|string
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        /** @var int|string */
        return $this->mutate(static function (array $rows) use ($entity): array {
            $id = $entity->id() ?? EntityDocument::nextIntId($rows);
            $rows[$id] = EntityDocument::prepareRow($entity, $id);

            return [$rows, $id];
        });
    }

    /**
     * Removes the entity stored under `$id`, under the same exclusive read-modify-write lock as
     * {@see self::save()}. A no-op when no entity is stored under it.
     */
    public function delete(int|string $id): void
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        $this->mutate(static function (array $rows) use ($id): array {
            unset($rows[$id]);

            return [$rows, null];
        });
    }

    /**
     * Atomically reads one entity by `$id`, invokes `$transition`, and persists only if it returns
     * a replacement entity — all inside one exclusive `flock` cycle.
     *
     * On an existing file, returning `null` skips writing completely (bytes and mtime untouched).
     * When the collection file does not yet exist, `transition()` creates the empty file before
     * taking `flock(LOCK_EX)` so concurrent insert-if-absent callers serialize on the same inode;
     * returning `null` writes zero bytes (an empty file reads back as an empty collection).
     *
     * @param callable(T|null): (T|null) $transition
     *
     * @return T|null
     */
    public function transition(int|string $id, callable $transition): ?EntityInterface
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $this->inTransition = true;

        try {
            return $this->mutate(function (array $rows) use ($id, $transition): array {
                $current = null;
                $storedId = null;
                if (isset($rows[$id])) {
                    $current = EntityDocument::hydrate($this->entityClass, $rows[$id]);
                    $storedId = EntityDocument::requireStoredId($current);
                    EntityDocument::assertKeyMatchesStoredId($id, $storedId);
                }

                $next = $transition($current);
                if ($next === null) {
                    return [null, null];
                }

                [$snapshotRow, , $persisted] = EntityDocument::snapshotTransition(
                    $next,
                    $this->entityClass,
                    $id,
                    $storedId,
                );
                $rows[$id] = $snapshotRow;

                return [$rows, $persisted];
            });
        } finally {
            $this->inTransition = false;
        }
    }

    /**
     * Atomically reads all stored entities in insertion order, invokes `$transition` for each, and
     * persists only those returning a replacement entity — all inside one exclusive `flock` cycle.
     * Returning `null` for every entity skips writing the file completely; an absent file returns
     * `[]` without creating a file.
     *
     * @param callable(T): (T|null) $transition
     *
     * @return list<T>
     */
    public function transitionAll(callable $transition): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        if (!is_file($this->file)) {
            return [];
        }

        $this->inTransition = true;

        try {
            return $this->mutate(function (array $rows) use ($transition): array {
                [$updates, $transitioned] = EntityDocument::transitionRowMap($rows, $this->entityClass, $transition);
                if ($updates === []) {
                    return [null, []];
                }

                foreach ($updates as $key => $row) {
                    $rows[$key] = $row;
                }

                return [$rows, $transitioned];
            });
        } finally {
            $this->inTransition = false;
        }
    }

    /**
     * Every stored entity, in insertion order — rows live in the file in the order they were
     * first saved, regardless of their ids.
     *
     * @return list<T>
     */
    public function all(): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return EntityDocument::hydrateAll($this->entityClass, $this->load());
    }

    /**
     * The id to assign to the next entity saved without one of its own — one past the highest
     * integer id currently in the file, or `1` when the file holds no integer id.
     */
    public function nextId(): int
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return EntityDocument::nextIntId($this->load());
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

        return EntityDocument::queryEntities($this->entityClass, $this->load(), $criteria);
    }

    /**
     * At most `$limit` matching entities, skipping the first `$offset`.
     *
     * A JSON file is read whole or not at all, so the bounds are applied after loading — the win here is
     * that only the page is DECODED into entities, not that fewer bytes leave the disk. Said plainly
     * because a page that is cheap on SQLite and merely correct here is the honest state of this backend.
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function page(array $criteria, int $limit, int $offset = 0): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return EntityDocument::pageEntities($this->entityClass, $this->load(), $criteria, $limit, $offset);
    }

    /**
     * Reads the current rows under a shared lock, so a writer mid-write can never be observed.
     *
     * @return array<int|string, array<string,mixed>>
     */
    private function load(): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        $handle = fopen($this->file, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Unable to open data file: {$this->file}");
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                throw new \RuntimeException("Unable to lock data file: {$this->file}");
            }

            return $this->decode($this->readLocked($handle));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Runs `$mutation` over the freshly-read rows and persists the rows it returns when non-null,
     * all under one exclusive lock held for the whole read-modify-write cycle — the lock is what
     * turns two concurrent mutations into two sequential ones instead of a lost update.
     *
     * @template R
     *
     * @param callable(array<int|string, array<string,mixed>>): array{array<int|string, array<string,mixed>>|null, R} $mutation rows in, `[rows to persist or null, result]` out
     *
     * @return R the second element of the pair `$mutation` returned
     */
    private function mutate(callable $mutation): mixed
    {
        $dir = \dirname($this->file);
        // The failure is handled right below, with a message naming the
        // directory and what to do about it; PHP's own warning adds nothing
        // and reaches a log the caller may never read.
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Unable to create data directory: {$dir}");
        }

        $handle = fopen($this->file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Unable to open data file: {$this->file}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException("Unable to lock data file: {$this->file}");
            }

            $originalRaw = $this->readLocked($handle);
            [$rows, $result] = $mutation($this->decode($originalRaw));

            if ($rows !== null) {
                $this->writeLocked($handle, $rows, $originalRaw);
            }

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Reads the full contents of an already-locked file handle from byte 0.
     *
     * @param resource $handle
     */
    private function readLocked($handle): string
    {
        if (!rewind($handle)) {
            throw new \RuntimeException("Unable to rewind data file: {$this->file}");
        }

        $raw = stream_get_contents($handle);
        if ($raw === false) {
            throw new \RuntimeException("Unable to read data file: {$this->file}");
        }

        return $raw;
    }

    /**
     * Encodes and writes `$rows` in place on the single exclusively-locked file handle (no sibling
     * temp/lock files), verifying complete delivery before shrinking and restoring only modified
     * prefix bytes on any I/O failure or throwing error handler — preserving files larger than
     * `RLIMIT_FSIZE`.
     *
     * @param resource                                $handle
     * @param array<int|string, array<string, mixed>> $rows
     */
    private function writeLocked($handle, array $rows, string $originalRaw): void
    {
        // Encode BEFORE touching disk: if encoding throws, the file stays byte-untouched.
        $json = EntityDocument::encodeJson($rows, pretty: true);
        $total = \strlen($json);

        @stream_set_write_buffer($handle, 0);

        try {
            if (!@rewind($handle)) {
                throw new \RuntimeException("Unable to rewind data file: {$this->file}");
            }

            $this->writeBytes($handle, $json);

            if (!@ftruncate($handle, $total) || !@fflush($handle)) {
                throw new \RuntimeException("Unable to finalize data file: {$this->file}");
            }

            $stat = fstat($handle);
            if ($stat === false || $stat['size'] !== $total) {
                throw new \RuntimeException("Unable to write complete data file: {$this->file}");
            }
        } catch (\Throwable $writeFailure) {
            $this->restoreOriginal($handle, $originalRaw);

            if ($writeFailure instanceof \RuntimeException) {
                throw $writeFailure;
            }

            throw new \RuntimeException("Unable to write complete data file: {$this->file}", 0, $writeFailure);
        }
    }

    /**
     * Writes every byte of `$bytes` to `$handle`, throwing on any short write or zero-progress call.
     *
     * @param resource $handle
     */
    private function writeBytes($handle, string $bytes): void
    {
        $total = \strlen($bytes);
        $written = 0;

        while ($written < $total) {
            $chunk = @fwrite($handle, substr($bytes, $written));
            if ($chunk === false || $chunk === 0) {
                throw new \RuntimeException("Unable to write complete data file: {$this->file}");
            }
            $written += $chunk;
        }
    }

    /**
     * Restores `$originalRaw` in place by rewriting only the minimal dirty prefix (so bytes beyond
     * an `RLIMIT_FSIZE` cap remain untouched) and shrinking back to original length if the failed
     * write extended the file.
     *
     * @param resource $handle
     */
    private function restoreOriginal($handle, string $originalRaw): void
    {
        try {
            if (!@rewind($handle)) {
                return;
            }

            $currentOnDisk = @stream_get_contents($handle);
            $origLen = \strlen($originalRaw);
            $curLen = $currentOnDisk === false ? null : \strlen($currentOnDisk);
            $dirtyLen = $currentOnDisk === false
                ? $origLen
                : self::dirtyPrefixLength($currentOnDisk, $originalRaw);

            if ($dirtyLen > 0) {
                if (!@rewind($handle)) {
                    return;
                }
                $this->writeBytes($handle, substr($originalRaw, 0, $dirtyLen));
            }

            if ($curLen === null || $curLen > $origLen) {
                @ftruncate($handle, $origLen);
            }

            @fflush($handle);
        } catch (\Throwable) {
            // Best-effort recovery must never mask the primary write failure.
        }
    }

    /**
     * Returns the length of the shortest prefix `[0..n)` that differs between `$current` and
     * `$original` (or `strlen($original)` when `$current` is shorter than `$original`).
     */
    private static function dirtyPrefixLength(string $current, string $original): int
    {
        $origLen = \strlen($original);
        if (\strlen($current) < $origLen) {
            return $origLen;
        }

        for ($i = $origLen - 1; $i >= 0; --$i) {
            if ($current[$i] !== $original[$i]) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * Decodes collection JSON, reserving `[]` strictly for an empty or ASCII-whitespace-only file
     * (`" \t\r\n"`) and failing closed on truncated, non-JSON, or structurally invalid rows.
     *
     * @return array<int|string, array<string,mixed>>
     */
    private function decode(string $json): array
    {
        if (trim($json, " \t\r\n") === '') {
            return [];
        }

        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Corrupt JSON in data file '{$this->file}': {$e->getMessage()}",
                0,
                $e,
            );
        }

        if (!\is_array($data)) {
            throw new \RuntimeException(
                "Corrupt JSON in data file '{$this->file}': expected a JSON object or array.",
            );
        }

        foreach ($data as $key => $row) {
            if (!\is_array($row)) {
                throw new \RuntimeException(
                    "Corrupt row '{$key}' in data file '{$this->file}': expected a JSON object.",
                );
            }

            $rowId = $row['id'] ?? null;
            if (!\is_int($rowId) && !\is_string($rowId)) {
                throw new \RuntimeException(
                    "Corrupt row '{$key}' in data file '{$this->file}': missing int|string 'id'.",
                );
            }

            EntityDocument::assertKeyMatchesStoredId($key, $rowId);
        }

        /** @var array<int|string, array<string,mixed>> $data */
        return $data;
    }
}
