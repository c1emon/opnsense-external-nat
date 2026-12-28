<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// Exercise the v10 tables directly under the store lock. No Dynamic executor is enabled in 5b.
$state = $store->mappings();
$version = $state['revision'];
$entry = ['mappingId' => 'multi', 'interface' => 'wan', 'family' => 'IPv6', 'mode' => 'DNAT',
    'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalAddress' => '', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443];
$empty = ['entry' => $entry, 'baseRevision' => '0', 'mappingVersion' => '1',
    'phase' => 'Active', 'reason' => 'WaitingForAddress', 'attempts' => []];
$a = ['address' => '2606:4700::1', 'endpointVersion' => $version, 'device' => 'vtnet0',
    'result' => 'Succeeded', 'appliedAt' => '2026-12-28T03:04:05Z', 'withdraw' => false,
    'confirming' => false, 'deviations' => []];
$b = ['address' => '2606:4700::2', 'result' => 'Failed', 'appliedAt' => null,
    'retry' => ['due' => 130, 'failures' => 1]] + $a;
$records = static fn(array $attempts) => ['@multi' => array_replace($empty, ['reason' => null, 'attempts' => $attempts])];
$path = "$dir/state.sqlite";
$store->locked(static function () use ($state, $path, $records, $empty, $a, $b): array {
    $db = new \SQLite3($path, SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $db->exec('PRAGMA foreign_keys = ON');
    foreach ([['@multi' => $empty], $records([$a, $b]), $records([$b]), $records([$b, $a])] as $expected) {
        $db->exec('BEGIN IMMEDIATE');
        MappingStorage::replace($db, $state, $expected);
        $db->exec('COMMIT');
        $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $actual = MappingStorage::read($reader, $state);
        $reader->close();
        verify($actual === $expected);
        verify(MappingAttempts::usage($actual) === ['mappings' => 1, 'endpoints' => (int)in_array($a, $expected['@multi']['attempts'], true)]);
    }
    foreach ([
        [$a, $a], [['address' => 'fd92::1'] + $a], [['address' => '10.40.0.2'] + $a],
        [['address' => '2606:4700:0::1'] + $a], [['endpointVersion' => '0'] + $a],
        [['endpointVersion' => '90'] + $a], [['result' => 'Pending'] + $a],
        [['withdraw' => 'yes'] + $a], [['deviations' => [['withdrawal' => 'Pending']]] + $a],
    ] as $bad) {
        rejects(fn() => MappingDeclaration::validate('@multi', $records($bad)['@multi'], $state));
    }
    $v4 = $records([['address' => '10.40.0.2'] + $a, ['address' => '10.40.0.3'] + $a])['@multi'];
    $v4['entry'] = ['family' => 'IPv4', 'targetAddress' => '10.92.0.40'] + $v4['entry'];
    rejects(fn() => MappingDeclaration::validate('@multi', $v4, $state));
    array_pop($v4['attempts']);
    MappingDeclaration::validate('@multi', $v4, $state);

    foreach ([
        "DELETE FROM attempts WHERE address='2606:4700::2'",
        "UPDATE attempts SET address='2606:4700::3' WHERE address='2606:4700::2'",
        'UPDATE attempts SET endpoint_version=1',
        "UPDATE attempts SET payload='{\"withdraw\":true,' || substr(payload, 2)",
        "UPDATE attempts SET payload=json_set(payload, '$.deviations', json('{}'))",
        "UPDATE declarations SET payload=json_set(payload, '$.attempts', json('[]'))",
    ] as $tamper) {
        $db->exec('BEGIN IMMEDIATE');
        $db->exec($tamper);
        verify($db->changes() > 0);
        rejects(fn() => MappingStorage::read($db, $state));
        $db->exec('ROLLBACK');
    }
    $db->close();
    return [];
});
// Even a valid set must not be silently flattened or overwritten by a legacy caller.
rejects(fn() => $store->mappings(true));
rejects(fn() => $store->locked(fn() => $store->saveMappings($state)));
$reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
verify(MappingStorage::read($reader, $state)['@multi']['attempts'] === [$b, $a]);
verify($reader->querySingle('SELECT revision FROM gateway') === (int)$version && !StaticAnchor::$live);
$reader->close();
