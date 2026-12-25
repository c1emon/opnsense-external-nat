<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** Local settings only. No fallback to XML or to an empty database. */
final class StateStore
{
    private const GATEWAY_V1 = 'CREATE TABLE gateway (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        revision INTEGER NOT NULL CHECK (revision >= 0),
        capacity INTEGER NOT NULL CHECK (capacity >= 0),
        register_anchors INTEGER NOT NULL CHECK (register_anchors IN (0, 1))
    ) STRICT';

    private const POLICY_V2 = 'CREATE TABLE read_policy (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        wan INTEGER NOT NULL CHECK (wan IN (0, 1))
    ) STRICT';

    public function __construct(
        private readonly string $directory = '/usr/local/var/external-nat',
        private readonly string $lockFile = '/var/run/external-nat.lock'
    ) {
    }

    private function open(int $flags): SQLite3
    {
        $file = $this->directory . '/state.sqlite';
        clearstatcache();
        foreach ([$this->directory => 0040700, $file => 0100600] as $path => $mode) {
            if ($path === $file && ($flags & SQLITE3_OPEN_CREATE)) {
                // Only initialize() may create a file, inside a newly created private directory.
                continue;
            }
            if (is_link($path) || !file_exists($path) || fileowner($path) !== 0 || fileperms($path) !== $mode) {
                throw new RuntimeException('Missing or unsafe state storage');
            }
        }

        $db = new SQLite3($file, $flags);
        $db->enableExceptions(true);
        $db->busyTimeout(500);
        if ($flags & SQLITE3_OPEN_READWRITE) {
            $db->exec('PRAGMA synchronous = EXTRA');
        }
        return $db;
    }

    /** Serialize local writers through the independent post-commit read, including first install. */
    private function writeAndConfirm(callable $operation): array
    {
        $mask = umask(0077);
        try {
            // Keep the same inode for all waiters. Process exit also releases the lock.
            $lock = fopen($this->lockFile, 'ce');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('State operation unavailable');
            }
            $expected = $operation();
            $confirmed = $this->snapshot();
            if ($confirmed !== $expected) {
                throw new RuntimeException('Unconfirmed state');
            }
            return $confirmed;
        } finally {
            if (isset($lock) && is_resource($lock)) {
                fclose($lock);
            }
            umask($mask);
        }
    }

    public function initialize(): array
    {
        return $this->writeAndConfirm(function () {
            if (file_exists($this->directory) || is_link($this->directory) || !mkdir($this->directory, 0700)) {
                throw new RuntimeException('New private directory required');
            }
            $db = $this->open(SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            try {
                $db->exec('BEGIN IMMEDIATE');
                $db->exec(self::GATEWAY_V1);
                $db->exec('INSERT INTO gateway VALUES (1, 0, 0, 0)');
                $db->exec('PRAGMA user_version = 1');
                $db->exec('COMMIT');
                return ['revision' => '0', 'capacity' => 0, 'registerAnchors' => false, 'readWan' => false];
            } finally {
                $db->close();
            }
        });
    }

    private function readGateway(SQLite3 $db): array
    {
        $version = $db->querySingle('PRAGMA user_version');
        if (!in_array($version, [1, 2], true) || $db->querySingle('PRAGMA quick_check(1)') !== 'ok') {
            throw new RuntimeException('Invalid state database');
        }
        // user_version and quick_check cannot establish the singleton constraint.
        // Only compare this table, allowing the indentation used by the 0.1.2 package.
        $ddl = $db->querySingle("SELECT sql FROM sqlite_schema WHERE type = 'table' AND name = 'gateway'");
        if (
            !is_string($ddl)
            || preg_replace('/\s+/', ' ', $ddl) !== preg_replace('/\s+/', ' ', self::GATEWAY_V1)
            || $db->querySingle('SELECT count(*) FROM gateway') !== 1
        ) {
            throw new RuntimeException('Unexpected gateway schema or row count');
        }
        $row = $db->querySingle('SELECT id, revision, capacity, register_anchors FROM gateway', true);
        if (
            ($row['id'] ?? null) !== 1
            || !is_int($row['revision']) || $row['revision'] < 0
            || !is_int($row['capacity']) || $row['capacity'] < 0
            || !in_array($row['register_anchors'], [0, 1], true)
            // Version zero is reserved for the untouched M1.2 defaults.
            || ($row['revision'] === 0 && ($row['register_anchors'] !== 0 || $row['capacity'] !== 0))
        ) {
            throw new RuntimeException('Invalid gateway record');
        }
        $policy = $db->querySingle("SELECT sql FROM sqlite_schema WHERE name = 'read_policy'");
        if ($version === 1) {
            if ($policy !== null) {
                throw new RuntimeException('Unexpected policy');
            }
            $wan = 0;
        } else {
            if ($row['revision'] === 0 || $policy !== self::POLICY_V2 || $db->querySingle('SELECT count(*) FROM read_policy') !== 1) {
                throw new RuntimeException('Invalid read policy');
            }
            $wan = $db->querySingle('SELECT wan FROM read_policy WHERE id = 1');
            if (!in_array($wan, [0, 1], true)) {
                throw new RuntimeException('Invalid WAN permission');
            }
        }
        return [
            'revision' => (string)$row['revision'],
            'capacity' => $row['capacity'],
            'registerAnchors' => $row['register_anchors'] === 1,
            'readWan' => $wan === 1,
        ];
    }

    public function snapshot(): array
    {
        $db = $this->open(SQLITE3_OPEN_READONLY);
        try {
            $db->exec('BEGIN');
            return $this->readGateway($db);
        } finally {
            $db->close();
        }
    }

    /** One-time local opt-in after reserving the anchor name. Does not reload PF. */
    public function enableAnchors(string $expectedRevision): array
    {
        return $this->change($expectedRevision, 'registerAnchors', true);
    }

    public function allowWanRead(string $expectedRevision, bool $allow): array
    {
        return $this->change($expectedRevision, 'readWan', $allow);
    }

    private function change(string $expectedRevision, string $field, bool $value): array
    {
        return $this->writeAndConfirm(function () use ($expectedRevision, $field, $value) {
            $db = $this->open(SQLITE3_OPEN_READWRITE);
            try {
                $db->exec('BEGIN IMMEDIATE');
                $current = $this->readGateway($db);
                if ($current['revision'] !== $expectedRevision) {
                    throw new RuntimeException('Stale revision');
                }
                if ($current[$field] !== $value) {
                    if ($field === 'readWan') {
                        if ($db->querySingle('PRAGMA user_version') === 1) {
                            $db->exec(self::POLICY_V2);
                            $db->exec('INSERT INTO read_policy VALUES (1, 0)');
                            $db->exec('PRAGMA user_version = 2');
                        }
                        $db->exec('UPDATE read_policy SET wan = ' . (int)$value . ' WHERE id = 1');
                    } else {
                        $db->exec('UPDATE gateway SET register_anchors = 1 WHERE id = 1');
                    }
                    $db->exec('UPDATE gateway SET revision = revision + 1 WHERE id = 1');
                    $current['revision'] = (string)((int)$current['revision'] + 1);
                    $current[$field] = $value;
                }
                $db->exec('COMMIT');
                return $current;
            } finally {
                $db->close();
            }
        });
    }
}
