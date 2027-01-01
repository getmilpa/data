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
 * Mutable {@see EntityInterface} fixture with a nested {@see \stdClass} payload for testing
 * pre-callback identity capture, snapshot detachment across reusable instances, and deep rollback
 * isolation across all repository backends.
 */
final class MutableTestEntity implements EntityInterface
{
    public \stdClass $meta;

    public function __construct(
        public int|string|null $id,
        public string $name,
        public string $status,
        ?\stdClass $meta = null,
    ) {
        $this->meta = $meta ?? (object) ['version' => 1];
    }

    public function id(): int|string|null
    {
        return $this->id;
    }

    /** @return array{id: int|string|null, name: string, status: string, meta: \stdClass} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'meta' => $this->meta,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): static
    {
        $rawId = $row['id'] ?? null;
        $id = (\is_int($rawId) || \is_string($rawId)) ? $rawId : null;
        $rawMeta = $row['meta'] ?? ['version' => 1];
        $meta = $rawMeta instanceof \stdClass
            ? clone $rawMeta
            : (object) (\is_array($rawMeta) ? $rawMeta : ['version' => 1]);

        return new self(
            $id,
            \is_string($row['name'] ?? null) ? $row['name'] : '',
            \is_string($row['status'] ?? null) ? $row['status'] : '',
            $meta,
        );
    }
}
