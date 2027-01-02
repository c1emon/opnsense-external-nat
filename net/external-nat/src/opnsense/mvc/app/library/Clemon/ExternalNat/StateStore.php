<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** Local authority. No fallback to XML or to an empty database. */
final class StateStore
{
    public readonly RuntimeHint $hint;
    public readonly string $evidenceFile;
    public readonly AddressStability $stability;
    private const SCHEMA_VERSION = 11;
    private const LOCK_WAIT_NS = 500_000_000;
    private const LOCK_POLL_US = 50_000;
    private const TABLES = [
        'gateway' => 'CREATE TABLE gateway (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            revision INTEGER NOT NULL CHECK (revision >= 0),
            interface TEXT NOT NULL,
            max_mappings INTEGER NOT NULL CHECK (max_mappings >= 0),
            max_endpoints INTEGER NOT NULL CHECK (max_endpoints >= 0),
            stability_seconds INTEGER NOT NULL CHECK (stability_seconds BETWEEN 1 AND 86400),
            inspection_minutes INTEGER NOT NULL CHECK (inspection_minutes BETWEEN 1 AND 1440),
            register_anchors INTEGER NOT NULL CHECK (register_anchors IN (0, 1))
        ) STRICT',
        'authorization' => 'CREATE TABLE authorization (id INTEGER PRIMARY KEY CHECK (id = 1), rules TEXT NOT NULL) STRICT',
        'protection' => 'CREATE TABLE protection (
            id INTEGER PRIMARY KEY CHECK (id = 1), incidents TEXT NOT NULL, audit TEXT, rollback_id TEXT,
            emergency INTEGER NOT NULL CHECK (emergency IN (0, 1)),
            retiring INTEGER NOT NULL CHECK (retiring IN (0, 1)), orphans TEXT NOT NULL
        ) STRICT',
        'sharing' => 'CREATE TABLE sharing (id INTEGER PRIMARY KEY CHECK (id = 1), profiles TEXT NOT NULL) STRICT',
        'declarations' => 'CREATE TABLE declarations (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL,
            attempt_count INTEGER NOT NULL CHECK (attempt_count >= 0), payload TEXT NOT NULL,
            UNIQUE(mapping_id, mapping_version)
        ) STRICT',
        'attempts' => 'CREATE TABLE attempts (
            mapping_id TEXT NOT NULL, mapping_version INTEGER NOT NULL,
            address TEXT NOT NULL, endpoint_version INTEGER NOT NULL, payload TEXT NOT NULL,
            PRIMARY KEY(mapping_id, mapping_version, address, endpoint_version),
            FOREIGN KEY(mapping_id, mapping_version) REFERENCES declarations(mapping_id, mapping_version)
        ) STRICT',
    ];

    public function __construct(
        private readonly string $directory = '/usr/local/var/external-nat',
        private readonly string $lockFile = '/var/run/external-nat.lock',
        private readonly string $filterFile = FilterLock::PATH
    ) {
        $this->hint = new RuntimeHint($lockFile . '.hint');
        $this->evidenceFile = $lockFile . '.evidence';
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
                throw new StorageUnavailable('Missing or unsafe state storage');
            }
        }

        try {
            $db = new SQLite3($file, $flags);
        } catch (\SQLite3Exception $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new StorageUnavailable('Cannot open state storage', previous: $error);
        }
        $db->enableExceptions(true);
        $db->busyTimeout(500);
        $db->exec('PRAGMA foreign_keys = ON');
        if ($flags & SQLITE3_OPEN_READWRITE) {
            $db->exec('PRAGMA synchronous = EXTRA');
        }
        return $db;
    }

    /** Live callers must hold the operation lock. Never open WAL or replay a journal during verification. */
    public function backupSource(): SQLite3
    {
        clearstatcache(true);
        $file = $this->directory . '/state.sqlite';
        if (is_link($this->directory) || !is_dir($this->directory)
            || fileowner($this->directory) !== 0 || fileperms($this->directory) !== 0040700
            || scandir($this->directory) !== ['.', '..', 'state.sqlite']
            || is_link($file) || !is_file($file) || lstat($file)['nlink'] !== 1
            || fileowner($file) !== 0 || fileperms($file) !== 0100600
            || file_get_contents($file, false, null, 18, 2) !== "\x01\x01") {
            throw new RuntimeException('Expected standalone rollback-mode database');
        }
        $db = $this->open(SQLITE3_OPEN_READONLY);
        $db->exec('PRAGMA query_only = ON');
        $db->exec('PRAGMA trusted_schema = OFF');
        // readGateway checks each exact table definition. Reject all additional schema objects.
        if ($db->querySingle("SELECT count(*) FROM sqlite_schema WHERE type != 'index' OR sql IS NOT NULL")
            !== count(self::TABLES) || $db->querySingle('PRAGMA integrity_check') !== 'ok') {
            throw new RuntimeException('Invalid backup database');
        }
        self::readDeclarations($db, $this->readGateway($db));
        return $db;
    }

    public function disabling(): bool
    {
        $file = $this->lockFile . '.disable';
        clearstatcache(true, $file);
        return file_exists($file) || is_link($file);
    }

    /** Core's exclusive filter lock excludes marker writers, but a snapshot may hold the operation lock. */
    public function registerBlocked(): bool
    {
        clearstatcache(true, $this->lockFile);
        $stat = @lstat($this->lockFile);
        if (!$stat) {
            // Before the first operation the file may not exist. Never create it in a firewall hook.
            $names = @scandir(dirname($this->lockFile), SCANDIR_SORT_NONE);
            return $names === false || in_array(basename($this->lockFile), $names, true);
        }
        // A partial handoff (even a single NUL) blocks registration until recovery clears it.
        return $stat['mode'] !== 0100600 || $stat['uid'] !== 0 || $stat['nlink'] !== 1 || $stat['size'] !== 0;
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
            InspectionWorker::notify();
        }
    }

    public function consumeDisable(): void
    {
        if ($this->disabling() && !@unlink($this->lockFile . '.disable')) {
            syslog(LOG_CRIT, 'External NAT cannot consume disable request. Verify isolation.');
        }
    }

    public function awaitFilter(int $waitMs): void
    {
        FilterLock::awaitIdle($this->filterFile, $waitMs);
    }

    public function firewallLocked(callable $operation, bool $waitForRead = false, ?InspectionAttempt $attempt = null): array
    {
        return $this->withLocks($operation, true, $waitForRead, $attempt);
    }

    public function locked(callable $operation, bool $waitForRead = false, ?InspectionAttempt $attempt = null): array
    {
        return $this->withLocks($operation, false, $waitForRead, $attempt);
    }

    /** Only acquisition can retry. Never retain the system lock during a sleep or replay a callback. */
    private function withLocks(callable $operation, bool $firewall, bool $waitForRead, ?InspectionAttempt $attempt): array
    {
        $mask = umask(0077);
        try {
            $start = $waitForRead || $attempt !== null ? hrtime(true) : null;
            $deadline = $start === null ? null : $start + max(0, self::LOCK_WAIT_NS - ($attempt->acquisitionNs ?? 0));
            try {
                [$lock, $filter] = $this->acquireLocks($firewall, $deadline, $attempt);
            } finally {
                if ($attempt !== null) {
                    $attempt->acquisitionNs += hrtime(true) - $start;
                }
            }
            return $firewall ? $operation($lock, $filter) : $operation($lock);
        } finally {
            // Close only our copies. A child pfctl may still hold both descriptors.
            if (isset($lock) && is_resource($lock)) {
                fclose($lock);
            }
            if (isset($filter) && is_resource($filter)) {
                fclose($filter);
            }
            umask($mask);
        }
    }

    private function acquireLocks(bool $firewall, ?int $deadline, ?InspectionAttempt $attempt): array
    {
        while (true) {
            $filter = $lock = null;
            try {
                $filter = $firewall ? FilterLock::acquire($this->filterFile) : null;
                // Keep the same inode for all waiters. Never truncate the handoff markers.
                $lock = @fopen($this->lockFile, 'c+e');
                if ($lock === false) {
                    throw new StorageUnavailable('Cannot open state lock');
                }
                $busy = 0;
                if (!@flock($lock, LOCK_EX | LOCK_NB, $busy)) {
                    throw $busy === 1 ? new StateBusy('State operation unavailable')
                        : new StorageUnavailable('Cannot acquire state lock');
                }
                return [$lock, $filter];
            } catch (\Throwable $error) {
                if (is_resource($lock)) {
                    fclose($lock);
                }
                if (is_resource($filter)) {
                    fclose($filter);
                }
                if ($deadline === null || !($error instanceof StateBusy || $error instanceof FilterBusy)) {
                    throw $error;
                }
                $remaining = $deadline - hrtime(true);
                if ($remaining <= 0) {
                    throw $error;
                }
                if ($attempt !== null) {
                    ++$attempt->sleeps;
                }
                usleep(min(self::LOCK_POLL_US, (int)ceil($remaining / 1000)));
                if (hrtime(true) >= $deadline) {
                    throw $error;
                }
            }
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
                $db->exec("INSERT INTO gateway VALUES (1, 0, 'wan', 0, 0, 60, 1, 0)");
                $db->exec("INSERT INTO authorization VALUES (1, '[]')");
                $db->exec("INSERT INTO protection VALUES (1, '[]', NULL, NULL, 0, 0, '[]')");
                $db->exec("INSERT INTO sharing VALUES (1, '[]')");
                $db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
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
        return array_intersect_key($state, array_flip(['revision', 'interface', 'maxMappings', 'maxEndpoints', 'stabilitySeconds', 'inspectionMinutes', 'rules', 'sharing']));
    }

    private function readGateway(SQLite3 $db, bool $cleanup = false): array
    {
        try {
            return $this->decodeGateway($db, $cleanup);
        } catch (\SQLite3Exception $error) {
            throw $error;
        } catch (\JsonException | \InvalidArgumentException | RuntimeException $error) {
            throw new StateInvalid('Invalid stored gateway', previous: $error);
        }
    }

    private function decodeGateway(SQLite3 $db, bool $cleanup): array
    {
        if ($db->querySingle('PRAGMA user_version') !== self::SCHEMA_VERSION || $db->querySingle('PRAGMA quick_check(1)') !== 'ok') {
            throw new RuntimeException('Invalid state database');
        }
        foreach (self::TABLES as $name => $ddl) {
            if ($db->querySingle("SELECT sql FROM sqlite_schema WHERE name='$name'") !== $ddl) {
                throw new RuntimeException('Unexpected schema');
            }
        }
        $row = $db->querySingle('SELECT * FROM gateway WHERE id=1', true);
        $rules = $db->querySingle('SELECT rules FROM authorization WHERE id=1');
        $sharing = $db->querySingle('SELECT profiles FROM sharing WHERE id=1');
        if (!$row || !in_array($row['register_anchors'], [0, 1], true)
            || ($row['revision'] === 0 && ($row['register_anchors'] || $row['interface'] !== 'wan'
                || $row['stability_seconds'] !== 60 || $row['inspection_minutes'] !== 1
                || $row['max_mappings'] || $row['max_endpoints'] || $rules !== '[]' || $sharing !== '[]'))) {
            throw new RuntimeException('Invalid gateway record');
        }
        $config = [
            'revision' => (string)$row['revision'], 'interface' => $row['interface'],
            'maxMappings' => $row['max_mappings'], 'maxEndpoints' => $row['max_endpoints'],
            'stabilitySeconds' => $row['stability_seconds'], 'inspectionMinutes' => $row['inspection_minutes'],
        ];
        try {
            $config['rules'] = MappingRequest::decodeList((string)$rules);
            $config['sharing'] = MappingRequest::decodeList((string)$sharing);
            $config = StaticPolicy::decoded($config);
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
                || empty($event['items']) || !is_array($event['items']) || !array_is_list($event['items'])) {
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
                    && in_array($expected['protocol'] ?? null, MappingEntry::PROTOCOLS, true)
                    && IncidentEvidence::validEndpoint($expected['address'] ?? null, $expected['port'] ?? null)
                    && IncidentEvidence::validEndpoint($expected['target'] ?? null, $expected['targetPort'] ?? null)
                    && IpAddress::family($expected['address']) === IpAddress::family($expected['target']);
                if ((!$orphan && !$associated) || ($orphan && (!IncidentEvidence::validOrphanRule($item)
                        || !array_key_exists('mappingId', $item)
                        || $item['mappingId'] !== null || ($item['mappingVersion'] ?? $item['endpointVersion'] ?? null) !== null))
                    || !is_bool($item['verified'] ?? null) || !is_string($actual['device'] ?? null)
                    || !in_array($actual['protocol'] ?? null, MappingEntry::PROTOCOLS, true)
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

    public static function markers($lock, ?array $records = null): array
    {
        $markers = self::markersForStopEvidence($lock);
        if (!self::validRollbackMarker($markers)) {
            if ($records !== null && self::otherMarkersResolved($markers, $records)) {
                throw new InvalidRollbackMarker('Invalid rollback marker');
            }
            throw new StateInvalid('Invalid protection markers');
        }
        return $markers;
    }

    /** Never let a rollback error bypass an incomplete or unbound stop during recovery. */
    private static function otherMarkersResolved(array $markers, array $records): bool
    {
        unset($markers['rollback']);
        foreach ($markers as $key => $change) {
            if (in_array($key, ['incidents', 'orphans'], true) && is_array($change)) {
                continue; // Evidence was validated when decoding the handoff.
            }
            $row = $records[$key] ?? null;
            if (!$row || !is_array($change) || count($change) !== 5 || !MappingRecord::matchesMarker($row, $change)
                || !array_key_exists('reason', $change) || ($change['reason'] !== null && !is_string($change['reason']))) {
                return false;
            }
            // An exiting Dynamic address inherits its still-active parent's phase.
            $exiting = isset($row['parent']) && $row['withdraw'] && !empty($row['exiting']) && $row['phase'] === 'Active';
            $phase = $change['phase'] ?? null;
            if (!in_array($phase, ['Stopped', 'Paused', 'Deleting'], true) && !($exiting && $phase === 'Active')) {
                return false;
            }
        }
        return true;
    }

    public static function validRollbackMarker(array $markers): bool
    {
        if (!array_key_exists('rollback', $markers)) {
            return true;
        }
        // Recovery merges this restriction into state. Only the two restore fields may be replaced.
        $rollback = $markers['rollback'];
        return is_array($rollback) && count($rollback) === 2
            && is_string($rollback['audit'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $rollback['audit'])
            && is_string($rollback['rollbackId'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $rollback['rollbackId']);
    }

    /** Only for merging stop evidence. Preserve an opaque rollback during emergency withdrawal. */
    public static function markersForStopEvidence($lock): array
    {
        $raw = stream_get_contents($lock, -1, 0);
        if ($raw === false) {
            throw new StorageUnavailable('Cannot read protection markers');
        }
        // A failed handoff is not an empty one. Never recover from a truncated payload.
        if (str_ends_with($raw, "\0")) {
            return ['incomplete' => true];
        }
        try {
            $markers = $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($markers)) {
                throw new RuntimeException('Invalid protection markers');
            }
            self::validateOrphans($markers['orphans'] ?? []);
            self::publicIncidents($markers['incidents'] ?? []);
            foreach ($markers as $key => $change) {
                if (str_starts_with($key, '@')) {
                    MappingRecord::validateDeviations($change);
                }
            }
        } catch (\JsonException | RuntimeException | \TypeError $error) {
            throw new StateInvalid('Invalid protection markers', previous: $error);
        }
        return $markers;
    }

    /** Before firewall generation, let SQLite roll back a hot journal under its own locks. */
    public function recoverStorage(?InspectionAttempt $attempt = null): array
    {
        return $this->locked(function () {
            $db = $this->open(SQLITE3_OPEN_READWRITE);
            try {
                $this->readGateway($db, true);
            } finally {
                $db->close();
            }
            return $this->mappings(true);
        }, attempt: $attempt);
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
                'stabilitySeconds' => $gateway['stabilitySeconds'], 'inspectionMinutes' => $gateway['inspectionMinutes'],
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
            $state = $this->readGateway($db, $cleanup);
            return $state + ['records' => DynamicRows::expand(self::readDeclarations($db, $state))];
        } finally {
            $db->close();
        }
    }

    private static function readDeclarations(SQLite3 $db, array $state): array
    {
        if ($db->querySingle('PRAGMA foreign_key_check') !== null) {
            throw new StateInvalid('Unbound attempt');
        }
        try {
            return MappingStorage::read($db, $state);
        } catch (\SQLite3Exception $error) {
            throw $error;
        } catch (\JsonException | \InvalidArgumentException | RuntimeException $error) {
            throw new StateInvalid('Invalid stored declarations', previous: $error);
        }
    }

    /** Called under the operation lock. Keep PF outside this transaction. */
    public function saveMappings(array $state, ?string $resolved = null, bool $cleanupOnly = false): array
    {
        $db = $this->open(SQLITE3_OPEN_READWRITE);
        try {
            $db->exec('BEGIN IMMEDIATE');
            $cleanup = !empty($state['policyUnreadable']);
            $current = $this->readGateway($db, $cleanup);
            if (!isset($state['sharing']) || ($cleanup && empty($current['policyUnreadable']))
                || (($cleanup || $cleanupOnly) && self::configuration($current) !== self::configuration($state))) {
                throw new RuntimeException('Policy changed');
            }
            if ($current['revision'] !== $state['revision'] || (int)$state['revision'] === PHP_INT_MAX) {
                throw new RuntimeException('Stale state');
            }
            // Never overwrite invalid ownership, even with an intact caller snapshot.
            $previous = self::readDeclarations($db, $current);
            $state['revision'] = (string)((int)$state['revision'] + 1);
            StaticPolicy::validateTiming($state);
            StaticPolicy::config(self::configuration($state));
            if ($current['stabilitySeconds'] !== $state['stabilitySeconds']
                || $current['inspectionMinutes'] !== $state['inspectionMinutes']) {
                // Invalidate before commit so a crash or reverting settings cannot revive old evidence.
                $this->stability->invalidate();
                foreach ($state['records'] as $key => $row) {
                    if (isset($row['reset'])) {
                        $state['records'][$key]['reset'] = true;
                    }
                }
            }
            $stmt = $db->prepare('UPDATE gateway SET revision=revision+1, interface=?, max_mappings=?, max_endpoints=?,
                register_anchors=?, stability_seconds=?, inspection_minutes=?');
            $stmt->bindValue(1, $state['interface'], SQLITE3_TEXT);
            $stmt->bindValue(2, $state['maxMappings'], SQLITE3_INTEGER);
            $stmt->bindValue(3, $state['maxEndpoints'], SQLITE3_INTEGER);
            $stmt->bindValue(4, (int)$state['registerAnchors'], SQLITE3_INTEGER);
            $stmt->bindValue(5, $state['stabilitySeconds'], SQLITE3_INTEGER);
            $stmt->bindValue(6, $state['inspectionMinutes'], SQLITE3_INTEGER);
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
            DynamicRows::sync($state['records']);
            $declarations = DynamicRows::collapse($state['records'], $state);
            MappingStorage::writeChanges($db, $state, $previous, $declarations);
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

    public function enableAnchors(string $revision, ?callable $available = null): array
    {
        return $this->firewallLocked(function ($lock) use ($revision, $available) {
            $state = $this->mappings();
            if ($state['revision'] !== $revision) {
                throw new PolicyConflict('StaleRevision', 'Stale revision');
            }
            if (!$state['registerAnchors']) {
                if ($available && !$available()) {
                    throw new PolicyConflict('AnchorOccupied', 'External NAT anchor already present. Check ownership.');
                }
                if (self::markers($lock)) {
                    throw new PolicyConflict('GatewayProtected', 'Unresolved protection');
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
                    throw new PolicyConflict('GatewayProtected', 'Gateway protected');
                }
                $state['registerAnchors'] = true;
                $this->saveMappings($state);
            }
            return $this->snapshot();
        });
    }
}
