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

/** Copy entities between repositories without allocating new IDs or deleting source rows. */
final class RepositoryMigrator
{
    /**
     * Copy missing IDs in insertion order. Existing IDs stay untouched unless overwrite is enabled.
     * A preview makes no save calls. A real run commits one save at a time and can be rerun.
     *
     * @template T of EntityInterface
     *
     * @param RepositoryInterface<T> $source
     * @param RepositoryInterface<T> $target
     *
     * @throws \InvalidArgumentException for the same instance or a source row without an ID
     */
    public static function migrate(
        RepositoryInterface $source,
        RepositoryInterface $target,
        bool $overwrite = false,
        bool $dryRun = false,
    ): MigrationReport {
        if ($source === $target) {
            throw new \InvalidArgumentException('Migration requires two different repository instances.');
        }

        $rows = self::reader($source, $dryRun)->all();
        // Validate the whole source before even opening the target. A late null must never leave a prefix copied.
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->id() ?? throw new \InvalidArgumentException('Every source entity must have a non-null ID.');
        }

        $copied = $skipped = $overwritten = [];
        $reader = $rows === [] ? $target : self::reader($target, $dryRun);
        foreach ($rows as $index => $row) {
            $id = $ids[$index];
            if ($reader->find($id) === null) {
                $copied[] = $id;
            } elseif ($overwrite) {
                $overwritten[] = $id;
            } else {
                $skipped[] = $id;
                continue;
            }
            if (!$dryRun) {
                $target->save($row);
            }
        }

        return new MigrationReport($copied, $skipped, $overwritten, $dryRun);
    }

    /**
     * Migrate one entity class between two distinct, persistent storage configurations.
     * Use migrate() with live instances for in-memory data.
     *
     * @template T of EntityInterface
     *
     * @param array<string, mixed> $sourceStorage
     * @param array<string, mixed> $targetStorage
     * @param class-string<T>      $entityClass
     */
    public static function fromConfigs(
        array $sourceStorage,
        array $targetStorage,
        string $entityClass,
        bool $overwrite = false,
        bool $dryRun = false,
    ): MigrationReport {
        $source = RepositoryFactory::fromConfig($sourceStorage, $entityClass);
        $target = RepositoryFactory::fromConfig($targetStorage, $entityClass);
        MigrationStorage::assertDistinct($sourceStorage, $targetStorage);

        return self::migrate($source, $target, $overwrite, $dryRun);
    }

    /**
     * A regular SQL read creates missing storage on first use. A preview must leave it absent.
     *
     * @template T of EntityInterface
     *
     * @param RepositoryInterface<T> $repository
     *
     * @return RepositoryInterface<T>
     */
    private static function reader(RepositoryInterface $repository, bool $dryRun): RepositoryInterface
    {
        if ($dryRun && ($repository instanceof SqliteRepository || $repository instanceof MysqlRepository)) {
            /** @var SqliteRepository<T>|MysqlRepository<T> $repository */
            return $repository->forMigrationPreview();
        }

        return $repository;
    }
}
