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
 * Compare factory-validated locations before the first lazy read. Never include a DSN in errors.
 *
 * @internal
 */
final class MigrationStorage
{
    /**
     * Refuse ephemeral configurations and aliases of the same physical store, even across file formats.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $target
     */
    public static function assertDistinct(array $source, array $target): void
    {
        if (self::location($source) === self::location($target)) {
            throw new \InvalidArgumentException('Source and target refer to the same storage location.');
        }
    }

    /**
     * @param array<string, mixed> $storage
     *
     * @return array<mixed>
     */
    private static function location(array $storage): array
    {
        if ($storage['driver'] === 'mysql') {
            return ['mysql', self::database($storage['dsn'])];
        }
        if ($storage['driver'] === 'memory' || ($storage['driver'] === 'sqlite' && $storage['path'] === ':memory:')) {
            throw new \InvalidArgumentException('Use migrate() with live repository instances for in-memory storage.');
        }

        $path = self::path($storage['path']);
        $stat = @stat($path);

        // A pair of hard links has different real paths but the same device and inode.
        return $stat !== false && $stat['ino'] !== 0
            ? ['file', $stat['dev'], $stat['ino']]
            : ['path', $path];
    }

    /** Resolve existing parents before folding a missing suffix, so a symlink followed by ".." is unambiguous. */
    private static function path(string $path): string
    {
        if (str_contains($path, "\0") || preg_match('~^(?:file:|[a-z][a-z0-9+.-]*://)~i', $path)) {
            throw new \InvalidArgumentException('Migration requires a local filesystem path.');
        }
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $parent = \dirname($path);
        if ($parent === $path || is_link($path)) {
            throw new \InvalidArgumentException('Cannot resolve migration path or dangling symbolic link.');
        }
        $base = self::path($parent);

        return match (basename($path)) {
            '.' => $base,
            '..' => \dirname($base),
            default => rtrim($base, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR . basename($path),
        };
    }

    /**
     * Compare the MySQL endpoint and database independently of field order, credentials and charset.
     *
     * @return array<mixed>
     */
    private static function database(string $dsn): array
    {
        $dsn = trim($dsn);
        if (!str_starts_with(strtolower($dsn), 'mysql:')) {
            throw new \InvalidArgumentException('Migration needs a MySQL DSN.');
        }
        $parts = [];
        foreach (explode(';', substr($dsn, 6)) as $field) {
            [$key, $value] = array_pad(explode('=', $field, 2), 2, '');
            $parts[strtolower(trim($key))] = trim($value);
        }
        $database = $parts['dbname'] ?? '';
        if (isset($parts['unix_socket'])) {
            return [self::path($parts['unix_socket']), $database];
        }

        return [strtolower($parts['host'] ?? 'localhost'), (int) ($parts['port'] ?? 3306), $database];
    }
}
