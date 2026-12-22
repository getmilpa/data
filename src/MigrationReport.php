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

/** Counts and original IDs, in source order within each outcome. A dry run reports planned changes. */
final readonly class MigrationReport
{
    public int $copied;
    public int $skipped;
    public int $overwritten;

    /**
     * @param list<int|string> $copiedIds
     * @param list<int|string> $skippedIds
     * @param list<int|string> $overwrittenIds
     */
    public function __construct(
        public array $copiedIds,
        public array $skippedIds,
        public array $overwrittenIds,
        public bool $dryRun,
    ) {
        $this->copied = \count($copiedIds);
        $this->skipped = \count($skippedIds);
        $this->overwritten = \count($overwrittenIds);
    }

    /** Number of source entities considered, including skipped IDs. */
    public function total(): int
    {
        return $this->copied + $this->skipped + $this->overwritten;
    }

    /**
     * Export the complete result without serializing any entity data.
     *
     * @return array{copied: int, skipped: int, overwritten: int, total: int, dryRun: bool,
     *     copiedIds: list<int|string>, skippedIds: list<int|string>, overwrittenIds: list<int|string>}
     */
    public function toArray(): array
    {
        return [
            'copied' => $this->copied,
            'skipped' => $this->skipped,
            'overwritten' => $this->overwritten,
            'total' => $this->total(),
            'dryRun' => $this->dryRun,
            'copiedIds' => $this->copiedIds,
            'skippedIds' => $this->skippedIds,
            'overwrittenIds' => $this->overwrittenIds,
        ];
    }
}
