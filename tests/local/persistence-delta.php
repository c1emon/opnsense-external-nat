<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$store->locked(static function () use ($store, $dir): array {
    $state = $store->mappings();
    foreach (['a', 'b', 'c'] as $index => $id) {
        $entry = ['mappingId' => $id, 'interface' => 'wan', 'family' => 'IPv4', 'mode' => 'DNAT',
            'protocol' => 'TCP', 'addressType' => 'Static', 'externalAddress' => '10.40.0.' . ($index + 2),
            'externalPort' => 8443, 'targetAddress' => '10.92.0.40', 'targetPort' => 443];
        $state['records']['@' . $id] = ['entry' => $entry, 'baseRevision' => '0', 'mappingVersion' => '1',
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [], 'confirming' => false,
            'endpointVersion' => '2', 'device' => 'vtnet2', 'result' => 'Succeeded', 'appliedAt' => '2026-12-28T03:04:05Z'];
    }
    $state = $store->saveMappings($state);
    $db = new \SQLite3("$dir/state.sqlite", SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    // Persistent triggers observe the separate writer connection used by saveMappings().
    $db->exec('CREATE TABLE writes (event TEXT)');
    foreach (['declarations', 'attempts'] as $table) {
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $action) {
            $row = $action === 'DELETE' ? 'OLD' : 'NEW';
            $db->exec("CREATE TRIGGER log_{$table}_{$action} AFTER $action ON $table
                BEGIN INSERT INTO writes VALUES ('$action $table ' || $row.mapping_id); END");
        }
    }
    $check = static function (array $expected) use ($db): void {
        $rows = $db->query('SELECT event FROM writes ORDER BY rowid');
        $events = [];
        while ($row = $rows->fetchArray(SQLITE3_NUM)) {
            $events[] = $row[0];
        }
        verify($events === $expected, implode(', ', $events));
        $db->exec('DELETE FROM writes');
    };

    $state['records']['@b']['entry']['metadata'] = ['owner' => 'lab'];
    $state = $store->saveMappings($state);
    $check(['UPDATE declarations b']);
    $state['records']['@b']['confirming'] = true;
    $state = $store->saveMappings($state);
    $check(['UPDATE attempts b']);
    $revision = $state['revision'];
    $state = $store->saveMappings($state);
    verify($state['revision'] === (string)((int)$revision + 1));
    $check([]);

    $db->exec("CREATE TRIGGER fail_child AFTER UPDATE ON attempts WHEN NEW.mapping_id = 'b'
        BEGIN SELECT RAISE(ABORT, 'injected child failure'); END");
    $changed = $state;
    $changed['records']['@b']['entry']['metadata']['owner'] = 'changed';
    $changed['records']['@b']['confirming'] = false;
    try {
        $store->saveMappings($changed);
        throw new \LogicException('Child update did not fail');
    } catch (\Exception $error) {
        verify(str_contains($error->getMessage(), 'injected child failure'), $error->getMessage());
    }
    verify($store->mappings() === $state);
    $check([]);
    $db->exec('DROP TRIGGER fail_child');

    unset($state['records']['@b']);
    $state = $store->saveMappings($state);
    verify(array_keys($state['records']) === ['@a', '@c']);
    $check(['DELETE attempts b', 'DELETE declarations b']);
    $state['records'] = array_reverse($state['records'], true);
    $store->saveMappings($state);
    verify($store->mappings()['records'] === $state['records']);
    $db->close();
    return [];
});
