<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/data
 */

declare(strict_types=1);

namespace Milpa\Data\Tests;

use Milpa\Data\RepositoryInterface;
use Milpa\Data\SqliteRepository;
use Milpa\Data\Tests\Fixtures\Alt\TestEntity as AltTestEntity;
use Milpa\Data\Tests\Fixtures\TestEntity;

final class SqliteRepositoryTest extends RepositoryContractTestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/milpa-data-sqlite-' . uniqid('', true) . '.db';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    protected function createRepository(): RepositoryInterface
    {
        return new SqliteRepository($this->path, TestEntity::class);
    }

    public function testAFreshSqliteRepositoryOverTheSameDatabaseRereadsIdentically(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $id = $repo->save(new TestEntity(null, 'A', 'draft'));

        $fresh = new SqliteRepository($this->path, TestEntity::class);

        $this->assertEquals($repo->find($id), $fresh->find($id));
        $this->assertEquals($repo->all(), $fresh->all());
        $this->assertSame(2, $fresh->nextId(), 'nextId must continue from what is persisted, not reset');
    }

    public function testAMissingDatabaseFileStartsEmpty(): void
    {
        $this->assertFalse(is_file($this->path));

        $repo = new SqliteRepository($this->path, TestEntity::class);

        $this->assertSame([], $repo->all());
        $this->assertSame(1, $repo->nextId());
    }

    public function testSaveCreatesTheParentDirectoryWhenMissing(): void
    {
        $nestedPath = sys_get_temp_dir() . '/milpa-data-sqlite-nested-' . uniqid('', true) . '/entities.db';
        $repo = new SqliteRepository($nestedPath, TestEntity::class);

        $repo->save(new TestEntity(null, 'A', 'draft'));

        $this->assertFileExists($nestedPath);

        @unlink($nestedPath);
        @rmdir(\dirname($nestedPath));
    }

    public function testTheTableIsAutoCreatedUnderTheDocumentedDerivationRule(): void
    {
        (new SqliteRepository($this->path, TestEntity::class))->save(new TestEntity(null, 'A', 'draft'));

        $expected = 'test_entity_' . hash('crc32b', TestEntity::class);

        $this->assertSame([$expected], $this->tableNames(), 'expected snake_case short name + crc32-of-FQCN suffix');
    }

    public function testTwoEntityClassesWithTheSameShortNameShareOneDatabaseWithoutContamination(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $altRepo = new SqliteRepository($this->path, AltTestEntity::class);

        $repo->save(new TestEntity(null, 'Original', 'draft'));
        $altRepo->save(new AltTestEntity(null, 'Alt one', 'published'));
        $altRepo->save(new AltTestEntity(null, 'Alt two', 'published'));

        $this->assertCount(1, $repo->all(), 'rows saved through the other entity class must not appear here');
        $this->assertCount(2, $altRepo->all());
        $this->assertSame('Original', $repo->find(1)?->name);
        $this->assertNull($repo->find(2), 'the alt class saved id 2 — it must be invisible to this repository');
        $this->assertCount(
            2,
            $this->tableNames(),
            'same short class name, different namespaces: the crc32 suffix must yield two distinct tables',
        );
    }

    public function testStringIdsRoundTripThroughTextStorage(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity('custom-id', 'Fixed', 'draft'));
        $autoId = $repo->save(new TestEntity(null, 'Auto', 'draft'));

        $fresh = new SqliteRepository($this->path, TestEntity::class);

        $this->assertSame('custom-id', $fresh->find('custom-id')?->id(), 'a string id must come back as the same string');
        $this->assertSame(1, $fresh->find($autoId)?->id(), 'an integer id must come back as an int, not the TEXT the column stores');
        $this->assertSame(2, $fresh->nextId(), 'nextId must see the integer id through its TEXT storage');
    }

    public function testAFailingJsonEncodeLeavesExistingRowsIntact(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(null, 'A', 'draft'));
        $repo->save(new TestEntity(null, 'B', 'published'));

        try {
            $repo->save(new TestEntity(null, "\xB1\x31", 'draft')); // malformed UTF-8: json_encode throws
            $this->fail('saving an entity whose toArray() holds malformed UTF-8 must throw a JsonException');
        } catch (\JsonException) {
            // expected — encoding must fail before any row is written
        }

        $all = (new SqliteRepository($this->path, TestEntity::class))->all();
        $this->assertCount(2, $all, 'both pre-existing rows must survive the failed save');
        $this->assertSame(['A', 'B'], array_map(static fn (TestEntity $e): string => $e->name, $all));
        $this->assertSame(3, (new SqliteRepository($this->path, TestEntity::class))->nextId(), 'the failed save must not have consumed an id');
    }

    /**
     * The user tables currently in the database file, by name.
     *
     * @return list<string>
     */
    private function tableNames(): array
    {
        $pdo = new \PDO('sqlite:' . $this->path);
        $statement = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        $this->assertNotFalse($statement);

        /** @var list<string> */
        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    // ---- what a broken file or a corrupt row does ------------------------------

    public function testARowThatIsNotAJsonObjectIsReportedWithTheTableAndThePath(): void
    {
        // Someone else's process, a partial write, a hand-edited row: the
        // repository has to say which table and which file, or the reader is
        // left guessing across every database on the machine.
        $repository = new SqliteRepository($this->path, TestEntity::class);
        $repository->save(new TestEntity(1, 'uno', 'activo'));

        $pdo = new \PDO('sqlite:' . $this->path);
        $pdo->exec("UPDATE " . $this->tableNames()[0] . " SET doc = '\"no soy un objeto\"'");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupt document in SQLite table');

        $repository->find(1);
    }

    public function testADatabaseDirectoryThatCannotBeCreatedIsNamed(): void
    {
        // The parent of the requested directory is a FILE, so no mkdir can
        // succeed. Naming the directory is what turns this into a fixable
        // message instead of a permissions mystery.
        $archivo = sys_get_temp_dir() . '/milpa-data-no-es-dir-' . uniqid('', true);
        file_put_contents($archivo, 'soy un archivo, no un directorio');

        try {
            $repository = new SqliteRepository($archivo . '/sub/base.db', TestEntity::class);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unable to create database directory');

            $repository->find(1);
        } finally {
            @unlink($archivo);
        }
    }

    public function testADatabaseFileThatCannotBeOpenedCarriesTheDriversReason(): void
    {
        // The path is a directory: SQLite cannot open it, and the message has
        // to carry the driver's own words or there is nothing to act on.
        $dir = sys_get_temp_dir() . '/milpa-data-dir-' . uniqid('', true);
        mkdir($dir, 0o775, true);

        try {
            $repository = new SqliteRepository($dir, TestEntity::class);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unable to open SQLite database');

            $repository->find(1);
        } finally {
            @rmdir($dir);
        }
    }

    /**
     * The page never DECODES past its bounds, proved by making a row beyond it unreadable.
     *
     * Binary, not a threshold: row 5 000's document is replaced with text that is not JSON, and
     * `decode()` throws on anything that reaches it. The page answers; `all()`, which decodes everything,
     * blows up on the very same store.
     *
     * What it does NOT prove is that the rows never left the engine — a backend that fetched all ten
     * thousand strings and sliced twenty in PHP passes this too. That was measured, not assumed: mutating
     * the backend to do exactly that left this test green. The fetch bound is
     * {@see self::testAPageDoesNotCarryTheRowsBeyondItIntoMemory()}, and the two together are the claim.
     */
    public function testAPageNeverDecodesBeyondItsBounds(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        for ($i = 1; $i <= 10000; ++$i) {
            $repo->save(new TestEntity($i, 'row-' . $i, 'draft'));
        }

        $pdo = new \PDO('sqlite:' . $this->path);
        $table = (string) $pdo->query("SELECT name FROM sqlite_master WHERE type='table' LIMIT 1")->fetchColumn();
        $poisoned = $pdo->prepare("UPDATE \"{$table}\" SET doc = :doc WHERE id = :id");
        $poisoned->execute([':doc' => 'this is not json', ':id' => '5000']);

        $page = $repo->page([], 20);

        self::assertCount(20, $page);
        self::assertSame('row-1', $page[0]->name);
        self::assertSame('row-20', $page[19]->name);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Corrupt document/');
        $repo->all();
    }

    /** The same proof for an OFFSET: a page that starts after the poison still steps over it. */
    public function testAnOffsetPageAlsoStopsAtItsBounds(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        for ($i = 1; $i <= 200; ++$i) {
            $repo->save(new TestEntity($i, 'row-' . $i, 'draft'));
        }

        $pdo = new \PDO('sqlite:' . $this->path);
        $table = (string) $pdo->query("SELECT name FROM sqlite_master WHERE type='table' LIMIT 1")->fetchColumn();
        $pdo->prepare("UPDATE \"{$table}\" SET doc = :doc WHERE id = :id")
            ->execute([':doc' => 'not json either', ':id' => '150']);

        $page = $repo->page([], 5, 100);

        self::assertSame('row-101', $page[0]->name);
        self::assertCount(5, $page);
    }

    /**
     * The rows past the page never come back from the engine — measured in BYTES, because that is what
     * fetching them costs.
     *
     * Ten thousand documents of about 2 KB each: fetching them all is tens of megabytes of PHP strings
     * before a single entity exists. If `LIMIT` reaches SQLite, a twenty-row page costs a rounding error
     * of that. The assertion is an order of magnitude, not a tight number, so it measures the DIFFERENCE
     * in kind and not the allocator's mood.
     *
     * This is the test that fails when the pushdown is removed — verified by removing it.
     */
    public function testAPageDoesNotCarryTheRowsBeyondItIntoMemory(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $padding = str_repeat('x', 2048);
        for ($i = 1; $i <= 10000; ++$i) {
            $repo->save(new TestEntity($i, 'row-' . $i . '-' . $padding, 'draft'));
        }

        // PEAK, reset per measurement — not current usage. A backend that fetched everything and sliced
        // in PHP frees the intermediate array before returning, so `memory_get_usage()` afterwards looks
        // identical to a real pushdown. Measured: with current usage this test stayed green against a
        // deliberately unbounded backend, which made it decoration. The peak is what fetching costs.
        gc_collect_cycles();
        memory_reset_peak_usage();
        $page = $repo->page([], 20);
        $pageCost = memory_get_peak_usage() - memory_get_usage();
        self::assertCount(20, $page);
        unset($page);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $everything = $repo->all();
        $allCost = memory_get_peak_usage() - memory_get_usage();
        self::assertCount(10000, $everything);
        unset($everything);

        self::assertGreaterThan(
            $pageCost * 10,
            $allCost,
            sprintf('a 20-row page cost %d bytes and the whole table cost %d — the LIMIT is not reaching the engine', $pageCost, $allCost),
        );
    }

    public function testNoOpTransitionsNeverTouchDatabaseMtimeOrHash(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'A', 'draft'));
        $repo->save(new TestEntity(2, 'B', 'published'));

        $staleTime = time() - 60;
        touch($this->path, $staleTime);
        clearstatcache(true, $this->path);
        $beforeMtime = filemtime($this->path);
        $beforeHash = hash_file('sha256', $this->path);

        self::assertNull($repo->transition(1, static fn (?TestEntity $e): ?TestEntity => null));
        self::assertNull($repo->transition('missing', static fn (?TestEntity $e): ?TestEntity => null));
        self::assertSame([], $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => null));

        clearstatcache(true, $this->path);
        self::assertSame($beforeMtime, filemtime($this->path), 'no-op transitions must not modify the SQLite file');
        self::assertSame($beforeHash, hash_file('sha256', $this->path));
    }

    public function testFailingJsonEncodeDuringTransitionsRollsBackCleanly(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'A', 'draft'));
        $repo->save(new TestEntity(2, 'B', 'draft'));

        try {
            $repo->transition(1, static fn (?TestEntity $e): TestEntity => new TestEntity(1, "\xB1\x31", 'published'));
            self::fail('Expected JsonException on malformed UTF-8 in transition().');
        } catch (\JsonException) {
            // expected
        }

        try {
            $repo->transitionAll(static fn (TestEntity $e): TestEntity => $e->id === 2
                ? new TestEntity(2, "\xB1\x31", 'published')
                : new TestEntity($e->id, 'Updated', 'published'));
            self::fail('Expected JsonException on malformed UTF-8 in transitionAll().');
        } catch (\JsonException) {
            // expected
        }

        $all = (new SqliteRepository($this->path, TestEntity::class))->all();
        self::assertSame(['A', 'B'], array_map(static fn (TestEntity $e): string => $e->name, $all));
        self::assertSame(['draft', 'draft'], array_map(static fn (TestEntity $e): string => $e->status, $all));
    }

    public function testFailedSaveAndTransitionsAlwaysReleaseTransactionForSameAndSecondConnections(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'Initial', 'draft'));

        // Failure inside save() must roll back cleanly (regression for PHP 8.3 PDO::inTransaction()).
        try {
            $repo->save(new TestEntity(null, "\xB1\x31", 'draft'));
            self::fail('Expected JsonException from save().');
        } catch (\JsonException) {
            // expected
        }

        // Same instance AND a separate SQLite connection must both write cleanly right afterward.
        $second = new SqliteRepository($this->path, TestEntity::class);
        self::assertSame(2, $repo->save(new TestEntity(null, 'AfterSaveError', 'draft')));
        self::assertSame(3, $second->save(new TestEntity(null, 'SecondConn', 'draft')));

        // Failure inside transition() must release the RESERVED lock immediately.
        try {
            $repo->transition(1, static function (?TestEntity $e): ?TestEntity {
                throw new \RuntimeException('abort-tx');
            });
            self::fail('Expected RuntimeException from transition().');
        } catch (\RuntimeException) {
            // expected
        }

        self::assertSame('Published', $second->transition(1, static fn (?TestEntity $e): ?TestEntity => $e === null
            ? null
            : new TestEntity($e->id, 'Published', 'published'))?->name);
        self::assertSame('Published', $repo->find(1)?->name);

        // Failure mid-batch in transitionAll() must also release the lock for both connections.
        try {
            $repo->transitionAll(static function (TestEntity $e): TestEntity {
                if ($e->id === 2) {
                    throw new \RuntimeException('abort-batch');
                }

                return new TestEntity($e->id, $e->name, 'archived');
            });
            self::fail('Expected RuntimeException from transitionAll().');
        } catch (\RuntimeException) {
            // expected
        }

        self::assertSame(4, $second->save(new TestEntity(null, 'AfterBatchError', 'draft')));
        $foundOne = $repo->find(1);
        self::assertSame('published', $foundOne->status);
    }

    public function testTransitionAndTransitionAllRejectCorruptPhysicalKeyMismatch(): void
    {
        $repo = new SqliteRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'One', 'draft'));
        $repo->save(new TestEntity(2, 'Two', 'draft'));

        $pdo = new \PDO('sqlite:' . $this->path);
        $table = $this->tableNames()[0];
        $pdo->prepare("UPDATE \"{$table}\" SET doc = :doc WHERE id = :id")->execute([
            ':doc' => json_encode(['id' => 2, 'name' => 'Tampered', 'status' => 'draft'], \JSON_THROW_ON_ERROR),
            ':id' => '1',
        ]);

        $called = false;
        try {
            $repo->transition(1, static function (?TestEntity $e) use (&$called): ?TestEntity {
                $called = true;

                return $e;
            });
            self::fail('Expected RuntimeException on physical key mismatch in transition().');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Corrupt storage entry', $error->getMessage());
        }
        self::assertFalse($called);

        try {
            $repo->transitionAll(static function (TestEntity $e) use (&$called): TestEntity {
                $called = true;

                return new TestEntity($e->id, 'Overwritten', 'published');
            });
            self::fail('Expected RuntimeException on physical key mismatch in transitionAll().');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Corrupt storage entry', $error->getMessage());
        }
        self::assertFalse($called);
        self::assertSame('Two', $repo->find(2)?->name);
    }

    public function testEightConcurrentProcessesRacingTransitionProduceExactlyOneWinnerAcrossThreeRaces(): void
    {
        $workDir = sys_get_temp_dir() . '/milpa-data-sqlite-race-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0o700, true);
        $autoload = __DIR__ . '/../vendor/autoload.php';
        $workerScript = $workDir . '/worker.php';

        file_put_contents($workerScript, <<<'PHP'
            <?php

            declare(strict_types=1);

            require $argv[1];

            use Milpa\Data\SqliteRepository;
            use Milpa\Data\Tests\Fixtures\TestEntity;

            [, , $dbPath, $goFile, $workerId, $entityId, $mode] = $argv;

            touch("{$goFile}.{$workerId}.ready");
            while (!is_file($goFile)) {
                usleep(100);
            }

            $repo = new SqliteRepository($dbPath, TestEntity::class);
            $result = $repo->transition($entityId, static function (?TestEntity $current) use ($entityId, $workerId, $mode): ?TestEntity {
                if ($mode === 'insert') {
                    return $current === null ? new TestEntity($entityId, 'winner-' . $workerId, 'claimed') : null;
                }

                if ($current === null || $current->status !== 'open') {
                    return null;
                }

                return new TestEntity($current->id, 'winner-' . $workerId, 'claimed');
            });

            echo json_encode(['worker' => $workerId, 'won' => $result !== null ? 1 : 0], JSON_THROW_ON_ERROR);
            PHP);

        $childPhp = [PHP_BINARY];
        $probePipes = [];
        $probe = proc_open([PHP_BINARY, '-r', 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $probePipes);
        if (\is_resource($probe)) {
            fclose($probePipes[1]);
            fclose($probePipes[2]);
            if (proc_close($probe) !== 0) {
                $childPhp = [PHP_BINARY, '-d', 'extension=pdo_sqlite'];
            }
        }

        try {
            $repo = new SqliteRepository($this->path, TestEntity::class);
            $races = [
                ['id' => 'race-0', 'mode' => 'update'],
                ['id' => 'race-1', 'mode' => 'update'],
                ['id' => 'race-2', 'mode' => 'insert'],
            ];

            foreach ($races as $raceIndex => $race) {
                if ($race['mode'] === 'update') {
                    $repo->save(new TestEntity($race['id'], 'unclaimed', 'open'));
                }

                $goFile = $workDir . '/go-' . $raceIndex;
                $processes = [];
                for ($w = 0; $w < 8; ++$w) {
                    $pipes = [];
                    $proc = proc_open(
                        [...$childPhp, $workerScript, $autoload, $this->path, $goFile, (string) $w, $race['id'], $race['mode']],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                    );
                    self::assertIsResource($proc, "worker {$w} failed to start");
                    $processes[$w] = [$proc, $pipes[1], $pipes[2]];
                }

                $deadline = microtime(true) + 10.0;
                for ($w = 0; $w < 8; ++$w) {
                    while (!is_file("{$goFile}.{$w}.ready")) {
                        if (microtime(true) > $deadline) {
                            self::fail("worker {$w} never became ready for race {$raceIndex}");
                        }
                        usleep(100);
                    }
                }
                touch($goFile);

                $wins = [];
                $winnerWorker = null;
                foreach ($processes as $w => [$proc, $outPipe, $errPipe]) {
                    $stdout = (string) stream_get_contents($outPipe);
                    $stderr = (string) stream_get_contents($errPipe);
                    fclose($outPipe);
                    fclose($errPipe);
                    $code = proc_close($proc);
                    self::assertSame(0, $code, "race {$raceIndex} worker {$w} exited {$code}: {$stderr}");
                    self::assertSame('', $stderr, "race {$raceIndex} worker {$w} emitted stderr: {$stderr}");

                    $payload = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
                    self::assertIsArray($payload);
                    $won = (int) $payload['won'];
                    $wins[] = $won;
                    if ($won === 1) {
                        $winnerWorker = (string) $payload['worker'];
                    }
                }

                rsort($wins);
                self::assertSame([1, 0, 0, 0, 0, 0, 0, 0], $wins, "race {$raceIndex} must have exactly one winner");
                self::assertNotNull($winnerWorker);

                $persisted = (new SqliteRepository($this->path, TestEntity::class))->find($race['id']);
                self::assertNotNull($persisted);
                self::assertSame('claimed', $persisted->status);
                self::assertSame('winner-' . $winnerWorker, $persisted->name);
            }
        } finally {
            foreach (glob($workDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($workDir);
        }
    }
}
