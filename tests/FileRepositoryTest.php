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

use Milpa\Data\FileRepository;
use Milpa\Data\RepositoryInterface;
use Milpa\Data\Tests\Fixtures\TestEntity;

final class FileRepositoryTest extends RepositoryContractTestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/milpa-data-repo-' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @unlink($this->path . '.worker.php');
        @unlink($this->path . '.go');
        @unlink($this->path . '.go.a.ready');
        @unlink($this->path . '.go.b.ready');
    }

    protected function createRepository(): RepositoryInterface
    {
        return new FileRepository($this->path, TestEntity::class);
    }

    public function testAFreshFileRepositoryOverTheSameFileRereadsIdentically(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);
        $id = $repo->save(new TestEntity(null, 'A', 'draft'));

        $fresh = new FileRepository($this->path, TestEntity::class);

        $this->assertEquals($repo->find($id), $fresh->find($id));
        $this->assertEquals($repo->all(), $fresh->all());
        $this->assertSame(2, $fresh->nextId(), 'nextId must continue from what is persisted, not reset');
    }

    public function testAMissingFileStartsEmpty(): void
    {
        $this->assertFalse(is_file($this->path));

        $repo = new FileRepository($this->path, TestEntity::class);

        $this->assertSame([], $repo->all());
        $this->assertSame(1, $repo->nextId());
    }

    public function testAnEmptyFileStartsEmpty(): void
    {
        file_put_contents($this->path, '');

        $repo = new FileRepository($this->path, TestEntity::class);

        $this->assertSame([], $repo->all());
    }

    public function testSaveCreatesTheParentDirectoryWhenMissing(): void
    {
        $nestedPath = sys_get_temp_dir() . '/milpa-data-repo-nested-' . uniqid('', true) . '/entities.json';
        $repo = new FileRepository($nestedPath, TestEntity::class);

        $repo->save(new TestEntity(null, 'A', 'draft'));

        $this->assertFileExists($nestedPath);

        @unlink($nestedPath);
        @rmdir(\dirname($nestedPath));
    }

    public function testConcurrentWritersFromSeparateProcessesLoseNoRows(): void
    {
        $perWorker = 50;
        $workerScript = $this->path . '.worker.php';
        $goFile = $this->path . '.go';
        $autoload = __DIR__ . '/../vendor/autoload.php';

        // Each worker signals readiness, then blocks until the go-file drops — so both save loops
        // start together (already booted), and genuinely interleave instead of running back to back.
        file_put_contents($workerScript, <<<'PHP'
            <?php

            declare(strict_types=1);

            require $argv[1];

            use Milpa\Data\FileRepository;
            use Milpa\Data\Tests\Fixtures\TestEntity;

            [, , $file, $goFile, $label, $count] = $argv;

            touch("{$goFile}.{$label}.ready");
            while (!is_file($goFile)) {
                usleep(100);
            }

            $repo = new FileRepository($file, TestEntity::class);
            for ($i = 0; $i < (int) $count; ++$i) {
                $repo->save(new TestEntity(null, $label . '-' . $i, 'draft'));
            }
            PHP);

        $processes = [];
        foreach (['a', 'b'] as $label) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $workerScript, $autoload, $this->path, $goFile, $label, (string) $perWorker],
                [2 => ['pipe', 'w']],
                $pipes,
            );
            $this->assertIsResource($process, "worker {$label} failed to start");
            $processes[$label] = [$process, $pipes[2]];
        }

        $deadline = microtime(true) + 10.0;
        while (!is_file("{$goFile}.a.ready") || !is_file("{$goFile}.b.ready")) {
            if (microtime(true) > $deadline) {
                $this->fail('workers never became ready');
            }
            usleep(100);
        }
        touch($goFile); // the barrier drops: both workers start writing at once

        foreach ($processes as $label => [$process, $errPipe]) {
            $errors = (string) stream_get_contents($errPipe);
            fclose($errPipe);
            $this->assertSame(0, proc_close($process), "worker {$label} failed: {$errors}");
        }

        $all = (new FileRepository($this->path, TestEntity::class))->all();

        $this->assertCount(2 * $perWorker, $all, 'a concurrent writer lost rows the other one wrote');

        $ids = array_map(static fn (TestEntity $e): int|string|null => $e->id(), $all);
        $this->assertSame(range(1, 2 * $perWorker), $ids, 'ids must be assigned without collision across processes');
    }

    public function testAFailingJsonEncodeLeavesTheExistingCollectionByteIntact(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(null, 'A', 'draft'));
        $repo->save(new TestEntity(null, 'B', 'published'));

        $before = (string) file_get_contents($this->path);

        try {
            $repo->save(new TestEntity(null, "\xB1\x31", 'draft')); // malformed UTF-8: json_encode throws
            $this->fail('saving an entity whose toArray() holds malformed UTF-8 must throw a JsonException');
        } catch (\JsonException) {
            // expected — encoding must fail before a single byte of the file is touched
        }

        $this->assertSame(
            $before,
            (string) file_get_contents($this->path),
            'an encode failure must leave the collection file byte-untouched',
        );

        $all = (new FileRepository($this->path, TestEntity::class))->all();
        $this->assertCount(2, $all, 'both pre-existing rows must survive the failed save');
    }

    public function testFileContentIsPrettyPrintedJsonKeyedById(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);
        $id = $repo->save(new TestEntity(null, 'A', 'draft'));

        $raw = (string) file_get_contents($this->path);
        $decoded = json_decode($raw, true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey($id, $decoded);
        $this->assertStringContainsString("\n", $raw, 'expected pretty-printed (multi-line) JSON');
    }

    public function testNoOpTransitionsNeverRewriteTheFileOrTouchMtime(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'A', 'draft'));
        $repo->save(new TestEntity(2, 'B', 'published'));

        $staleTime = time() - 60;
        touch($this->path, $staleTime);
        clearstatcache(true, $this->path);
        $beforeMtime = filemtime($this->path);
        $beforeHash = hash_file('sha256', $this->path);

        $this->assertNull($repo->transition(1, static fn (?TestEntity $e): ?TestEntity => null));
        $this->assertNull($repo->transition('missing', static fn (?TestEntity $e): ?TestEntity => null));
        $this->assertSame([], $repo->transitionAll(static fn (TestEntity $e): ?TestEntity => null));

        clearstatcache(true, $this->path);
        $this->assertSame($beforeMtime, filemtime($this->path), 'no-op transitions must not rewrite the file');
        $this->assertSame($beforeHash, hash_file('sha256', $this->path));
    }

    public function testTransitionAllOnMissingFileCreatesNoFile(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);

        $this->assertSame([], $repo->transitionAll(static fn (TestEntity $e): TestEntity => $e));
        $this->assertFileDoesNotExist($this->path);
    }

    public function testFailingJsonEncodeDuringTransitionsLeavesFileByteIntact(): void
    {
        $repo = new FileRepository($this->path, TestEntity::class);
        $repo->save(new TestEntity(1, 'A', 'draft'));
        $repo->save(new TestEntity(2, 'B', 'draft'));
        $before = (string) file_get_contents($this->path);

        try {
            $repo->transition(1, static fn (?TestEntity $e): TestEntity => new TestEntity(1, "\xB1\x31", 'published'));
            $this->fail('Expected JsonException on malformed UTF-8 in transition().');
        } catch (\JsonException) {
            // expected
        }
        $this->assertSame($before, (string) file_get_contents($this->path));

        try {
            $repo->transitionAll(static fn (TestEntity $e): TestEntity => $e->id === 2
                ? new TestEntity(2, "\xB1\x31", 'published')
                : new TestEntity($e->id, 'Updated', 'published'));
            $this->fail('Expected JsonException on malformed UTF-8 in transitionAll().');
        } catch (\JsonException) {
            // expected
        }
        $this->assertSame($before, (string) file_get_contents($this->path));
    }

    public function testTransitionAllFailsClosedWhenAStoredRowHasNullId(): void
    {
        file_put_contents($this->path, json_encode([
            'bad' => ['id' => null, 'name' => 'Corrupt', 'status' => 'draft'],
        ], \JSON_THROW_ON_ERROR));

        $repo = new FileRepository($this->path, TestEntity::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("missing int|string 'id'");

        $repo->transitionAll(static fn (TestEntity $e): TestEntity => new TestEntity('bad', $e->name, 'published'));
    }

    public function testCorruptOrMalformedCollectionFilesFailClosedWithoutOverwritingOrNotifying(): void
    {
        $corruptPayloads = [
            'truncated json' => '{"1":{"id":1,"name":"truncated',
            'single NUL byte' => "\x00",
            'single VT byte' => "\x0B",
            'nested empty list' => '[[]]',
            'row missing id' => '{"1":{}}',
            'row id disagrees with map key' => '{"1":{"id":2,"name":"Tampered","status":"draft"}}',
        ];

        $events = [];
        $observer = new class ($events) implements \Milpa\Data\WriteObserverInterface {
            /** @param list<\Milpa\Data\WriteEvent<\Milpa\Data\EntityInterface>> $events */
            public function __construct(private array &$events)
            {
            }

            public function onWrite(\Milpa\Data\WriteEvent $event): void
            {
                $this->events[] = $event;
            }
        };

        $repo = new \Milpa\Data\ObservingRepository(
            new FileRepository($this->path, TestEntity::class),
            TestEntity::class,
            $observer,
        );

        foreach ($corruptPayloads as $label => $corrupt) {
            file_put_contents($this->path, $corrupt);
            $called = false;

            $operations = [
                'transition target 1' => static function () use ($repo, &$called): void {
                    $repo->transition(1, static function (?TestEntity $e) use (&$called): TestEntity {
                        $called = true;

                        return new TestEntity(1, 'Overwrite', 'live');
                    });
                },
                'transition unrelated id 3' => static function () use ($repo, &$called): void {
                    $repo->transition(3, static function (?TestEntity $e) use (&$called): TestEntity {
                        $called = true;

                        return new TestEntity(3, 'InsertIntoCorrupt', 'live');
                    });
                },
                'transitionAll' => static function () use ($repo, &$called): void {
                    $repo->transitionAll(static function (TestEntity $e) use (&$called): TestEntity {
                        $called = true;

                        return $e;
                    });
                },
                'find' => static function () use ($repo): void {
                    $repo->find(1);
                },
                'all' => static function () use ($repo): void {
                    $repo->all();
                },
            ];

            foreach ($operations as $opName => $operation) {
                try {
                    $operation();
                    $this->fail("Expected RuntimeException on {$label} during {$opName}.");
                } catch (\RuntimeException) {
                    // fail-closed rejection expected
                }
            }

            $this->assertFalse($called, "callback must never run against {$label}");
            $this->assertSame($corrupt, (string) file_get_contents($this->path), "{$label} must stay byte-untouched");
        }

        $this->assertSame([], $events);

        // Positive control: prove the same spy flips to true on valid data and preserves 0 / '01' / '1'.
        file_put_contents($this->path, '');
        $repo->save(new TestEntity(0, 'Zero', 'draft'));
        $repo->save(new TestEntity('01', 'LeadingZero', 'draft'));
        $repo->save(new TestEntity('1', 'NumericString', 'draft'));
        $called = false;
        $updated = $repo->transition(0, static function (?TestEntity $e) use (&$called): ?TestEntity {
            $called = true;

            return $e === null ? null : new TestEntity($e->id, 'ZeroUpdated', 'published');
        });
        $this->assertTrue($called, 'positive control: callback spy must trigger on valid collection');
        $this->assertSame('ZeroUpdated', $updated?->name);
        $this->assertSame('LeadingZero', $repo->find('01')?->name);
        $this->assertSame('NumericString', $repo->find('1')?->name);
    }

    public function testShortWriteUnderFileSizeLimitThrowsRestoresOriginalAndEmitsZeroEvents(): void
    {
        if (
            !\function_exists('posix_getrlimit')
            || !\function_exists('posix_setrlimit')
            || !\defined('POSIX_RLIMIT_FSIZE')
            || !\defined('POSIX_RLIMIT_INFINITY')
            || !\function_exists('pcntl_signal')
            || !\function_exists('pcntl_signal_get_handler')
            || !\defined('SIGXFSZ')
        ) {
            $this->markTestSkipped('RLIMIT_FSIZE test requires ext-posix and ext-pcntl.');
        }

        $limits = posix_getrlimit();
        $soft = $limits['soft filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $limits['soft filesize'];
        $hard = $limits['hard filesize'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $limits['hard filesize'];
        $prevSignal = pcntl_signal_get_handler(SIGXFSZ);

        $cases = [
            'small original (<=512B), standard warnings' => ['Original', false],
            'small original (<=512B), throwing error handler' => ['Original', true],
            'large original (>512B), standard warnings' => [str_repeat('A', 870), false],
            'large original (>512B), throwing error handler' => [str_repeat('A', 870), true],
        ];

        foreach ($cases as $label => [$seedName, $throwOnWarning]) {
            @unlink($this->path);
            $plainRepo = new FileRepository($this->path, TestEntity::class);
            $plainRepo->save(new TestEntity(1, $seedName, 'draft'));
            $originalBytes = (string) file_get_contents($this->path);

            if (str_contains($label, 'large')) {
                $this->assertGreaterThan(900, \strlen($originalBytes), 'large case must exceed 512B RLIMIT_FSIZE');
            }

            $events = 0;
            $observer = new class ($events) implements \Milpa\Data\WriteObserverInterface {
                public function __construct(private int &$events)
                {
                }

                public function onWrite(\Milpa\Data\WriteEvent $event): void
                {
                    ++$this->events;
                }
            };
            $repo = new \Milpa\Data\ObservingRepository($plainRepo, TestEntity::class, $observer);

            pcntl_signal(SIGXFSZ, SIG_IGN);
            $handlerInstalled = false;
            if ($throwOnWarning) {
                set_error_handler(static function (int $severity, string $message, string $errFile, int $line): never {
                    throw new \ErrorException($message, 0, $severity, $errFile, $line);
                });
                $handlerInstalled = true;
            }
            $this->assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 512, $hard));

            $caught = null;
            try {
                $repo->transition(1, static fn (?TestEntity $e): TestEntity => new TestEntity(1, str_repeat('X', 8192), 'published'));
            } catch (\RuntimeException $error) {
                $caught = $error;
            } finally {
                posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft, $hard);
                if ($handlerInstalled) {
                    restore_error_handler();
                }
                pcntl_signal(SIGXFSZ, $prevSignal);
            }

            $this->assertInstanceOf(\RuntimeException::class, $caught, "{$label}: short write under 512B RLIMIT_FSIZE must throw RuntimeException");
            $this->assertStringContainsString('Unable to write complete data file', $caught->getMessage());
            $this->assertSame(0, $events, "{$label}: failed short write must emit zero WriteEvents");
            $this->assertSame($originalBytes, (string) file_get_contents($this->path), "{$label}: original bytes must be preserved intact");
            $this->assertSame($seedName, (new FileRepository($this->path, TestEntity::class))->find(1)?->name);
        }
    }

    public function testEightConcurrentProcessesRacingTransitionProduceExactlyOneWinnerAcrossThreeRaces(): void
    {
        $workDir = sys_get_temp_dir() . '/milpa-data-file-race-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0o700, true);
        $autoload = __DIR__ . '/../vendor/autoload.php';
        $workerScript = $workDir . '/worker.php';

        file_put_contents($workerScript, <<<'PHP'
            <?php

            declare(strict_types=1);

            require $argv[1];

            use Milpa\Data\FileRepository;
            use Milpa\Data\Tests\Fixtures\TestEntity;

            [, , $file, $goFile, $workerId, $entityId, $mode] = $argv;

            touch("{$goFile}.{$workerId}.ready");
            while (!is_file($goFile)) {
                usleep(100);
            }

            $repo = new FileRepository($file, TestEntity::class);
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

        try {
            $repo = new FileRepository($this->path, TestEntity::class);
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
                        [PHP_BINARY, $workerScript, $autoload, $this->path, $goFile, (string) $w, $race['id'], $race['mode']],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                    );
                    $this->assertIsResource($proc, "worker {$w} failed to start");
                    $processes[$w] = [$proc, $pipes[1], $pipes[2]];
                }

                $deadline = microtime(true) + 10.0;
                for ($w = 0; $w < 8; ++$w) {
                    while (!is_file("{$goFile}.{$w}.ready")) {
                        if (microtime(true) > $deadline) {
                            $this->fail("worker {$w} never became ready for race {$raceIndex}");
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
                    $this->assertSame(0, $code, "race {$raceIndex} worker {$w} exited {$code}: {$stderr}");
                    $this->assertSame('', $stderr, "race {$raceIndex} worker {$w} emitted stderr: {$stderr}");

                    $payload = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
                    $this->assertIsArray($payload);
                    $won = (int) $payload['won'];
                    $wins[] = $won;
                    if ($won === 1) {
                        $winnerWorker = (string) $payload['worker'];
                    }
                }

                rsort($wins);
                $this->assertSame([1, 0, 0, 0, 0, 0, 0, 0], $wins, "race {$raceIndex} must have exactly one winner");
                $this->assertNotNull($winnerWorker);

                $persisted = (new FileRepository($this->path, TestEntity::class))->find($race['id']);
                $this->assertNotNull($persisted);
                $this->assertSame('claimed', $persisted->status);
                $this->assertSame('winner-' . $winnerWorker, $persisted->name);
            }
        } finally {
            foreach (glob($workDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($workDir);
        }
    }
}
