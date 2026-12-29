<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** Local console only. A verified copy conveys no authority to restore or open traffic. */
final class LifecycleBackup
{
    public static function create(StateStore $store, string $directory): array
    {
        return $store->locked(static function ($lock) use ($store, $directory) {
            if (stream_get_contents($lock, 1, 0) !== '' || $store->disabling()) {
                throw new RuntimeException('Pending local protection');
            }
            $result = self::copy($store, $directory);
            if ($store->disabling()) {
                throw new RuntimeException('Pending disable');
            }
            return $result;
        });
    }

    public static function stage(string $source, string $directory): array
    {
        self::checkPath($source);
        return self::copy(new StateStore($source), $directory);
    }

    /** Same-schema upgrade check while writes are quiesced. Never roll back a mismatch. */
    public static function compare(StateStore $store, string $directory): array
    {
        self::verify($directory);
        $before = (new StateStore($directory))->mappings();
        return $store->locked(static function ($lock) use ($store, $before) {
            if (stream_get_contents($lock, 1, 0) !== '' || $store->disabling()) {
                throw new RuntimeException('Pending local protection');
            }
            $current = $store->mappings();
            if ($current !== $before || $store->disabling()) {
                throw new \DomainException('UpgradeStateUnconfirmed');
            }
            return ['revision' => $current['revision'], 'stateUnchanged' => true];
        });
    }

    public static function verify(string $directory): array
    {
        self::checkPath($directory);
        $db = (new StateStore($directory))->backupSource();
        try {
            $bytes = filesize("$directory/state.sqlite");
            if (!$bytes) {
                throw new RuntimeException('Invalid backup length');
            }
            return ['revision' => (string)$db->querySingle('SELECT revision FROM gateway WHERE id=1'), 'bytes' => $bytes];
        } finally {
            $db->close();
        }
    }

    private static function checkPath(string $directory): void
    {
        clearstatcache(true);
        $parent = dirname($directory);
        if (!str_starts_with($directory, '/') || $directory !== $parent . '/' . basename($directory)
            || in_array(basename($directory), ['.', '..'], true)
            || $directory === '/usr/local/var/external-nat' || str_starts_with($directory, '/usr/local/var/external-nat/')
            || realpath($parent) !== $parent || fileowner($parent) !== 0 || fileperms($parent) !== 0040700) {
            throw new RuntimeException('Private backup parent required');
        }
        // Reject replaceable ancestors, allowing sticky root-owned /tmp.
        for ($path = dirname($parent); $path !== '/'; $path = dirname($path)) {
            $mode = fileperms($path);
            if (fileowner($path) !== 0 || !$mode || (($mode & 0022) && !($mode & 01000))) {
                throw new RuntimeException('Unsafe backup ancestor');
            }
        }
    }

    public static function checkDestination(string $directory): void
    {
        self::checkPath($directory);
        $parentDb = dirname($directory) . '/state.sqlite';
        if (file_exists($parentDb) || is_link($parentDb) || file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('New backup directory required');
        }
    }

    private static function copy(StateStore $store, string $directory): array
    {
        self::checkDestination($directory);
        $source = $store->backupSource();
        $mask = umask(0077);
        try {
            if (!mkdir($directory, 0700)) {
                throw new RuntimeException('Cannot reserve backup directory');
            }
            $target = new SQLite3("$directory/state.sqlite", SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            $target->enableExceptions(true);
            try {
                if (!$source->backup($target)) {
                    throw new RuntimeException('Backup failed');
                }
            } finally {
                $target->close();
            }
        } finally {
            umask($mask);
            $source->close();
        }
        return self::verify($directory);
    }
}
