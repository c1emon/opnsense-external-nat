<?php
namespace Clemon\ExternalNat;

use SQLite3;

/** Rebuild the simulator's disposable database from the pre-v10 schema and payload split.
 * Keep this independent of the production schema constants and encoders.
 */
function installLegacy(SQLite3 $target, array $state, int $format): void
{
    verify(in_array($format, [7, 8, 9], true) && ($format === 9 || !$state['sharing']));
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('CREATE TABLE gateway (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            revision INTEGER NOT NULL CHECK (revision >= 0),
            interface TEXT NOT NULL,
            max_mappings INTEGER NOT NULL CHECK (max_mappings >= 0),
            max_endpoints INTEGER NOT NULL CHECK (max_endpoints >= 0),
            register_anchors INTEGER NOT NULL CHECK (register_anchors IN (0, 1))
        ) STRICT');
    $db->exec('CREATE TABLE authorization (id INTEGER PRIMARY KEY CHECK (id = 1), rules TEXT NOT NULL) STRICT');
    $db->exec('CREATE TABLE protection (
            id INTEGER PRIMARY KEY CHECK (id = 1), incidents TEXT NOT NULL, audit TEXT, rollback_id TEXT,
            emergency INTEGER NOT NULL CHECK (emergency IN (0, 1)),
            retiring INTEGER NOT NULL CHECK (retiring IN (0, 1)), orphans TEXT NOT NULL
        ) STRICT');
    $db->exec('CREATE TABLE declarations (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL,
            endpoint_version INTEGER, payload TEXT NOT NULL, UNIQUE(mapping_id, mapping_version)
        ) STRICT');
    $db->exec('CREATE TABLE attempts (
            mapping_id TEXT PRIMARY KEY, mapping_version INTEGER NOT NULL, payload TEXT NOT NULL,
            FOREIGN KEY(mapping_id, mapping_version) REFERENCES declarations(mapping_id, mapping_version)
        ) STRICT');

    $insert = static function (string $table, array $values) use ($db): void {
        $params = implode(',', array_fill(0, count($values), '?'));
        $stmt = $db->prepare("INSERT INTO $table VALUES ($params)");
        foreach ($values as $index => $value) {
            $stmt->bindValue($index + 1, is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value);
        }
        $stmt->execute()->finalize();
    };
    $insert('gateway', [1, $state['revision'], $state['interface'], $state['maxMappings'], $state['maxEndpoints'],
        (int)$state['registerAnchors']]);
    $insert('authorization', [1, $state['rules']]);
    $insert('protection', [1, $state['incidents'], $state['audit'], $state['rollbackId'], (int)$state['emergencyDisabled'],
        (int)$state['retiring'], $state['orphans']]);
    if ($format === 9) {
        $db->exec('CREATE TABLE sharing (id INTEGER PRIMARY KEY CHECK (id = 1), profiles TEXT NOT NULL) STRICT');
        $insert('sharing', [1, $state['sharing']]);
    }
    $fields = array_flip(['endpointVersion', 'device', 'result', 'appliedAt']);
    foreach ($state['records'] as $row) {
        $id = $row['entry']['mappingId'];
        $insert('declarations', [$id, $row['mappingVersion'], $row['endpointVersion'], array_diff_key($row, $fields)]);
        if ($row['endpointVersion'] !== null) {
            $insert('attempts', [$id, $row['mappingVersion'], array_intersect_key($row, $fields)]);
        }
    }
    $db->exec("PRAGMA user_version=$format");
    verify($db->backup($target));
    $db->close();
}
