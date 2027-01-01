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

namespace Milpa\Data\Tests\Fixtures;

use Milpa\Data\EntityInterface;

/**
 * Plain {@see EntityInterface} carrying a zero-fraction `float` field (`1.0`, `2.0`) alongside an
 * `int` field to verify strict float-vs-int type preservation across all persistence backends.
 */
final readonly class FloatTestEntity implements EntityInterface
{
    public function __construct(
        public int|string|null $id,
        public float $score,
        public int $count,
    ) {
    }

    public function id(): int|string|null
    {
        return $this->id;
    }

    /** @return array{id: int|string|null, score: float, count: int} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'score' => $this->score,
            'count' => $this->count,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): static
    {
        $rawId = $row['id'] ?? null;
        $id = (\is_int($rawId) || \is_string($rawId)) ? $rawId : null;
        $score = $row['score'] ?? null;
        if (!\is_float($score)) {
            throw new \UnexpectedValueException('Expected float score, got ' . get_debug_type($score));
        }

        $count = $row['count'] ?? null;
        if (!\is_int($count)) {
            throw new \UnexpectedValueException('Expected int count, got ' . get_debug_type($count));
        }

        return new self($id, $score, $count);
    }
}
