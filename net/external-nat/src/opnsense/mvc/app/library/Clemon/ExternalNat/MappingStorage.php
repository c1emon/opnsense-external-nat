<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use SQLite3;

/** StateStore owns the schema, lock, revision and SQLite transaction. */
final class MappingStorage
{
    /** Separate result sets preserve both list orders without repeating each declaration. */
    public static function read(SQLite3 $db, array $state): array
    {
        $records = $counts = [];
        $rows = $db->query('SELECT * FROM declarations ORDER BY rowid');
        while ($data = $rows->fetchArray(SQLITE3_ASSOC)) {
            $key = '@' . $data['mapping_id'];
            $declaration = MappingRecord::payload($data['payload']);
            if (($declaration['mappingVersion'] ?? null) !== (string)$data['mapping_version']
                || array_key_exists('attempts', $declaration)) {
                throw new RuntimeException('Invalid declaration identity');
            }
            $records[$key] = $declaration + ['attempts' => []];
            $counts[$key] = $data['attempt_count'];
        }
        $rows = $db->query('SELECT * FROM attempts ORDER BY rowid');
        while ($data = $rows->fetchArray(SQLITE3_ASSOC)) {
            $key = '@' . $data['mapping_id'];
            $attempt = MappingRecord::payload($data['payload']);
            if (($records[$key]['mappingVersion'] ?? null) !== (string)$data['mapping_version']
                || ($attempt['address'] ?? null) !== $data['address']
                || ($attempt['endpointVersion'] ?? null) !== (string)$data['endpoint_version']) {
                throw new RuntimeException('Unbound or mismatched attempt');
            }
            $records[$key]['attempts'][] = $attempt;
        }
        foreach ($records as $key => $declaration) {
            // A missing child must never look like an authorized empty declaration.
            if ($counts[$key] !== count($declaration['attempts'])) {
                throw new RuntimeException('Incomplete attempt set');
            }
            MappingDeclaration::validate($key, $declaration, $state);
        }
        return $records;
    }

    public static function replace(SQLite3 $db, array $state, array $declarations): void
    {
        foreach ($declarations as $key => $declaration) {
            MappingDeclaration::validate($key, $declaration, $state);
        }
        $db->exec('DELETE FROM attempts');
        $db->exec('DELETE FROM declarations');
        $logical = $db->prepare('INSERT INTO declarations VALUES(?, ?, ?, ?)');
        $actual = $db->prepare('INSERT INTO attempts VALUES(?, ?, ?, ?, ?)');
        foreach ($declarations as $declaration) {
            $id = $declaration['entry']['mappingId'];
            $version = (int)$declaration['mappingVersion'];
            $attempts = $declaration['attempts'];
            unset($declaration['attempts']);
            $logical->reset();
            $logical->bindValue(1, $id, SQLITE3_TEXT);
            $logical->bindValue(2, $version, SQLITE3_INTEGER);
            $logical->bindValue(3, count($attempts), SQLITE3_INTEGER);
            $logical->bindValue(4, json_encode($declaration, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
            $logical->execute()->finalize();
            foreach ($attempts as $attempt) {
                $actual->reset();
                $actual->bindValue(1, $id, SQLITE3_TEXT);
                $actual->bindValue(2, $version, SQLITE3_INTEGER);
                $actual->bindValue(3, $attempt['address'], SQLITE3_TEXT);
                $actual->bindValue(4, (int)$attempt['endpointVersion'], SQLITE3_INTEGER);
                $actual->bindValue(5, json_encode($attempt, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
                $actual->execute()->finalize();
            }
        }
    }
}
