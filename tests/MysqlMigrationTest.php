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
use PHPUnit\Framework\TestCase;

final class MysqlMigrationTest extends TestCase
{
    public function testAFileCanBePreviewedAndCopiedToMysqlAndBack(): void
    {
        $dsn = getenv('MILPA_DATA_MYSQL_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set MILPA_DATA_MYSQL_DSN to run the live migration round trip.');
        }
        $user = getenv('MILPA_DATA_MYSQL_USER') ?: null;
        $password = getenv('MILPA_DATA_MYSQL_PASSWORD') ?: null;
        $pdo = new \PDO($dsn, $user, $password);
        $table = 'test_entity_' . hash('crc32b', TestEntity::class);
        $tables = static function () use ($pdo): array {
            $query = $pdo->query('SHOW TABLES');
            self::assertNotFalse($query);

            return $query->fetchAll(\PDO::FETCH_COLUMN);
        };
        self::assertNotContains($table, $tables(), 'This test requires an unused fixture table.');
        $sql = ['driver' => 'mysql', 'dsn' => $dsn, 'user' => $user, 'password' => $password];
        $path = sys_get_temp_dir() . '/migration-' . bin2hex(random_bytes(8));
        $file = ['driver' => 'file', 'path' => $path];
        $copy = ['driver' => 'file', 'path' => $path . '.copy'];
        try {
            $source = RepositoryFactory::fromConfig($file, TestEntity::class);
            $source->save(new TestEntity('003', 'first', 'draft'));
            $source->save(new TestEntity(9, 'second', 'ready'));

            $plan = RepositoryMigrator::fromConfigs($file, $sql, TestEntity::class, dryRun: true);
            self::assertSame(['003', 9], $plan->copiedIds);
            self::assertNotContains($table, $tables());
            $report = RepositoryMigrator::fromConfigs($file, $sql, TestEntity::class);
            self::assertSame($plan->copiedIds, $report->copiedIds);
            self::assertContains($table, $tables());
            $again = RepositoryMigrator::fromConfigs($file, $sql, TestEntity::class, dryRun: true);
            self::assertSame($report->copiedIds, $again->skippedIds);

            $live = RepositoryFactory::fromConfig($sql, TestEntity::class);
            self::assertEquals($source->all(), $live->all());
            self::assertSame(2, RepositoryMigrator::migrate($live, $source, dryRun: true)->skipped);
            self::assertSame(['003', 9], RepositoryMigrator::fromConfigs($sql, $copy, TestEntity::class)->copiedIds);
            self::assertEquals($source->all(), RepositoryFactory::fromConfig($copy, TestEntity::class)->all());
        } finally {
            @unlink($path);
            @unlink($path . '.copy');
            $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }
}
