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

namespace Milpa\Data\Tests;

use Milpa\Data\MysqlRepository;
use Milpa\Data\Tests\Fixtures\Alt\TestEntity as AltTestEntity;
use Milpa\Data\Tests\Fixtures\TestEntity;
use PHPUnit\Framework\TestCase;

/**
 * Offline unit verification of {@see MysqlRepository}'s transactional `FOR UPDATE` locking,
 * commit/rollback lifecycle, no-op zero-write skip, and fail-closed validation — complementing
 * the live MySQL 8.0 contract tests in {@see MysqlRepositoryTest}.
 */
final class MysqlRepositoryAtomicUnitTest extends TestCase
{
    public function testTransitionLocksRowWithForUpdateAndCommitsOnlyWhenChanged(): void
    {
        [$repo, $pdo] = $this->createFakeBackedRepository([
            '1' => json_encode(['id' => 1, 'name' => 'Draft', 'status' => 'draft'], \JSON_THROW_ON_ERROR),
        ]);

        // No-op: SELECT ... FOR UPDATE runs, rolls back cleanly, zero INSERT/UPDATE.
        self::assertNull($repo->transition(1, static fn (?TestEntity $e): ?TestEntity => null));
        self::assertSame(1, $pdo->begins);
        self::assertSame(0, $pdo->commits);
        self::assertSame(1, $pdo->rollbacks);
        self::assertFalse($pdo->inTransaction());
        self::assertCount(1, $pdo->executedSql);
        self::assertStringContainsString('FOR UPDATE', $pdo->executedSql[0]);

        // Mutating transition: SELECT ... FOR UPDATE + INSERT ... ON DUPLICATE KEY UPDATE + commit.
        $updated = $repo->transition(1, static fn (?TestEntity $e): ?TestEntity => $e === null
            ? null
            : new TestEntity($e->id, 'Live', 'published'));

        self::assertNotNull($updated);
        self::assertSame('Live', $updated->name);
        self::assertSame(2, $pdo->begins);
        self::assertSame(1, $pdo->commits);
        self::assertSame(1, $pdo->rollbacks);
        self::assertFalse($pdo->inTransaction());
        self::assertStringContainsString('FOR UPDATE', $pdo->executedSql[1]);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $pdo->executedSql[2]);
        self::assertSame('Live', $repo->find(1)?->name);
    }

    public function testTransitionRollsBackAndWritesNothingOnExceptionOrInvalidEntity(): void
    {
        [$repo, $pdo] = $this->createFakeBackedRepository([
            '1' => json_encode(['id' => 1, 'name' => 'Original', 'status' => 'draft'], \JSON_THROW_ON_ERROR),
        ]);

        try {
            $repo->transition(1, static function (?TestEntity $e): ?TestEntity {
                throw new \RuntimeException('abort');
            });
            self::fail('Expected callback exception.');
        } catch (\RuntimeException) {
            // expected
        }

        try {
            $repo->transition(1, static fn (?TestEntity $e): TestEntity => new TestEntity(2, 'Wrong', 'live'));
            self::fail('Expected mismatched id exception.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        try {
            /** @phpstan-ignore-next-line intentional runtime contract violation test */
            $repo->transition(1, static fn (?TestEntity $e): AltTestEntity => new AltTestEntity(1, 'Wrong', 'live'));
            self::fail('Expected wrong class exception.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        self::assertSame(0, $pdo->commits);
        self::assertSame(3, $pdo->rollbacks);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, $pdo->writeCount);
        self::assertSame('Original', $repo->find(1)?->name);
    }

    public function testTransitionAllUsesOrderedForUpdateUpdatesChangedRowsOnlyAndRollsBackOnError(): void
    {
        [$repo, $pdo] = $this->createFakeBackedRepository([
            'z' => json_encode(['id' => 'z', 'name' => 'First', 'status' => 'draft'], \JSON_THROW_ON_ERROR),
            'a' => json_encode(['id' => 'a', 'name' => 'Second', 'status' => 'published'], \JSON_THROW_ON_ERROR),
            '3' => json_encode(['id' => 3, 'name' => 'Third', 'status' => 'draft'], \JSON_THROW_ON_ERROR),
        ]);

        // All null -> rollback with 0 UPDATE statements.
        self::assertSame([], $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => null));
        self::assertSame(0, $pdo->commits);
        self::assertSame(1, $pdo->rollbacks);
        self::assertSame(0, $pdo->writeCount);
        self::assertStringContainsString('ORDER BY seq FOR UPDATE', $pdo->executedSql[0]);

        // Mid-batch failure after row 1 -> rollback with 0 UPDATE statements.
        try {
            $repo->transitionAll(static function (TestEntity $e): ?TestEntity {
                if ($e->id === 3) {
                    throw new \RuntimeException('boom');
                }

                return new TestEntity($e->id, $e->name, 'published');
            });
            self::fail('Expected mid-batch exception.');
        } catch (\RuntimeException) {
            // expected
        }
        self::assertSame(0, $pdo->commits);
        self::assertSame(2, $pdo->rollbacks);
        self::assertSame(0, $pdo->writeCount);

        // Partial batch transition -> updates only changed rows ('z' and 3), preserves order.
        $changed = $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => $e->status === 'draft'
            ? new TestEntity($e->id, $e->name . '!', 'published')
            : null);

        self::assertSame(['z', 3], array_map(static fn (TestEntity $e): int|string|null => $e->id(), $changed));
        self::assertSame(1, $pdo->commits);
        self::assertSame(2, $pdo->writeCount);
        self::assertSame(['First!', 'Second', 'Third!'], array_map(static fn (TestEntity $e): string => $e->name, $repo->all()));
    }

    /**
     * @param array<string, string> $initialDocs
     *
     * @return array{MysqlRepository<TestEntity>, RecordingMysqlPdo}
     */
    private function createFakeBackedRepository(array $initialDocs): array
    {
        $repo = new MysqlRepository('mysql:host=127.0.0.1;port=1;dbname=offline_unit', TestEntity::class);
        $pdo = new RecordingMysqlPdo($initialDocs);
        $prop = new \ReflectionProperty(MysqlRepository::class, 'pdo');
        $prop->setValue($repo, $pdo);

        return [$repo, $pdo];
    }
}

/**
 * Minimal in-memory PDO double tailored to {@see MysqlRepository}'s exact prepared statements so
 * transaction boundaries and `FOR UPDATE` clauses can be verified deterministically without a live
 * MySQL daemon.
 *
 * @internal
 */
final class RecordingMysqlPdo extends \PDO
{
    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public int $writeCount = 0;

    /** @var list<string> */
    public array $executedSql = [];

    private bool $activeTransaction = false;

    /** @var array<string, string> */
    public array $rows;

    /** @var array<string, string> */
    private array $snapshot = [];

    /** @param array<string, string> $initialDocs */
    public function __construct(array $initialDocs)
    {
        $this->rows = $initialDocs;
    }

    public function beginTransaction(): bool
    {
        if ($this->activeTransaction) {
            throw new \PDOException('Transaction already active.');
        }

        $this->activeTransaction = true;
        $this->snapshot = $this->rows;
        ++$this->begins;

        return true;
    }

    public function commit(): bool
    {
        $this->activeTransaction = false;
        $this->snapshot = [];
        ++$this->commits;

        return true;
    }

    public function rollBack(): bool
    {
        $this->rows = $this->snapshot;
        $this->activeTransaction = false;
        $this->snapshot = [];
        ++$this->rollbacks;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->activeTransaction;
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        return new RecordingMysqlStatement($this, $query);
    }
}

/**
 * @internal
 */
final class RecordingMysqlStatement extends \PDOStatement
{
    /** @var list<string> */
    private array $columnResults = [];

    public function __construct(
        private RecordingMysqlPdo $pdo,
        private string $sql,
    ) {
    }

    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $params ??= [];
        $this->pdo->executedSql[] = $this->sql;
        $this->columnResults = [];

        if (str_starts_with($this->sql, 'SELECT doc FROM') && str_contains($this->sql, 'WHERE id = :id')) {
            $id = (string) ($params['id'] ?? '');
            if (isset($this->pdo->rows[$id])) {
                $this->columnResults = [$this->pdo->rows[$id]];
            }

            return true;
        }

        if (str_starts_with($this->sql, 'SELECT doc FROM') && str_contains($this->sql, 'ORDER BY seq')) {
            $this->columnResults = array_values($this->pdo->rows);

            return true;
        }

        if (str_starts_with($this->sql, 'INSERT INTO') && str_contains($this->sql, 'ON DUPLICATE KEY UPDATE')) {
            $this->pdo->rows[(string) $params['id']] = (string) $params['doc'];
            ++$this->pdo->writeCount;

            return true;
        }

        if (str_starts_with($this->sql, 'UPDATE ')) {
            $id = (string) $params['id'];
            if (isset($this->pdo->rows[$id])) {
                $this->pdo->rows[$id] = (string) $params['doc'];
            }
            ++$this->pdo->writeCount;

            return true;
        }

        throw new \RuntimeException('Unexpected SQL in RecordingMysqlStatement: ' . $this->sql);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->columnResults[0] ?? false;
    }

    /**
     * @param mixed ...$args
     *
     * @return list<string>
     */
    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->columnResults;
    }
}
