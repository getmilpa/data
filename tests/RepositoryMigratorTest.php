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
use Milpa\Data\RepositoryInterface;
use Milpa\Data\RepositoryMigrator;
use Milpa\Data\Tests\Fixtures\TestEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RepositoryMigratorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/migration-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string, string}> */
    public static function directions(): iterable
    {
        yield 'file to sqlite' => ['file', 'sqlite'];
        yield 'sqlite to file' => ['sqlite', 'file'];
        yield 'memory to sqlite' => ['memory', 'sqlite'];
        yield 'sqlite to memory' => ['sqlite', 'memory'];
    }

    #[DataProvider('directions')]
    public function testOrderAndOriginalIdsSurviveCopyRetryAndOverwrite(string $from, string $to): void
    {
        $source = $this->repository($from);
        $target = $this->repository($to);
        $ids = [19, '003', 0, 'item-A', 4];
        foreach ($ids as $id) {
            $source->save(new TestEntity($id, 'row-' . $id, 'draft'));
        }
        $original = $source->all();
        $plan = RepositoryMigrator::migrate($source, $target, dryRun: true);
        self::assertSame($ids, $plan->copiedIds);
        self::assertFileDoesNotExist($this->dir . '/' . $to);
        self::assertSame([], $target->all());

        $first = RepositoryMigrator::migrate($source, $target);
        self::assertSame(5, $first->copied);
        self::assertSame($ids, $first->copiedIds);
        self::assertSame($ids, array_map(static fn (TestEntity $e) => $e->id(), $target->all()));
        self::assertEquals($original, $target->all());
        self::assertEquals($original, $source->all());

        $source->save(new TestEntity('003', 'changed', 'published'));
        $again = RepositoryMigrator::migrate($source, $target);
        self::assertSame(0, $again->copied);
        self::assertSame(5, $again->skipped);
        self::assertSame($ids, $again->skippedIds);
        self::assertSame([], $again->overwrittenIds);
        self::assertEquals($original, $target->all());

        $plan = RepositoryMigrator::migrate($source, $target, overwrite: true, dryRun: true);
        self::assertSame($ids, $plan->overwrittenIds);
        self::assertEquals($original, $target->all());
        $actual = RepositoryMigrator::migrate($source, $target, overwrite: true);
        self::assertFalse($actual->dryRun);
        self::assertSame(5, $actual->overwritten);
        self::assertSame($plan->overwrittenIds, $actual->overwrittenIds);
        self::assertEquals($source->all(), $target->all());
    }

    public function testDryRunClassifiesBothPathsWithoutCallingSave(): void
    {
        $source = $this->repository('memory');
        $source->save(new TestEntity('x', 'first', 'draft'));
        $source->save(new TestEntity(0, 'second', 'draft'));
        /** @var RepositoryInterface<TestEntity>&MockObject $target */
        $target = $this->createMock(RepositoryInterface::class);
        $target->expects(self::never())->method('save');
        $target->expects(self::exactly(4))->method('find')->willReturnCallback(
            static fn (int|string $id) => $id === 0 ? new TestEntity(0, 'local', 'published') : null,
        );

        $preview = RepositoryMigrator::migrate($source, $target, dryRun: true);
        self::assertSame(2, $preview->total());
        self::assertSame([
            'copied' => 1,
            'skipped' => 1,
            'overwritten' => 0,
            'total' => 2,
            'dryRun' => true,
            'copiedIds' => ['x'],
            'skippedIds' => [0],
            'overwrittenIds' => [],
        ], $preview->toArray());
        $forced = RepositoryMigrator::migrate($source, $target, overwrite: true, dryRun: true);
        self::assertSame(2, $forced->total());
        self::assertSame(['x'], $forced->copiedIds);
        self::assertSame([0], $forced->overwrittenIds);
        self::assertSame([], $forced->skippedIds);
    }

    public function testAConflictNeverCallsSaveByDefault(): void
    {
        $source = $this->repository('memory');
        $row = new TestEntity('x', 'incoming', 'draft');
        $source->save($row);
        /** @var RepositoryInterface<TestEntity>&MockObject $target */
        $target = $this->createMock(RepositoryInterface::class);
        $target->expects(self::once())->method('find')->with('x')->willReturn($row);
        $target->expects(self::never())->method('save');
        self::assertSame(['x'], RepositoryMigrator::migrate($source, $target)->skippedIds);
    }

    public function testALateNullIdStopsTheWholeBatchBeforeTheFirstTargetAccess(): void
    {
        /** @var RepositoryInterface<TestEntity>&\PHPUnit\Framework\MockObject\Stub $source */
        $source = $this->createStub(RepositoryInterface::class);
        $source->method('all')->willReturn([new TestEntity(8, 'first', 'ready'), new TestEntity(null, 'last', 'draft')]);
        /** @var RepositoryInterface<TestEntity>&MockObject $target */
        $target = $this->createMock(RepositoryInterface::class);
        $target->expects(self::never())->method('find');
        $target->expects(self::never())->method('save');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-null ID');
        RepositoryMigrator::migrate($source, $target);
    }

    public function testTheSameInstanceIsRejectedEvenForAnEmptyPreview(): void
    {
        $store = $this->repository('memory');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('different repository instances');
        RepositoryMigrator::migrate($store, $store, dryRun: true);
    }

    public function testARealRetryKeepsExistingRowsAndAppendsOnlyTheMissingIdsInOrder(): void
    {
        $source = $this->repository('file');
        $target = $this->repository('sqlite');
        $target->save(new TestEntity(2, 'local change', 'published'));
        $target->save(new TestEntity('only-here', 'local only', 'draft'));
        foreach (['first', 2, 'last'] as $id) {
            $source->save(new TestEntity($id, 'incoming', 'draft'));
        }

        $report = RepositoryMigrator::migrate($source, $target);
        self::assertSame(['first', 'last'], $report->copiedIds);
        self::assertSame([2], $report->skippedIds);
        self::assertSame('local change', $target->find(2)?->name);
        self::assertSame([2, 'only-here', 'first', 'last'], array_column($target->all(), 'id'));
        self::assertSame(3, RepositoryMigrator::migrate($source, $target)->skipped);
    }

    public function testEmptySourceDoesNotCreateTheDestination(): void
    {
        $report = RepositoryMigrator::migrate($this->repository('memory'), $this->repository('sqlite'));
        self::assertSame(0, $report->total());
        self::assertFileDoesNotExist($this->dir . '/sqlite');
    }

    /** @return RepositoryInterface<TestEntity> */
    private function repository(string $driver): RepositoryInterface
    {
        return RepositoryFactory::fromConfig(['driver' => $driver, 'path' => $this->dir . '/' . $driver], TestEntity::class);
    }
}
