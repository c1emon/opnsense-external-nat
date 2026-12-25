<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** Local authority. No fallback to XML or to an empty database. */
final class StateStore
{
    private const STATIC_TABLE = 'CREATE TABLE static_state (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        payload TEXT NOT NULL
    ) STRICT';

    private const GATEWAY_TABLE = 'CREATE TABLE gateway (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        revision INTEGER NOT NULL CHECK (revision >= 0),
        capacity INTEGER NOT NULL CHECK (capacity >= 0),
        register_anchors INTEGER NOT NULL CHECK (register_anchors IN (0, 1))
    ) STRICT';

    private const POLICY_TABLE = 'CREATE TABLE read_policy (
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
        return $this->locked(function () use ($operation) {
            $expected = $operation();
            $confirmed = $this->snapshot();
            if ($confirmed !== $expected) {
                throw new RuntimeException('Unconfirmed state');
            }
            return $confirmed;
        });
    }

    public function locked(callable $operation): array
    {
        $mask = umask(0077);
        try {
            // Keep the same inode for all waiters. Process exit also releases the lock.
            $lock = fopen($this->lockFile, 'c+e');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('State operation unavailable');
            }
            return $operation($lock);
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
                $db->exec(self::GATEWAY_TABLE);
                $db->exec('INSERT INTO gateway VALUES (1, 0, 0, 0)');
                $db->exec(self::POLICY_TABLE);
                $db->exec('INSERT INTO read_policy VALUES(1, 0)');
                $db->exec(self::STATIC_TABLE);
                $db->exec('INSERT INTO static_state VALUES(1, \'{"grant":null,"records":[]}\')');
                $db->exec('PRAGMA user_version = 4');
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
        if ($version !== 4 || $db->querySingle('PRAGMA quick_check(1)') !== 'ok') {
            throw new RuntimeException('Invalid state database');
        }
        // user_version and quick_check cannot establish the singleton constraint.
        $ddl = $db->querySingle("SELECT sql FROM sqlite_schema WHERE type = 'table' AND name = 'gateway'");
        if (
            !is_string($ddl)
            || $ddl !== self::GATEWAY_TABLE
            || $db->querySingle('SELECT count(*) FROM gateway') !== 1
        ) {
            throw new RuntimeException('Unexpected gateway schema or row count');
        }
        $row = $db->querySingle('SELECT id, revision, capacity, register_anchors FROM gateway', true);
        $static = $db->querySingle("SELECT sql FROM sqlite_schema WHERE name = 'static_state'");
        if ($static !== self::STATIC_TABLE || $db->querySingle('SELECT count(*) FROM static_state') !== 1) {
            throw new RuntimeException('Invalid static state');
        }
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
        if ($policy !== self::POLICY_TABLE || $db->querySingle('SELECT count(*) FROM read_policy') !== 1) {
            throw new RuntimeException('Invalid read policy');
        }
        $wan = $db->querySingle('SELECT wan FROM read_policy WHERE id = 1');
        if (!in_array($wan, [0, 1], true)) {
            throw new RuntimeException('Invalid WAN permission');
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

    public function mappings(): array
    {
        $db = $this->open(SQLITE3_OPEN_READONLY);
        try {
            $db->exec('BEGIN');
            $gateway = $this->readGateway($db);
            $data = json_decode($db->querySingle('SELECT payload FROM static_state WHERE id=1'), true, 12, JSON_THROW_ON_ERROR);
            StaticPolicy::validate($data, $gateway);
            return $gateway + $data;
        } finally {
            $db->close();
        }
    }

    public function configure(string $revision, ?array $grant): array
    {
        return $this->locked(function () use ($revision, $grant) {
            $state = $this->mappings();
            if ($revision !== $state['revision'] || !$state['readWan'] || !$state['registerAnchors'] || $state['records']) {
                throw new RuntimeException('Unsafe change');
            }
            if ($grant !== $state['grant']) {
                $state['grant'] = $grant;
                $this->saveMappings($state);
            }
            return $this->snapshot();
        });
    }

    /** Called under the operation lock. The bounded preview stores at most eight records. */
    public function saveMappings(array $state): array
    {
        $db = $this->open(SQLITE3_OPEN_READWRITE);
        try {
            $db->exec('BEGIN IMMEDIATE');
            $current = $this->readGateway($db);
            if ($current['revision'] !== $state['revision'] || (int)$state['revision'] === PHP_INT_MAX) {
                throw new RuntimeException('Stale state');
            }
            $payload = ['grant' => $state['grant'], 'records' => $state['records']];
            $state['capacity'] = count($state['grant']['pairs'] ?? []);
            $state['revision'] = (string)((int)$state['revision'] + 1);
            StaticPolicy::validate($payload, $state);
            $stmt = $db->prepare('INSERT OR REPLACE INTO static_state VALUES(1, :payload)');
            $stmt->bindValue(':payload', json_encode($payload, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
            $stmt->execute()->finalize();
            $stmt->close();
            $db->exec('UPDATE gateway SET revision=revision+1, capacity=' . $state['capacity']);
            $db->exec('COMMIT');
        } finally {
            $db->close();
        }
        if ($this->mappings() !== $state) {
            throw new RuntimeException('Unconfirmed mappings');
        }
        return $state;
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
                        if (!$value && $current['capacity'] > 0) {
                            throw new RuntimeException('Remove the grant first');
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
