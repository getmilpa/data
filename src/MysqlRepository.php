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
 * MySQL document-store {@see RepositoryInterface}: the production root — the same six-method
 * contract as {@see FileRepository} and {@see SqliteRepository}, over a MySQL server, and still
 * zero migrations. Each entity class gets one InnoDB table of two payload columns — `id
 * VARCHAR(191)` plus a native `doc JSON` column holding the entity's `toArray()` — created lazily
 * with `CREATE TABLE IF NOT EXISTS` on first use. The `toArray()`/`fromArray()` pair IS the
 * schema: adding a field to an entity never touches the database.
 *
 * The table name derives from the entity class by the exact rule {@see SqliteRepository} uses —
 * snake_case of the short class name plus a crc32 suffix of the fully-qualified name (`App\Blog\
 * Post` becomes `post_2f1f1893`) — so an entity keeps one table name across backends and two
 * classes with the same short name never silently share a table. Tables are utf8mb4 with the
 * binary collation, so id matching is exact — never case-folded or trailing-space-trimmed — and
 * insertion order of {@see self::all()} rides an internal `seq BIGINT UNSIGNED AUTO_INCREMENT`
 * column, exactly as in the SQLite backend.
 *
 * Concurrency is InnoDB row locking. Every fresh-id save runs a locking read (`SELECT … FOR
 * UPDATE`) inside a transaction — the InnoDB equivalent of SqliteRepository's `BEGIN IMMEDIATE` —
 * and re-saves ride the row lock of the single-statement upsert, so concurrent processes can
 * neither mint the same fresh id nor lose each other's rows; {@see self::save()} documents the
 * reasoning.
 *
 * Takes a DSN, not an injected PDO, because the package's construction idiom is a location plus
 * an entity class ({@see FileRepository} a path, {@see SqliteRepository} a database file): the
 * repository owns its connection and opens it lazily on first use, so construction never touches
 * the network — and when the server cannot be reached, the failure is
 * {@see MysqlRepositoryException}, an error that teaches what broke, why it matters, and the ways
 * out, instead of a bare driver error. Needs `ext-pdo_mysql` (suggested, not required, by the
 * package).
 *
 * @template T of EntityInterface
 *
 * @implements AtomicRepository<T>
 * @implements PagesResults<T>
 */
final class MysqlRepository implements AtomicRepository, PagesResults
{
    private ?\PDO $pdo = null;

    private bool $inTransition = false;

    /** The table rows of `$entityClass` live in — see {@see SqlDocumentTable::nameFor()} for the derivation. */
    private readonly string $table;

    /**
     * @param string          $dsn         PDO DSN of the server and database (e.g. `mysql:host=127.0.0.1;port=3306;dbname=app`); when it names no `charset`, `utf8mb4` is appended so unicode documents survive byte-for-byte
     * @param class-string<T> $entityClass the entity class rows are rehydrated into via `fromArray()`
     * @param string|null     $user        the user to connect as, when not carried by the DSN
     * @param string|null     $password    the password to connect with, when not carried by the DSN
     */
    public function __construct(
        private readonly string $dsn,
        private readonly string $entityClass,
        private readonly ?string $user = null,
        private readonly ?string $password = null,
    ) {
        $this->table = SqlDocumentTable::nameFor($entityClass);
    }

    /**
     * Read existing rows for a dry run without creating a database or table on first lookup.
     *
     * @internal
     *
     * @return RepositoryInterface<T>
     */
    public function forMigrationPreview(): RepositoryInterface
    {
        if ($this->pdo !== null) {
            return $this;
        }

        $reader = clone $this;
        $reader->pdo = $this->connect();
        $exists = $reader->run(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :name',
            ['name' => $this->table],
        )->fetchColumn();

        return $exists === false ? new InMemoryRepository($this->entityClass) : $reader;
    }

    /**
     * The entity stored under `$id`, or `null` when no entity is stored under it.
     *
     * @return T|null
     */
    public function find(int|string $id): ?EntityInterface
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $doc = $this->run(
            "SELECT doc FROM `{$this->table}` WHERE id = :id",
            ['id' => (string) $id],
        )->fetchColumn();

        return \is_string($doc) ? $this->hydrateDoc($doc) : null;
    }

    /**
     * Persists `$entity` as one JSON document row. When `$entity->id()` is `null`, the fresh id
     * is computed from a locking read (`SELECT … FOR UPDATE`) inside the transaction — the InnoDB
     * equivalent of SqliteRepository's `BEGIN IMMEDIATE`. Under InnoDB's default REPEATABLE READ
     * a plain SELECT reads a snapshot and takes no locks, so two concurrent savers would compute
     * the same fresh id and the second upsert would silently swallow the first row; `FOR UPDATE`
     * takes exclusive next-key locks over every id it scans plus the gap above them, so a
     * concurrent minting saver blocks until this transaction commits and then sees the row it
     * must not collide with. Re-saves with a preset id ride the upsert itself: one `INSERT … ON
     * DUPLICATE KEY UPDATE` statement is atomic under the unique `id` index's row lock, updating
     * the row in place so the entity's `seq` — its position in {@see self::all()} — never moves.
     * The stored document always carries the id actually used under the key `'id'`, regardless of
     * what `$entity->toArray()` returned for it.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): int|string
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inTransaction(function () use ($entity): array {
            $id = $entity->id() ?? SqlDocumentTable::nextIdFrom($this->storedIdsLocked());
            // Encode BEFORE writing: if encoding throws, the transaction rolls back with the
            // stored rows untouched — the same discipline as FileRepository's encode-before-truncate.
            $this->upsert($id, EntityDocument::encodeJson(EntityDocument::prepareRow($entity, $id)));

            return [true, $id];
        });
    }

    /**
     * Removes the row stored under `$id`. A no-op when no entity is stored under it.
     */
    public function delete(int|string $id): void
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $this->run("DELETE FROM `{$this->table}` WHERE id = :id", ['id' => (string) $id]);
    }

    /**
     * Atomically reads one entity by `$id` under `SELECT … FOR UPDATE`, invokes `$transition`, and
     * persists only if it returns a replacement entity. Returning `null` rolls back without
     * writing.
     *
     * Uses plain `INSERT` when the row was absent (so concurrent insert-if-absent races under
     * `READ COMMITTED` fail closed on the unique key instead of silently overwriting) and
     * `UPDATE … WHERE id = :id` when the row was present.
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
            return $this->inTransaction(function () use ($id, $transition): array {
                $row = $this->run(
                    "SELECT id, doc FROM `{$this->table}` WHERE id = :id FOR UPDATE",
                    ['id' => (string) $id],
                )->fetch(\PDO::FETCH_ASSOC);

                $physicalId = \is_array($row) ? (string) $row['id'] : null;
                $doc = \is_array($row) ? (string) $row['doc'] : null;

                $result = EntityDocument::transitionSqlRow(
                    $physicalId,
                    $doc,
                    $this->entityClass,
                    $id,
                    $this->decode(...),
                    $transition,
                );
                if ($result === null) {
                    return [false, null];
                }

                if ($physicalId === null) {
                    $this->run(
                        "INSERT INTO `{$this->table}` (id, doc) VALUES (:id, :doc)",
                        ['id' => (string) $id, 'doc' => $result[0]],
                    );
                } else {
                    $this->run(
                        "UPDATE `{$this->table}` SET doc = :doc WHERE id = :id",
                        ['id' => $physicalId, 'doc' => $result[0]],
                    );
                }

                return [true, $result[1]];
            });
        } finally {
            $this->inTransition = false;
        }
    }

    /**
     * Atomically reads all stored entities in insertion order under `SELECT … FOR UPDATE`, invokes
     * `$transition` for each, and updates only changed rows. Returning `null` for every entity
     * rolls back without writing.
     *
     * @param callable(T): (T|null) $transition
     *
     * @return list<T>
     */
    public function transitionAll(callable $transition): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        $this->inTransition = true;

        try {
            return $this->inTransaction(function () use ($transition): array {
                [$updates, $transitioned] = EntityDocument::transitionSqlBatch(
                    $this->lockedIdDocs(),
                    $this->entityClass,
                    $this->decode(...),
                    $transition,
                );
                if ($updates === []) {
                    return [false, []];
                }

                $statement = $this->prepare("UPDATE `{$this->table}` SET doc = :doc WHERE id = :id");
                foreach ($updates as $update) {
                    $statement->execute($update);
                }

                return [true, $transitioned];
            });
        } finally {
            $this->inTransition = false;
        }
    }

    private function upsert(int|string $id, string $doc): void
    {
        $this->run(
            "INSERT INTO `{$this->table}` (id, doc) VALUES (:id, :doc)"
            . ' ON DUPLICATE KEY UPDATE doc = VALUES(doc)',
            ['id' => (string) $id, 'doc' => $doc],
        );
    }

    /**
     * Every stored entity, in insertion order — rows come back ordered by the internal
     * auto-increment `seq` column, which records the order ids were first saved regardless of the
     * ids themselves.
     *
     * @return list<T>
     */
    public function all(): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return array_map($this->hydrateDoc(...), $this->docs());
    }

    /**
     * The id to assign to the next entity saved without one of its own — one past the highest
     * integer id currently stored, or `1` when the store holds no integer id. Ids live in a
     * VARCHAR column, so the maximum is computed in PHP over the fetched ids, exactly like
     * `FileRepository` does over its array keys — a stored `'42'` counts as the integer it names,
     * `'custom-id'` does not.
     */
    public function nextId(): int
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return SqlDocumentTable::nextIdFrom($this->storedIds());
    }

    /**
     * Stored entities matching every `$criteria` pair by strict equality. Deliberately filtered in
     * PHP after fetching every row — not pushed into SQL — so equality semantics stay exactly
     * {@see FileRepository}'s (`===` over the decoded `toArray()` values, JSON types intact), at
     * the cost of reading the whole table. For the collection sizes this backend targets that is
     * the right trade; a SQL-side filter could come later without touching the contract.
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function query(array $criteria): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return EntityDocument::queryEntities($this->entityClass, array_map($this->decode(...), $this->docs()), $criteria);
    }

    /**
     * At most `$limit` matching entities, skipping the first `$offset`.
     *
     * With no criteria the bounds go INTO the query, so the rows past the page never leave the engine.
     * With criteria they cannot: matching is strict equality over the decoded document and SQL compares
     * more loosely, so a `LIMIT` applied before a PHP filter that then drops rows would answer a short or
     * wrong page. Correctness first — the filtered path fetches and then slices, and pushing the criteria
     * down with identical semantics is the next slice, named rather than half-built (greenhouse
     * decisions/0215).
     *
     * @param array<string,mixed> $criteria
     *
     * @return list<T>
     */
    public function page(array $criteria, int $limit, int $offset = 0): array
    {
        EntityDocument::assertNotInTransition($this->inTransition);
        EntityDocument::assertPageBounds($limit, $offset);

        if ($criteria === []) {
            return array_map($this->hydrateDoc(...), $this->boundedDocs($limit, $offset));
        }

        return EntityDocument::pageEntities($this->entityClass, array_map($this->decode(...), $this->docs()), $criteria, $limit, $offset);
    }

    /**
     * Runs `$operation` inside a MySQL transaction, committing only when it returns
     * `[true, $result]` and rolling back cleanly on no-op or failure.
     *
     * @template R
     *
     * @param callable(): array{bool, R} $operation
     *
     * @return R
     */
    private function inTransaction(callable $operation): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();

        try {
            [$commit, $result] = $operation();
            $commit ? $pdo->commit() : $pdo->rollBack();

            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * The stored documents for one page, bounded BY THE ENGINE.
     *
     * @return list<string>
     */
    private function boundedDocs(int $limit, int $offset): array
    {
        if ($limit === 0) {
            return [];
        }

        // The bounds are interpolated, not bound. They are integers this method already refused unless
        // they were non-negative, so there is no string to inject — and a PLACEHOLDER would be worse
        // here: a driver that does not emulate prepares binds them as strings, and `LIMIT '20'` is a
        // syntax error.
        /** @var list<string> */
        return $this->run(
            "SELECT doc FROM `{$this->table}` ORDER BY seq LIMIT {$limit} OFFSET {$offset}",
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * @return T
     */
    private function hydrateDoc(string $doc): EntityInterface
    {
        return EntityDocument::hydrate($this->entityClass, $this->decode($doc));
    }

    /**
     * The stored document decoded back to the row `toArray()` produced. The `doc` column is
     * native JSON — MySQL rejects invalid documents at write time — so a non-object here can only
     * mean the table was tampered with outside this class, and it throws instead of guessing.
     *
     * @return array<string,mixed>
     */
    private function decode(string $doc): array
    {
        return EntityDocument::decodeObject($doc, "MySQL table '{$this->table}'");
    }

    /**
     * Every stored document, in insertion order (`ORDER BY seq`).
     *
     * @return list<string>
     */
    private function docs(): array
    {
        /** @var list<string> */
        return $this->run("SELECT doc FROM `{$this->table}` ORDER BY seq")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Every stored `(id, doc)` pair in insertion order, locked with `FOR UPDATE` for atomic batch
     * transitions.
     *
     * @return list<array{id: string, doc: string}>
     */
    private function lockedIdDocs(): array
    {
        $rows = $this->run("SELECT id, doc FROM `{$this->table}` ORDER BY seq FOR UPDATE")->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'doc' => (string) $row['doc']],
            $rows,
        ));
    }

    /**
     * Every stored id, in its VARCHAR form — a plain snapshot read, for callers outside a
     * transaction ({@see self::nextId()} is advisory by contract).
     *
     * @return list<string>
     */
    private function storedIds(): array
    {
        /** @var list<string> */
        return $this->run("SELECT id FROM `{$this->table}`")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Every stored id, read under `FOR UPDATE` — only meaningful inside {@see self::save()}'s
     * transaction, where its exclusive next-key locks serialize concurrent fresh-id minting.
     *
     * @return list<string>
     */
    private function storedIdsLocked(): array
    {
        /** @var list<string> */
        return $this->run("SELECT id FROM `{$this->table}` FOR UPDATE")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Prepares `$sql` on the repository's MySQL connection.
     */
    private function prepare(string $sql): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException("Unable to prepare MySQL statement over table '{$this->table}'");
        }

        return $statement;
    }

    /**
     * Prepares and executes `$sql` with `$params` bound — every value that touches SQL goes
     * through here as a bound parameter, never interpolated, and prepares are native (never
     * emulated), so values travel to the server out-of-band of the SQL text.
     *
     * @param array<string,string> $params
     */
    private function run(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * The lazily-opened connection. The first call does all the setup there is: verifies
     * `ext-pdo_mysql` is loaded, connects with a bounded timeout — a teaching error must arrive
     * in seconds, not when the OS gives up — and creates the entity's table via `CREATE TABLE IF
     * NOT EXISTS` (InnoDB, utf8mb4 with binary collation for exact id matching). A connection
     * that cannot be established fails as {@see MysqlRepositoryException}: what broke, why it
     * matters, the fixes.
     */
    private function pdo(): \PDO
    {
        if ($this->pdo instanceof \PDO) {
            return $this->pdo;
        }

        $pdo = $this->connect();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `{$this->table}` ("
            . 'seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
            . 'id VARCHAR(191) NOT NULL UNIQUE, '
            . 'doc JSON NOT NULL'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
        );

        return $this->pdo = $pdo;
    }

    private function connect(): \PDO
    {
        if (!\extension_loaded('pdo_mysql')) {
            throw MysqlRepositoryException::extensionMissing();
        }

        $dsn = str_contains($this->dsn, 'charset=')
            ? $this->dsn
            : rtrim($this->dsn, ';') . ';charset=utf8mb4';

        try {
            return new \PDO($dsn, $this->user, $this->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\PDOException $e) {
            throw MysqlRepositoryException::unreachable($this->dsn, $e);
        }
    }
}
