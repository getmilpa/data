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

/**
 * The two SQL backends share a table naming rule, ID allocation and document matching.
 *
 * @internal
 */
final class SqlDocumentTable
{
    private function __construct()
    {
    }

    /**
     * The table name for `$entityClass`: snake_case of the short class name (an underscore before
     * every uppercase letter after the first, then lowercased) plus `_` and the crc32 of the
     * fully-qualified name — so same-named classes from different namespaces never collide within
     * one database file.
     */
    public static function nameFor(string $entityClass): string
    {
        $short = substr((string) strrchr('\\' . $entityClass, '\\'), 1);

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short)) . '_' . hash('crc32b', $entityClass);
    }

    /**
     * Count only IDs with a canonical integer spelling, preserving string IDs such as "003".
     *
     * @param list<string> $ids IDs as stored in the SQL key column
     */
    public static function nextIdFrom(array $ids): int
    {
        $intIds = [];
        foreach ($ids as $id) {
            if ((string) (int) $id === $id) {
                $intIds[] = (int) $id;
            }
        }

        return $intIds === [] ? 1 : max($intIds) + 1;
    }

    /**
     * Match every criterion by strict equality on the decoded document.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $criteria
     */
    public static function matches(array $row, array $criteria): bool
    {
        foreach ($criteria as $key => $value) {
            if (!array_key_exists($key, $row) || $row[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}
