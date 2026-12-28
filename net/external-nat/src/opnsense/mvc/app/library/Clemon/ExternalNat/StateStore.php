<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** Local authority. No fallback to XML or to an empty database. */
final class StateStore
{
    public readonly RuntimeHint $hint;
    public readonly AddressStability $stability;
    private const SHARING = 'CREATE TABLE sharing (id INTEGER PRIMARY KEY CHECK (id = 1), profiles TEXT NOT NULL) STRICT';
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
    ];
    private const LEGACY_MAPPING_TABLES = [
        'declarations' => 'CREATE TABLE declarations (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL,
            endpoint_version INTEGER, payload TEXT NOT NULL, UNIQUE(mapping_id, mapping_version)
        ) STRICT',
        'attempts' => 'CREATE TABLE attempts (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL, payload TEXT NOT NULL,
            FOREIGN KEY(mapping_id, mapping_version) REFERENCES declarations(mapping_id, mapping_version)
        ) STRICT',
    ];

    public function __construct(
        private readonly string $directory = '/usr/local/var/external-nat',
        private readonly string $lockFile = '/var/run/external-nat.lock'
    ) {
        $this->hint = new RuntimeHint($lockFile . '.hint');
        $this->stability = new AddressStability($lockFile . '.stability');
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
                self::installSharing($db);
                MappingStorage::install($db);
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
        return array_intersect_key($state, array_flip(['revision', 'interface', 'maxMappings', 'maxEndpoints', 'rules', 'sharing']));
    }

    private static function installSharing(SQLite3 $db): void
    {
        $db->exec(self::SHARING);
        $db->exec("INSERT INTO sharing VALUES (1, '[]')");
    }

    private function readGateway(SQLite3 $db, bool $cleanup = false, ?int &$format = null): array
    {
        $format = $db->querySingle('PRAGMA user_version');
        if (!in_array($format, [7, 8, 9, 10], true) || $db->querySingle('PRAGMA quick_check(1)') !== 'ok') {
            throw new RuntimeException('Invalid state database');
        }
        $mappingTables = $format === 10 ? MappingStorage::TABLES : self::LEGACY_MAPPING_TABLES;
        foreach (self::TABLES + $mappingTables as $name => $ddl) {
            if ($db->querySingle("SELECT sql FROM sqlite_schema WHERE name='$name'") !== $ddl) {
                throw new RuntimeException('Unexpected schema');
            }
        }
        $row = $db->querySingle('SELECT * FROM gateway WHERE id=1', true);
        $rules = $db->querySingle('SELECT rules FROM authorization WHERE id=1');
        if ($db->querySingle("SELECT sql FROM sqlite_schema WHERE name='sharing'") !== ($format >= 9 ? self::SHARING : null)) {
            throw new RuntimeException('Unexpected sharing schema');
        }
        $sharing = $format >= 9 ? $db->querySingle('SELECT profiles FROM sharing WHERE id=1') : '[]';
        if (!$row || !in_array($row['register_anchors'], [0, 1], true)
            || ($row['revision'] === 0 && ($row['register_anchors'] || $row['interface'] !== 'wan'
                || $row['max_mappings'] || $row['max_endpoints'] || $rules !== '[]' || $sharing !== '[]'))) {
            throw new RuntimeException('Invalid gateway record');
        }
        $config = [
            'revision' => (string)$row['revision'], 'interface' => $row['interface'],
            'maxMappings' => $row['max_mappings'], 'maxEndpoints' => $row['max_endpoints'],
        ];
        try {
            $config['rules'] = MappingRequest::decodeList((string)$rules);
            $config['sharing'] = MappingRequest::decodeList((string)$sharing);
            $config = StaticPolicy::decoded($config);
            if ($format === 7) {
                foreach ($config['rules'] as $rule) {
                    if (in_array('Firewall', $rule['modes'], true)) {
                        throw new \InvalidArgumentException('Unexpected v7 authorization');
                    }
                }
            }
        } catch (\JsonException | \InvalidArgumentException $error) {
            if (!$cleanup) {
                throw $error;
            }
            // A broken policy must never be overwritten, grant admission or prevent a verified shrink.
            $config['rules'] = $config['sharing'] = [];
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

    private static function validateOrphans(array $orphans): void
    {
        if (!array_is_list($orphans)) {
            throw new RuntimeException('Invalid orphan list');
        }
        foreach ($orphans as $item) {
            if (!IncidentEvidence::validDeviation($item, null)) {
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
                    && MappingRecord::version($item['mappingVersion'] ?? null) && MappingRecord::version($item['endpointVersion'] ?? null)
                    && is_string($expected['device'] ?? null)
                    && IncidentEvidence::validEndpoint($expected['address'] ?? null, $expected['port'] ?? null)
                    && IncidentEvidence::validEndpoint($expected['target'] ?? null, $expected['targetPort'] ?? null)
                    && IpAddress::family($expected['address']) === IpAddress::family($expected['target']);
                if ((!$orphan && !$associated) || ($orphan && (!IncidentEvidence::validOrphanRule($item)
                        || !array_key_exists('mappingId', $item)
                        || $item['mappingId'] !== null || ($item['mappingVersion'] ?? $item['endpointVersion'] ?? null) !== null))
                    || !is_bool($item['verified'] ?? null) || !is_string($actual['device'] ?? null)
                    || (isset($actual['protocol']) && !in_array($actual['protocol'], MappingEntry::PROTOCOLS, true))
                    || (isset($expected['protocol']) && !in_array($expected['protocol'], MappingEntry::PROTOCOLS, true))
                    || (isset($item['pass']) && ($item['pass']['protocol'] ?? null) !== ($actual['protocol'] ?? null))
                    || !in_array($actual['kind'] ?? null, ['Rdr', 'Filter'], true)
                    || !IncidentEvidence::validEndpoint($actual['destination'] ?? null, $actual['destinationPort'] ?? null)
                    || (isset($actual['family']) && $actual['family'] !== IpAddress::family($actual['destination']))
                    || ($actual['kind'] === 'Rdr' && (!IncidentEvidence::validEndpoint(
                        $actual['translation']['address'] ?? null, $actual['translation']['port'] ?? null
                    ) || IpAddress::family($actual['destination']) !== IpAddress::family($actual['translation']['address'])))) {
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
        foreach ($markers as $key => $change) {
            if (str_starts_with($key, '@')) {
                MappingRecord::validateDeviations($change);
            }
        }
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
                'interface' => $gateway['interface'], 'sharing' => $gateway['sharing'],
                'authorized' => StaticProfile::authorized($gateway['rules']),
            ];
        } finally {
            $db->close();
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
            $state = $this->readGateway($db, $cleanup, $format);
            return $state + ['records' => self::readRecords($db, $state, $format)];
        } finally {
            $db->close();
        }
    }

    private static function readRecords(SQLite3 $db, array $state, int $format): array
    {
        if ($db->querySingle('PRAGMA foreign_key_check') !== null) {
            throw new RuntimeException('Unbound attempt');
        }
        $records = [];
        if ($format === 10) {
            // The P5 executor cannot operate on a subset of a multi-address declaration.
            foreach (MappingStorage::read($db, $state) as $key => $declaration) {
                $records[$key] = MappingDeclaration::toStatic($declaration);
            }
            return $records;
        }
        $rows = $db->query('SELECT d.*, a.payload AS attempt FROM declarations d
            LEFT JOIN attempts a USING(mapping_id, mapping_version) ORDER BY d.rowid');
        while ($data = $rows->fetchArray(SQLITE3_ASSOC)) {
            $key = '@' . $data['mapping_id'];
            $records[$key] = MappingRecord::decode($key, $data, $state, $format);
        }
        return $records;
    }

    /** Called under the operation lock. Keep PF outside this transaction. */
    public function saveMappings(array $state, ?string $resolved = null, bool $cleanupOnly = false): array
    {
        $db = $this->open(SQLITE3_OPEN_READWRITE);
        try {
            $db->exec('BEGIN IMMEDIATE');
            $cleanup = !empty($state['policyUnreadable']);
            $current = $this->readGateway($db, $cleanup, $format);
            if (!isset($state['sharing']) || ($cleanup && empty($current['policyUnreadable']))
                || (($cleanup || $cleanupOnly) && self::configuration($current) !== self::configuration($state))) {
                throw new RuntimeException('Policy changed');
            }
            if ($current['revision'] !== $state['revision'] || (int)$state['revision'] === PHP_INT_MAX) {
                throw new RuntimeException('Stale state');
            }
            // Validate ownership under the original format before migrating. A pure
            // withdrawal must work without installing a new policy or rewriting grants.
            self::readRecords($db, $current, $format);
            $migrating = $format < 10 && !$cleanup && !$cleanupOnly;
            if ($migrating) {
                if ($format < 9) {
                    self::installSharing($db);
                }
                $db->exec('DROP TABLE attempts');
                $db->exec('DROP TABLE declarations');
                MappingStorage::install($db);
                $format = 10;
            }
            $state['revision'] = (string)((int)$state['revision'] + 1);
            StaticPolicy::config(self::configuration($state));
            $stmt = $db->prepare('UPDATE gateway SET revision=revision+1, interface=?, max_mappings=?, max_endpoints=?, register_anchors=?');
            $stmt->bindValue(1, $state['interface'], SQLITE3_TEXT);
            $stmt->bindValue(2, $state['maxMappings'], SQLITE3_INTEGER);
            $stmt->bindValue(3, $state['maxEndpoints'], SQLITE3_INTEGER);
            $stmt->bindValue(4, (int)$state['registerAnchors'], SQLITE3_INTEGER);
            $stmt->execute()->finalize();
            if (!$cleanup && !$cleanupOnly) {
                $stmt = $db->prepare('UPDATE authorization SET rules=?');
                $stmt->bindValue(1, json_encode($state['rules'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
                $stmt->execute()->finalize();
                $stmt = $db->prepare('UPDATE sharing SET profiles=?');
                $stmt->bindValue(1, json_encode($state['sharing'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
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
            if ($format === 10) {
                $declarations = [];
                foreach ($state['records'] as $key => $row) {
                    $declarations[$key] = MappingDeclaration::fromStatic($key, $row, $state);
                }
                MappingStorage::replace($db, $state, $declarations);
            } else {
                self::writeLegacy($db, $state, $format);
            }
            if ($migrating) {
                // Confirm conversion before committing the schema change. The independent
                // post-commit read still covers an uncertain COMMIT on every format.
                $converted = $this->readGateway($db, false, $loaded);
                $converted['records'] = self::readRecords($db, $converted, $loaded);
                if ($loaded !== 10 || !MappingRecord::confirms($converted, $state)) {
                    throw new RuntimeException('Unconfirmed mapping migration');
                }
            }
            $db->exec('COMMIT');
        } finally {
            $db->close();
        }
        $confirmed = $this->mappings($cleanup);
        if (!MappingRecord::confirms($confirmed, $state)) {
            throw new RuntimeException('Unconfirmed mappings');
        }
        return $confirmed;
    }

    /** Pure cleanup remains readable by the installed v7/v8/v9 owner. */
    private static function writeLegacy(SQLite3 $db, array $state, int $format): void
    {
        $db->exec('DELETE FROM attempts');
        $db->exec('DELETE FROM declarations');
        $logical = $db->prepare('INSERT INTO declarations (mapping_id, mapping_version, payload, endpoint_version) VALUES(?, ?, ?, ?)');
        $actual = $db->prepare('INSERT INTO attempts VALUES(?, ?, ?)');
        foreach ($state['records'] as $key => $row) {
            foreach (MappingRecord::encode($key, $row, $state, $format) as $index => $payload) {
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
                        $state = $this->saveMappings(array_replace($state, $restriction), cleanupOnly: true);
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
