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

use Milpa\Data\RepositoryFactory;
use Milpa\Data\RepositoryMigrator;
use Milpa\Data\Tests\Fixtures\TestEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfiguredMigrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/configured-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    public function testPreviewAndRetryAcrossFreshFileAndSqliteInstances(): void
    {
        $file = $this->seedFile();
        $db = ['driver' => 'sqlite', 'path' => $this->dir . '/articles.db'];
        $plan = RepositoryMigrator::fromConfigs($file, $db, TestEntity::class, dryRun: true);
        self::assertSame(['003', 9], $plan->copiedIds);
        self::assertFileDoesNotExist($db['path']);

        $first = RepositoryMigrator::fromConfigs($file, $db, TestEntity::class);
        self::assertSame($plan->copiedIds, $first->copiedIds);
        $again = RepositoryMigrator::fromConfigs($file, $db, TestEntity::class);
        self::assertSame(0, $again->copied);
        self::assertSame(['003', 9], $again->skippedIds);

        $hash = hash_file('sha256', $db['path']);
        RepositoryFactory::fromConfig($file, TestEntity::class)->save(new TestEntity(9, 'new', 'approved'));
        $replace = RepositoryMigrator::fromConfigs($file, $db, TestEntity::class, overwrite: true, dryRun: true);
        self::assertSame(['003', 9], $replace->overwrittenIds);
        self::assertSame($hash, hash_file('sha256', $db['path']));
        self::assertSame(2, RepositoryMigrator::fromConfigs($file, $db, TestEntity::class, overwrite: true)->overwritten);

        $other = ['driver' => 'file', 'path' => $this->dir . '/other.json'];
        self::assertSame(2, RepositoryMigrator::fromConfigs($db, $other, TestEntity::class, dryRun: true)->copied);
        self::assertFileDoesNotExist($other['path']);
        self::assertSame(2, RepositoryMigrator::fromConfigs($db, $other, TestEntity::class)->copied);
        self::assertEquals(
            RepositoryFactory::fromConfig($file, TestEntity::class)->all(),
            RepositoryFactory::fromConfig($other, TestEntity::class)->all(),
        );
    }

    public function testPreviewDoesNotCreateDirectoriesTablesOrSourceDatabases(): void
    {
        $file = $this->seedFile();
        $db = ['driver' => 'sqlite', 'path' => $this->dir . '/nested/app.sqlite'];
        self::assertSame(2, RepositoryMigrator::fromConfigs($file, $db, TestEntity::class, dryRun: true)->copied);
        self::assertSame(0, RepositoryMigrator::fromConfigs($db, $file, TestEntity::class, dryRun: true)->total());
        self::assertDirectoryDoesNotExist($this->dir . '/nested');

        $db['path'] = $this->dir . '/existing.db';
        $connection = new \PDO('sqlite:' . $db['path']);
        $connection->exec('CREATE TABLE unrelated (value TEXT)');
        $before = hash_file('sha256', $db['path']);
        self::assertSame(2, RepositoryMigrator::fromConfigs($file, $db, TestEntity::class, dryRun: true)->copied);
        self::assertSame($before, hash_file('sha256', $db['path']));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function aliases(): iterable
    {
        yield 'missing file' => ['file', 'items', './items'];
        yield 'missing SQLite' => ['sqlite', 'app.db', 'new/../app.db'];
        yield 'missing parent' => ['file', 'new/items', 'new/./items'];
        yield 'relative path' => ['sqlite', 'app.db', 'relative'];
        yield 'symlinked parent' => ['file', 'items', 'alias/items'];
        yield 'symlinked file' => ['sqlite', 'current', 'symbolic'];
        yield 'hard link' => ['file', 'current', 'hard'];
        yield 'dangling symlink' => ['file', 'future', 'dangling'];
    }

    #[DataProvider('aliases')]
    public function testTheSameStorageIsRefusedBeforeOpeningIt(string $driver, string $left, string $right): void
    {
        $file = $this->dir . '/current';
        touch($file);
        symlink($this->dir, $this->dir . '/alias');
        symlink($file, $this->dir . '/symbolic');
        symlink($this->dir . '/future', $this->dir . '/dangling');
        link($file, $this->dir . '/hard');
        $cwd = getcwd();
        self::assertIsString($cwd);
        chdir($this->dir);
        try {
            RepositoryMigrator::fromConfigs(
                ['driver' => $driver, 'path' => $this->dir . '/' . $left],
                ['driver' => $driver, 'path' => $right === 'relative' ? 'app.db' : $this->dir . '/' . $right],
                TestEntity::class,
            );
            self::fail('Aliased storage must be refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($right === 'dangling' ? 'dangling' : 'same storage', $e->getMessage());
            self::assertSame(0, filesize($file));
            self::assertDirectoryDoesNotExist('new');
        } finally {
            chdir($cwd);
        }
    }

    public function testJsonAndSqliteCannotShareOneFile(): void
    {
        $file = $this->seedFile();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('same storage');
        RepositoryMigrator::fromConfigs($file, ['driver' => 'sqlite', 'path' => $file['path']], TestEntity::class);
    }

    public function testMatchingMysqlLocationsAreRejectedBeforeConnecting(): void
    {
        $dsn = 'mysql:host=example.invalid;port=3306;dbname=app';
        foreach ([$dsn, 'mysql:dbname=app;host=EXAMPLE.INVALID;charset=utf8mb4;', 'mysql:dbname=app;host=example.invalid;port=3306'] as $other) {
            try {
                RepositoryMigrator::fromConfigs(
                    ['driver' => 'mysql', 'dsn' => $dsn],
                    ['driver' => 'mysql', 'dsn' => $other, 'user' => 'other'],
                    TestEntity::class,
                    dryRun: true,
                );
                self::fail('Equivalent MySQL destinations must be refused.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('same storage', $e->getMessage());
                self::assertStringNotContainsString('example.invalid', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function unsuitableStorage(): iterable
    {
        yield 'memory' => [['driver' => 'memory'], 'live repository instances'];
        yield 'temporary sqlite' => [['driver' => 'sqlite', 'path' => ':memory:'], 'live repository instances'];
        yield 'stream' => [['driver' => 'file', 'path' => 'php://memory'], 'local filesystem'];
        yield 'DSN' => [['driver' => 'mysql', 'dsn' => 'sqlite:app.db'], 'MySQL DSN'];
    }

    /** @param array<string, string> $bad */
    #[DataProvider('unsuitableStorage')]
    public function testBothConfigsMustDescribePersistentStorage(array $bad, string $expected): void
    {
        $file = $this->seedFile();
        foreach ([[$file, $bad], [$bad, $file]] as [$source, $target]) {
            try {
                RepositoryMigrator::fromConfigs($source, $target, TestEntity::class);
                self::fail('Unusable storage accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    /** @return array{driver: string, path: string} */
    private function seedFile(): array
    {
        $file = ['driver' => 'file', 'path' => $this->dir . '/articles.json'];
        $source = RepositoryFactory::fromConfig($file, TestEntity::class);
        $source->save(new TestEntity('003', 'first', 'draft'));
        $source->save(new TestEntity(9, 'second', 'draft'));

        return $file;
    }
}
