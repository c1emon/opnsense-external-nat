<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

require_once __DIR__ . '/RestoreAudit.php';
require_once __DIR__ . '/RuntimeHint.php';

/** Local authority. No fallback to XML or to an empty database. */
final class StateStore
{
    public readonly RuntimeHint $hint;
    private const TABLES = [
        'gateway' => 'CREATE TABLE gateway (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            revision INTEGER NOT NULL CHECK (revision >= 0),
            interface TEXT NOT NULL,
            max_mappings INTEGER NOT NULL CHECK (max_mappings >= 0),
            max_endpoints INTEGER NOT NULL CHECK (max_endpoints >= 0),
            register_anchors INTEGER NOT NULL CHECK (register_anchors IN (0, 1))
        ) STRICT',
        'authorization' => 'CREATE TABLE authorization (id INTEGER PRIMARY KEY CHECK (id = 1), rules TEXT NOT NULL) STRICT',
        'protection' => 'CREATE TABLE protection (
            id INTEGER PRIMARY KEY CHECK (id = 1), incidents TEXT NOT NULL, audit TEXT, rollback_id TEXT,
            emergency INTEGER NOT NULL CHECK (emergency IN (0, 1)),
            retiring INTEGER NOT NULL CHECK (retiring IN (0, 1)), orphans TEXT NOT NULL
        ) STRICT',
        'declarations' => 'CREATE TABLE declarations (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL,
            endpoint_version INTEGER, payload TEXT NOT NULL, UNIQUE(mapping_id, mapping_version)
        ) STRICT',
        'attempts' => 'CREATE TABLE attempts (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL, payload TEXT NOT NULL,
            FOREIGN KEY(mapping_id, mapping_version) REFERENCES declarations(mapping_id, mapping_version)
        ) STRICT',
    ];

    private const ATTEMPT = ['endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null];

    public function __construct(
        private readonly string $directory = '/usr/local/var/external-nat',
        private readonly string $lockFile = '/var/run/external-nat.lock'
    ) {
        $this->hint = new RuntimeHint($lockFile . '.hint');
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
        $db->exec('PRAGMA foreign_keys = ON');
        if ($flags & SQLITE3_OPEN_READWRITE) {
            $db->exec('PRAGMA synchronous = EXTRA');
        }
        return $db;
    }

    public function disabling(): bool
    {
        $file = $this->lockFile . '.disable';
        clearstatcache(true, $file);
        return file_exists($file) || is_link($file);
    }

    public function requestDisable(): bool
    {
        $mask = umask(0077);
        try {
            $request = @fopen($this->lockFile . '.disable', 'xe');
            if ($request) {
                fclose($request);
            }
            $published = $request || $this->disabling();
            if (!$published) {
                syslog(LOG_CRIT, 'External NAT cannot publish disable. Isolate immediately.');
            }
            $this->promptInspection();
            return $published;
        } finally {
            umask($mask);
        }
    }

    public function promptInspection(): void
    {
        if ($this->lockFile === '/var/run/external-nat.lock') {
            exec('/usr/local/sbin/configctl -d external-nat inspect >/dev/null 2>&1', $output, $status);
            if ($status) {
                syslog(LOG_ERR, 'External NAT inspection notification failed.');
            }
        }
    }

    public function consumeDisable(): void
    {
        if ($this->disabling() && !@unlink($this->lockFile . '.disable')) {
            syslog(LOG_CRIT, 'External NAT cannot consume disable request. Verify isolation.');
        }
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
        return $this->locked(function () {
            if (file_exists($this->directory) || is_link($this->directory) || !mkdir($this->directory, 0700)) {
                throw new RuntimeException('New private directory required');
            }
            $db = $this->open(SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            try {
                $db->exec('BEGIN IMMEDIATE');
                foreach (self::TABLES as $ddl) {
                    $db->exec($ddl);
                }
                $db->exec("INSERT INTO gateway VALUES (1, 0, 'wan', 0, 0, 0)");
                $db->exec("INSERT INTO authorization VALUES (1, '[]')");
                $db->exec("INSERT INTO protection VALUES (1, '[]', NULL, NULL, 0, 0, '[]')");
                $db->exec('PRAGMA user_version = 7');
                $db->exec('COMMIT');
            } finally {
                $db->close();
            }
            $this->hint->set(['ready' => true]);
            return $this->snapshot();
        });
    }

    public static function configuration(array $state): array
    {
        return array_intersect_key($state, array_flip(['revision', 'interface', 'maxMappings', 'maxEndpoints', 'rules']));
    }

    private function readGateway(SQLite3 $db, bool $cleanup = false): array
    {
        if ($db->querySingle('PRAGMA user_version') !== 7 || $db->querySingle('PRAGMA quick_check(1)') !== 'ok') {
            throw new RuntimeException('Invalid state database');
        }
        foreach (self::TABLES as $name => $ddl) {
            if ($db->querySingle("SELECT sql FROM sqlite_schema WHERE name='$name'") !== $ddl) {
                throw new RuntimeException('Unexpected schema');
            }
        }
        $row = $db->querySingle('SELECT * FROM gateway WHERE id=1', true);
        $rules = $db->querySingle('SELECT rules FROM authorization WHERE id=1');
        if (!$row || !in_array($row['register_anchors'], [0, 1], true)
            || ($row['revision'] === 0 && ($row['register_anchors'] || $row['interface'] !== 'wan'
                || $row['max_mappings'] || $row['max_endpoints'] || $rules !== '[]'))) {
            throw new RuntimeException('Invalid gateway record');
        }
        $config = [
            'revision' => (string)$row['revision'], 'interface' => $row['interface'],
            'maxMappings' => $row['max_mappings'], 'maxEndpoints' => $row['max_endpoints'],
        ];
        try {
            $config['rules'] = json_decode((string)$rules, false, 10, JSON_THROW_ON_ERROR);
            $config = StaticPolicy::decoded($config);
        } catch (\JsonException | \InvalidArgumentException $error) {
            if (!$cleanup) {
                throw $error;
            }
            // A broken policy must never be overwritten, grant admission or prevent a verified shrink.
            $config['rules'] = [];
            $config = StaticPolicy::config($config) + ['policyUnreadable' => true];
        }
        $protection = $db->querySingle('SELECT * FROM protection WHERE id=1', true);
        $incidents = json_decode($protection['incidents'] ?? '', true, 12, JSON_THROW_ON_ERROR);
        $orphans = json_decode($protection['orphans'] ?? '', true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($orphans) || !array_is_list($orphans)
            || !in_array($protection['emergency'], [0, 1], true) || !in_array($protection['retiring'], [0, 1], true)
            || !is_array($incidents)
            || ($protection['audit'] !== null && !preg_match('/^[a-f0-9]{64}$/D', $protection['audit']))
            || ($protection['rollback_id'] !== null && (!$protection['audit']
                || !preg_match('/^[a-f0-9]{32}$/D', $protection['rollback_id'])))) {
            throw new RuntimeException('Missing protection');
        }
        self::validateOrphans($orphans);
        self::publicIncidents($incidents);
        return $config + ['registerAnchors' => (bool)$row['register_anchors'], 'incidents' => $incidents,
            'emergencyDisabled' => (bool)$protection['emergency'], 'retiring' => (bool)$protection['retiring'],
            'orphans' => $orphans, 'audit' => $protection['audit'], 'rollbackId' => $protection['rollback_id']];
    }

    private static function endpoint(mixed $ip, mixed $port): bool
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && is_int($port) && $port > 0 && $port <= 65535;
    }

    private static function validateOrphans(array $orphans): void
    {
        if (!array_is_list($orphans)) {
            throw new RuntimeException('Invalid orphan list');
        }
        foreach ($orphans as $item) {
            if (!is_array($item) || count($item) !== 7 || !array_key_exists('address', $item)
                || !array_key_exists('externalPort', $item) || !array_key_exists('endpointVersion', $item)
                || $item['endpointVersion'] !== null || ($item['protocol'] ?? null) !== 'TCP'
                || ($item['withdrawal'] ?? null) !== 'Unknown'
                || (($item['address'] !== null || $item['externalPort'] !== null)
                    && !self::endpoint($item['address'], $item['externalPort']))
                || !self::endpoint($item['targetAddress'] ?? null, $item['targetPort'] ?? null)) {
                throw new RuntimeException('Invalid orphan evidence');
            }
        }
    }

    public static function publicIncidents(array $incidents): array
    {
        $result = [];
        foreach ($incidents as $id => $event) {
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)
                || !in_array($event['reason'] ?? null, ['PortViolation', 'IsolationViolation'], true)
                || empty($event['items']) || !array_is_list($event['items'])) {
                throw new RuntimeException('Invalid incident');
            }
            $ids = [];
            foreach ($event['items'] as $item) {
                $expected = $item['expected'] ?? null;
                $actual = $item['observed'] ?? null;
                $orphan = $event['reason'] === 'PortViolation' ? $expected === ['requested' => false]
                    : (is_string($expected['device'] ?? null) && count($expected) === 1
                        && $expected['device'] !== ($actual['device'] ?? null));
                $associated = MappingRequest::id($item['mappingId'] ?? null)
                    && self::version($item['mappingVersion'] ?? null) && self::version($item['endpointVersion'] ?? null)
                    && is_string($expected['device'] ?? null)
                    && self::endpoint($expected['address'] ?? null, $expected['port'] ?? null)
                    && self::endpoint($expected['target'] ?? null, $expected['targetPort'] ?? null);
                if ((!$orphan && !$associated) || ($orphan && (!isset($actual['tag']) || ($item['pass']['tagged'] ?? null) !== $actual['tag']
                        || !array_key_exists('mappingId', $item)
                        || $item['mappingId'] !== null || ($item['mappingVersion'] ?? $item['endpointVersion'] ?? null) !== null))
                    || !is_bool($item['verified'] ?? null) || !is_string($actual['device'] ?? null)
                    || !in_array($actual['kind'] ?? null, ['Rdr', 'Filter'], true)
                    || !self::endpoint($actual['destination'] ?? null, $actual['destinationPort'] ?? null)
                    || ($actual['kind'] === 'Rdr' && !self::endpoint(
                        $actual['translation']['address'] ?? null, $actual['translation']['port'] ?? null
                    ))) {
                    throw new RuntimeException('Invalid incident evidence');
                }
                if (!$orphan) {
                    $ids['@' . $item['mappingId']] = $item['mappingId'];
                }
            }
            $result[] = ['eventId' => $id, 'reason' => $event['reason'], 'mappingIds' => array_values($ids)];
        }
        return $result;
    }

    public static function markers($lock): array
    {
        $raw = stream_get_contents($lock, -1, 0);
        // A failed handoff is not an empty one. Never recover from a truncated payload.
        if (is_string($raw) && str_ends_with($raw, "\0")) {
            return ['incomplete' => true];
        }
        $markers = $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::validateOrphans($markers['orphans'] ?? []);
        self::publicIncidents($markers['incidents'] ?? []);
        return $markers;
    }

    /** Before firewall generation, let SQLite roll back a hot journal under its own locks. */
    public function recoverStorage(): array
    {
        return $this->locked(function () {
            $db = $this->open(SQLITE3_OPEN_READWRITE);
            try {
                $this->readGateway($db, true);
            } finally {
                $db->close();
            }
            return $this->mappings(true);
        });
    }

    public function snapshot(): array
    {
        $db = $this->open(SQLITE3_OPEN_READONLY);
        try {
            $db->exec('BEGIN');
            $gateway = $this->readGateway($db);
            return [
                'revision' => $gateway['revision'], 'maxMappings' => $gateway['maxMappings'],
                'maxEndpoints' => $gateway['maxEndpoints'], 'registerAnchors' => $gateway['registerAnchors'],
                'interface' => $gateway['interface'],
                'authorized' => in_array(true, array_column($gateway['rules'], 'enabled'), true),
            ];
        } finally {
            $db->close();
        }
    }

    private static function version(mixed $value): bool
    {
        return is_string($value) && ctype_digit($value) && (string)(int)$value === $value;
    }

    /** Validate identity and history independently of present authorization and limits. */
    private static function validate(string $key, array $row, array $state): void
    {
        $entry = $row['entry'] ?? [];
        if (!MappingRequest::id($entry['mappingId'] ?? null) || $key !== '@' . $entry['mappingId']
            || count($entry) !== 10 + (int)isset($entry['metadata'])
            || (isset($entry['metadata']) && (!$entry['metadata'] || MappingRequest::metadata($entry['metadata']) !== $entry['metadata']))
            || !is_int($entry['externalPort'] ?? null) || !is_int($entry['targetPort'] ?? null)
            || ($entry['interface'] ?? null) !== $state['interface'] || StaticPolicy::invalid((object)$entry)
            || !self::version($row['mappingVersion'] ?? null) || !self::version($row['baseRevision'] ?? null)
            || $row['baseRevision'] >= $row['mappingVersion'] || $row['mappingVersion'] > $state['revision']
            || !in_array($row['phase'] ?? null, ['Active', 'Paused', 'Stopped', 'Deleting'], true)
            || !array_key_exists('reason', $row) || ($row['reason'] !== null && !is_string($row['reason']))
            || ($row['phase'] === 'Stopped' && !$row['reason'])
            || !is_bool($row['confirming'] ?? null)
            || (array_key_exists('retry', $row) && (!is_int($row['retry']['failures'] ?? null)
                || $row['retry']['failures'] < 1 || !is_int($row['retry']['due'] ?? null) || $row['retry']['due'] < 1))
            || ($row['confirming'] && $row['result'] !== 'Succeeded')
            || !is_bool($row['withdraw'] ?? null) || !is_array($row['deviations'] ?? null)
            || !array_is_list($row['deviations']) || array_diff_key(self::ATTEMPT, $row)) {
            throw new RuntimeException('Invalid declaration');
        }
        foreach ($row['deviations'] as $deviation) {
            if (!is_array($deviation) || ($deviation['endpointVersion'] ?? null) !== $row['endpointVersion']
                || !in_array($deviation['withdrawal'] ?? null, ['Pending', 'Verified', 'Unknown'], true)) {
                throw new RuntimeException('Invalid deviation');
            }
        }
        if ($row['endpointVersion'] === null) {
            if (array_filter(array_intersect_key($row, self::ATTEMPT), static fn($v) => $v !== null)
                || $row['deviations']) {
                throw new RuntimeException('Unexpected attempt evidence');
            }
            return;
        }
        if (!self::version($row['endpointVersion']) || $row['endpointVersion'] < $row['mappingVersion']
            || $row['endpointVersion'] > $state['revision']
            || !is_string($row['device']) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $row['device'])
            || !in_array($row['result'], ['Pending', 'Failed', 'Succeeded'], true)
            || ($row['result'] === 'Succeeded' ? !is_string($row['appliedAt']) : $row['appliedAt'] !== null)) {
            throw new RuntimeException('Invalid attempt');
        }
    }

    /** Called under the operation lock. A policy repair can restore the same revision. */
    public function operationState(): array
    {
        $state = $this->mappings(true);
        if (!empty($state['policyUnreadable'])) {
            try {
                $this->hint->sample($state['revision'], 'runtime', null);
            } catch (\Throwable) {
                syslog(LOG_ERR, 'External NAT observation hint unavailable');
            }
        }
        return $state;
    }

    public function mappings(bool $cleanup = false): array
    {
        $db = $this->open(SQLITE3_OPEN_READONLY);
        try {
            $db->exec('BEGIN');
            $state = $this->readGateway($db, $cleanup) + ['records' => []];
            if ($db->querySingle('PRAGMA foreign_key_check') !== null) {
                throw new RuntimeException('Unbound attempt');
            }
            $rows = $db->query('SELECT d.*, a.payload AS attempt FROM declarations d
                LEFT JOIN attempts a USING(mapping_id, mapping_version) ORDER BY d.rowid');
            while ($data = $rows->fetchArray(SQLITE3_ASSOC)) {
                $key = '@' . $data['mapping_id'];
                $row = json_decode($data['payload'], true, 12, JSON_THROW_ON_ERROR);
                $attempt = $data['attempt'] === null ? self::ATTEMPT : json_decode($data['attempt'], true, 12, JSON_THROW_ON_ERROR);
                if ($data['endpoint_version'] !== (isset($attempt['endpointVersion']) ? (int)$attempt['endpointVersion'] : null)
                    || ($row['mappingVersion'] ?? null) !== (string)$data['mapping_version']
                    || array_intersect_key($row, self::ATTEMPT) || array_diff_key($attempt, self::ATTEMPT)
                    || ($data['attempt'] !== null) !== isset($attempt['endpointVersion'])) {
                    throw new RuntimeException('Invalid mapping identity');
                }
                $row += $attempt;
                self::validate($key, $row, $state);
                $state['records'][$key] = $row;
            }
            return $state;
        } finally {
            $db->close();
        }
    }

    /** Called under the operation lock. Keep PF outside this transaction. */
    public function saveMappings(array $state, ?string $resolved = null): array
    {
        $db = $this->open(SQLITE3_OPEN_READWRITE);
        try {
            $db->exec('BEGIN IMMEDIATE');
            $cleanup = !empty($state['policyUnreadable']);
            $current = $this->readGateway($db, $cleanup);
            if ($cleanup && (empty($current['policyUnreadable']) || $state['rules'])) {
                throw new RuntimeException('Policy changed');
            }
            if ($current['revision'] !== $state['revision'] || (int)$state['revision'] === PHP_INT_MAX) {
                throw new RuntimeException('Stale state');
            }
            $state['revision'] = (string)((int)$state['revision'] + 1);
            StaticPolicy::config(self::configuration($state));
            $stmt = $db->prepare('UPDATE gateway SET revision=revision+1, interface=?, max_mappings=?, max_endpoints=?, register_anchors=?');
            $stmt->bindValue(1, $state['interface'], SQLITE3_TEXT);
            $stmt->bindValue(2, $state['maxMappings'], SQLITE3_INTEGER);
            $stmt->bindValue(3, $state['maxEndpoints'], SQLITE3_INTEGER);
            $stmt->bindValue(4, (int)$state['registerAnchors'], SQLITE3_INTEGER);
            $stmt->execute()->finalize();
            if (!$cleanup) {
                $stmt = $db->prepare('UPDATE authorization SET rules=?');
                $stmt->bindValue(1, json_encode($state['rules'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
                $stmt->execute()->finalize();
            }
            if ($current['retiring'] && !$state['retiring']) {
                throw new RuntimeException('Irreversible retirement');
            }
            $removed = array_keys(array_diff_key($current['incidents'], $state['incidents']));
            if ($removed !== ($resolved === null ? [] : [$resolved]) || ($resolved !== null && $this->disabling())) {
                throw new RuntimeException('Cannot remove incidents');
            }
            self::validateOrphans($state['orphans']);
            self::publicIncidents($state['incidents']);
            $stmt = $db->prepare('UPDATE protection SET incidents=?, audit=?, rollback_id=?, emergency=?, retiring=?, orphans=?');
            $stmt->bindValue(1, json_encode($state['incidents'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
            $stmt->bindValue(2, $state['audit'], $state['audit'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(3, $state['rollbackId'], $state['rollbackId'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(4, (int)$state['emergencyDisabled'], SQLITE3_INTEGER);
            $stmt->bindValue(5, (int)$state['retiring'], SQLITE3_INTEGER);
            $stmt->bindValue(6, json_encode($state['orphans'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
            $stmt->execute()->finalize();
            $db->exec('DELETE FROM attempts');
            $db->exec('DELETE FROM declarations');
            $logical = $db->prepare('INSERT INTO declarations (mapping_id, mapping_version, payload, endpoint_version) VALUES(?, ?, ?, ?)');
            $actual = $db->prepare('INSERT INTO attempts VALUES(?, ?, ?)');
            foreach ($state['records'] as $key => $row) {
                self::validate($key, $row, $state);
                $pieces = [array_diff_key($row, self::ATTEMPT)];
                if ($row['endpointVersion'] !== null) {
                    $pieces[] = array_intersect_key($row, self::ATTEMPT);
                }
                foreach ($pieces as $index => $payload) {
                    $stmt = $index ? $actual : $logical;
                    $stmt->reset();
                    $stmt->bindValue(1, $row['entry']['mappingId'], SQLITE3_TEXT);
                    $stmt->bindValue(2, (int)$row['mappingVersion'], SQLITE3_INTEGER);
                    $stmt->bindValue(3, json_encode($payload, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
                    if (!$index) {
                        $stmt->bindValue(4, $row['endpointVersion'], $row['endpointVersion'] === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                    }
                    $stmt->execute()->finalize();
                }
            }
            $db->exec('COMMIT');
        } finally {
            $db->close();
        }
        if ($this->mappings($cleanup) !== $state) {
            throw new RuntimeException('Unconfirmed mappings');
        }
        return $state;
    }

    public function enableAnchors(string $revision): array
    {
        return $this->locked(function ($lock) use ($revision) {
            $state = $this->mappings();
            if ($state['revision'] !== $revision) {
                throw new RuntimeException('Stale revision');
            }
            if (!$state['registerAnchors']) {
                if (self::markers($lock)) {
                    throw new RuntimeException('Unresolved protection');
                }
                $signal = RestoreAudit::latest();
                if ($signal && $signal !== $state['audit']) {
                    $restriction = ['rollbackId' => bin2hex(random_bytes(16)), 'audit' => $signal];
                    syslog(LOG_CRIT, 'External NAT detected configuration restore. Isolate and review gateway.');
                    try {
                        $state = $this->saveMappings(array_replace($state, $restriction));
                    } catch (\Throwable $error) {
                        $raw = json_encode(['rollback' => $restriction], JSON_THROW_ON_ERROR);
                        if (!rewind($lock) || fwrite($lock, $raw) !== strlen($raw) || !fflush($lock)) {
                            syslog(LOG_CRIT, 'External NAT cannot share protection. Isolate immediately.');
                        }
                        throw $error;
                    }
                }
                if ($state['rollbackId'] || $state['incidents'] || $state['retiring'] || $state['emergencyDisabled'] || $this->disabling()) {
                    throw new RuntimeException('Gateway protected');
                }
                $state['registerAnchors'] = true;
                $this->saveMappings($state);
            }
            return $this->snapshot();
        });
    }
}
