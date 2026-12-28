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

    /** Both snapshots belong to the same IMMEDIATE transaction. Validate before the first deletion. */
    public static function writeChanges(SQLite3 $db, array $state, array $previous, array $declarations): void
    {
        foreach ($declarations as $key => $declaration) {
            MappingDeclaration::validate($key, $declaration, $state);
        }
        $keep = self::retained($previous, $declarations);
        $remove = $db->prepare('DELETE FROM declarations WHERE mapping_id=?');
        $clear = $db->prepare('DELETE FROM attempts WHERE mapping_id=?');
        foreach (array_diff_key($previous, $keep) as $old) {
            $id = $old['entry']['mappingId'];
            self::write($clear, $id);
            self::write($remove, $id);
        }

        $insert = $db->prepare('INSERT INTO declarations VALUES(?, ?, ?, ?)');
        $update = $db->prepare('UPDATE declarations SET mapping_version=?2, attempt_count=?3, payload=?4 WHERE mapping_id=?1');
        $add = $db->prepare('INSERT INTO attempts VALUES(?, ?, ?, ?, ?)');
        $change = $db->prepare('UPDATE attempts SET endpoint_version=?4, payload=?5
            WHERE mapping_id=?1 AND mapping_version=?2 AND address=?3');
        $drop = $db->prepare('DELETE FROM attempts WHERE mapping_id=? AND mapping_version=? AND address=?');
        foreach ($declarations as $key => $declaration) {
            $old = $keep[$key] ?? null;
            if ($old === $declaration) {
                continue;
            }
            $id = $declaration['entry']['mappingId'];
            $version = (int)$declaration['mappingVersion'];
            $attempts = array_column($declaration['attempts'], null, 'address');
            $prior = array_column($old['attempts'] ?? [], null, 'address');
            $countChanged = count($prior) !== count($attempts);
            if ($old && $old['mappingVersion'] !== $declaration['mappingVersion']) {
                // The parent version is part of the foreign key. No old child may survive it.
                self::write($clear, $id);
                $prior = [];
            }
            unset($declaration['attempts'], $old['attempts']);
            if (!$old || $countChanged || !self::sameFields($old, $declaration)) {
                self::write($old ? $update : $insert, $id, $version, count($attempts),
                    json_encode($declaration, JSON_THROW_ON_ERROR));
            }
            $retained = self::retained($prior, $attempts);
            foreach (array_diff_key($prior, $retained) as $attempt) {
                self::write($drop, $id, $version, $attempt['address']);
            }
            foreach ($attempts as $address => $attempt) {
                if (isset($retained[$address]) && self::sameFields($retained[$address], $attempt)) {
                    continue;
                }
                self::write(isset($retained[$address]) ? $change : $add, $id, $version, $address,
                    (int)$attempt['endpointVersion'], json_encode($attempt, JSON_THROW_ON_ERROR));
            }
        }
    }

    /** Reads use rowid order. Keep the longest target prefix already in relative order, append the rest. */
    private static function retained(array $before, array $after): array
    {
        $keys = array_keys($after);
        $kept = [];
        foreach ($before as $key => $row) {
            if ($key === ($keys[count($kept)] ?? null)) {
                $kept[$key] = $row;
            }
        }
        return $kept;
    }

    /** Like MappingRecord::confirms, ignore only top-level field order, never types or nested order. */
    private static function sameFields(array $old, array $new): bool
    {
        if ($old === $new) {
            return true;
        }
        ksort($old, SORT_STRING);
        ksort($new, SORT_STRING);
        return $old === $new;
    }

    private static function write(\SQLite3Stmt $statement, int|string ...$values): void
    {
        $statement->reset();
        foreach ($values as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $statement->execute()->finalize();
    }
}
