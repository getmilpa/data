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
 * SQLite document-store {@see RepositoryInterface}: the same six-method contract as
 * {@see FileRepository}, over a real database file — and still zero migrations, because the table
 * is not a schema. Each entity class gets one table of two payload columns — `id TEXT` plus `doc
 * TEXT` holding the entity's `toArray()` as JSON — created lazily with `CREATE TABLE IF NOT
 * EXISTS` on first use. The `toArray()`/`fromArray()` pair IS the schema: adding a field to an
 * entity never touches the database.
 *
 * The table name derives from the entity class: snake_case of the short class name plus a crc32
 * suffix of the fully-qualified name — `App\Blog\Post` becomes `post_2f1f1893`. The suffix is what
 * lets two classes with the same short name share one database file without silently sharing a
 * table. Ids live in the `id TEXT` column through their string form, so — as with the PHP array
 * keys backing {@see FileRepository} — `1` and `'1'` name the same row; the typed id survives
 * inside the JSON document.
 *
 * Insertion order of {@see self::all()} rides an internal `seq INTEGER PRIMARY KEY AUTOINCREMENT`
 * column; re-saving an existing id updates its row in place, so `seq` — and with it the entity's
 * position — never moves. Concurrency is SQLite's own locking, the way `flock` is
 * {@see FileRepository}'s: every save runs inside an immediate transaction held across id
 * assignment and the write, so concurrent processes can neither mint the same fresh id nor lose
 * each other's rows.
 *
 * Needs `ext-pdo_sqlite` (suggested, not required, by the package — the other backends need no
 * extension). A missing extension, or a database path that cannot be created or opened, fails
 * with an error that says what broke, why it matters, and how to fix it.
 *
 * @template T of EntityInterface
 *
 * @implements AtomicRepository<T>
 * @implements PagesResults<T>
 */
final class SqliteRepository implements AtomicRepository, PagesResults
{
    private ?\PDO $pdo = null;

    private bool $inTransition = false;

    /** The table rows of `$entityClass` live in — see {@see SqlDocumentTable::nameFor()} for the derivation. */
    private readonly string $table;

    /**
     * @param string          $dbPath      path to the SQLite database file; the file — and its directory — are created on first use if missing
     * @param class-string<T> $entityClass the entity class rows are rehydrated into via `fromArray()`
     */
    public function __construct(
        private readonly string $dbPath,
        private readonly string $entityClass,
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
        if (!is_file($this->dbPath)) {
            return new InMemoryRepository($this->entityClass);
        }

        $reader = clone $this;
        $reader->pdo = $this->connect(readOnly: true);
        $exists = $reader->run(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name COLLATE NOCASE",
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
            "SELECT doc FROM \"{$this->table}\" WHERE id = :id",
            ['id' => (string) $id],
        )->fetchColumn();

        return \is_string($doc) ? $this->hydrateDoc($doc) : null;
    }

    /**
     * Persists `$entity` as one JSON document row, inside an immediate transaction held across id
     * assignment and the write — so a concurrent saver against the same file can neither mint the
     * same fresh id nor be overwritten. When `$entity->id()` is `null`, a fresh id is assigned via
     * {@see self::nextId()}. Re-saving an existing id updates its row in place, keeping the
     * entity's insertion position in {@see self::all()}. The stored document always carries the id
     * actually used under the key `'id'`, regardless of what `$entity->toArray()` returned for it.
     *
     * @param T $entity
     */
    public function save(EntityInterface $entity): int|string
    {
        EntityDocument::assertNotInTransition($this->inTransition);

        return $this->inImmediateTransaction(function () use ($entity): array {
            $id = $entity->id() ?? SqlDocumentTable::nextIdFrom($this->storedIds());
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
        $this->run("DELETE FROM \"{$this->table}\" WHERE id = :id", ['id' => (string) $id]);
    }

    /**
     * Atomically reads one entity by `$id`, invokes `$transition`, and persists only if it returns
     * a replacement entity — inside one `BEGIN IMMEDIATE` transaction so concurrent processes
     * serialize cleanly. Returning `null` rolls back without writing.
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
            return $this->inImmediateTransaction(function () use ($id, $transition): array {
                $row = $this->run(
                    "SELECT id, doc FROM \"{$this->table}\" WHERE id = :id",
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
                        "INSERT INTO \"{$this->table}\" (id, doc) VALUES (:id, :doc)",
                        ['id' => (string) $id, 'doc' => $result[0]],
                    );
                } else {
                    $this->run(
                        "UPDATE \"{$this->table}\" SET doc = :doc WHERE id = :id",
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
     * Atomically reads all stored entities in insertion order, invokes `$transition` for each, and
     * updates only changed rows — inside one `BEGIN IMMEDIATE` transaction. Returning `null` for
     * every entity rolls back without writing.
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
            return $this->inImmediateTransaction(function () use ($transition): array {
                [$updates, $transitioned] = EntityDocument::transitionSqlBatch(
                    $this->lockedIdDocs(),
                    $this->entityClass,
                    $this->decode(...),
                    $transition,
                );
                if ($updates === []) {
                    return [false, []];
                }

                $statement = $this->prepare("UPDATE \"{$this->table}\" SET doc = :doc WHERE id = :id");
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
            "INSERT INTO \"{$this->table}\" (id, doc) VALUES (:id, :doc)"
            . ' ON CONFLICT(id) DO UPDATE SET doc = excluded.doc',
            ['id' => (string) $id, 'doc' => $doc],
        );
    }

    /**
     * Every stored entity, in insertion order — rows come back ordered by the internal
     * autoincrement `seq` column, which records the order ids were first saved regardless of the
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
     * integer id currently stored, or `1` when the store holds no integer id. Ids live in a TEXT
     * column, so the maximum is computed in PHP over the fetched ids, exactly like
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
     * Runs `$operation` inside an immediate SQLite transaction, committing only when it returns
     * `[true, $result]` and rolling back cleanly on no-op or failure.
     *
     * Uses an explicit `$started` flag instead of `PDO::inTransaction()` because PHP 8.3's
     * `pdo_sqlite` leaves `inTransaction()` false after raw `exec('BEGIN IMMEDIATE')`.
     *
     * @template R
     *
     * @param callable(): array{bool, R} $operation
     *
     * @return R
     */
    private function inImmediateTransaction(callable $operation): mixed
    {
        $pdo = $this->pdo();
        $pdo->exec('BEGIN IMMEDIATE');

        try {
            [$commit, $result] = $operation();
            $pdo->exec($commit ? 'COMMIT' : 'ROLLBACK');

            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // SQLite may have already rolled back on an I/O or constraint error; preserve $e.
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
            "SELECT doc FROM \"{$this->table}\" ORDER BY seq LIMIT {$limit} OFFSET {$offset}",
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
     * The stored document decoded back to the row `toArray()` produced. A non-object document can
     * only mean the table was tampered with outside this class, so it throws instead of guessing.
     *
     * @return array<string,mixed>
     */
    private function decode(string $doc): array
    {
        return EntityDocument::decodeObject($doc, "SQLite table '{$this->table}' ({$this->dbPath})");
    }

    /**
     * Every stored document, in insertion order (`ORDER BY seq`).
     *
     * @return list<string>
     */
    private function docs(): array
    {
        /** @var list<string> */
        return $this->run("SELECT doc FROM \"{$this->table}\" ORDER BY seq")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Every stored `(id, doc)` pair in insertion order for atomic batch transitions.
     *
     * @return list<array{id: string, doc: string}>
     */
    private function lockedIdDocs(): array
    {
        $rows = $this->run("SELECT id, doc FROM \"{$this->table}\" ORDER BY seq")->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_map(
            static fn (array $row): array => ['id' => (string) $row['id'], 'doc' => (string) $row['doc']],
            $rows,
        ));
    }

    /**
     * Every stored id, in its TEXT form.
     *
     * @return list<string>
     */
    private function storedIds(): array
    {
        /** @var list<string> */
        return $this->run("SELECT id FROM \"{$this->table}\"")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Prepares `$sql` on the repository's SQLite connection.
     */
    private function prepare(string $sql): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        if ($statement === false) {
            throw new \RuntimeException("Unable to prepare SQLite statement over: {$this->dbPath}");
        }

        return $statement;
    }

    /**
     * Prepares and executes `$sql` with `$params` bound — every value that touches SQL goes
     * through here as a bound parameter, never interpolated.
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
     * `ext-pdo_sqlite` is loaded, creates the database directory if missing (mirroring
     * {@see FileRepository}'s first-save behavior), opens the file in exception mode, and creates
     * the entity's table via `CREATE TABLE IF NOT EXISTS`.
     */
    private function pdo(): \PDO
    {
        if ($this->pdo instanceof \PDO) {
            return $this->pdo;
        }

        $pdo = $this->connect(readOnly: false);
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS \"{$this->table}\" ("
            . 'seq INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'id TEXT NOT NULL UNIQUE, '
            . 'doc TEXT NOT NULL)',
        );

        return $this->pdo = $pdo;
    }

    private function connect(bool $readOnly): \PDO
    {
        if (!\extension_loaded('pdo_sqlite')) {
            throw new \RuntimeException(
                "SqliteRepository needs the PHP extension 'pdo_sqlite', which is not loaded." . PHP_EOL
                . 'Why it matters: this backend stores entities in a SQLite database file, and PHP talks to SQLite only through ext-pdo_sqlite.' . PHP_EOL
                . 'Fixes:' . PHP_EOL
                . '  1. Install/enable the extension (Debian/Ubuntu: apt install php-sqlite3; Fedora: dnf install php-pdo; then restart PHP).' . PHP_EOL
                . '  2. Or switch to FileRepository — the same six-method contract over a JSON file, no extension needed.',
            );
        }

        if (!$readOnly) {
            $this->ensureDirectory();
        }

        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        if ($readOnly) {
            $options += \PHP_VERSION_ID >= 80400
                ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY]
                : [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY];
        }

        try {
            $pdo = new \PDO('sqlite:' . $this->dbPath, null, null, $options);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                "Unable to open SQLite database: {$this->dbPath} ({$e->getMessage()})" . PHP_EOL
                . 'Why it matters: every read and write goes through this one file; until it opens, nothing can be stored or found.' . PHP_EOL
                . 'Fixes: make the file and its directory readable and writable by this process, or point SqliteRepository at a path it may create.',
                0,
                $e,
            );
        }

        // Wait for a concurrent writer's lock instead of failing instantly with SQLITE_BUSY.
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    private function ensureDirectory(): void
    {
        $dir = \dirname($this->dbPath);
        // The failure is handled right below, with a message naming the
        // directory and what to do about it; PHP's own warning adds nothing
        // and reaches a log the caller may never read.
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(
                "Unable to create database directory: {$dir}" . PHP_EOL
                . 'Why it matters: SQLite keeps the whole database in one file, and that file cannot exist until its directory does.' . PHP_EOL
                . "Fixes: create the directory yourself (mkdir -p {$dir}), fix the permissions that stopped PHP from creating it, or point SqliteRepository at a writable path.",
            );
        }
    }
}
