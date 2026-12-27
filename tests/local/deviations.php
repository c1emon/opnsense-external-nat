<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';
applyBatch($store, $service, [example('create-delete')[1]->request->body->upsert[0]]);
$state = $store->mappings();
$row = $state['records']['@m-a'];
$rdr = ['address' => '10.40.0.3', 'endpointVersion' => $row['endpointVersion'], 'protocol' => 'TCP',
    'externalPort' => 9443, 'targetAddress' => '10.50.0.99', 'targetPort' => 443, 'withdrawal' => 'Pending'];
$filter = ['address' => null, 'externalPort' => null, 'withdrawal' => 'Verified'] + $rdr;
$write = function ($items) use ($store, $state) {
    $state['records']['@m-a']['deviations'] = $items;
    return $store->locked(fn() => $store->saveMappings($state));
};
$partial = array_intersect_key($rdr, array_flip(['endpointVersion', 'withdrawal']));
foreach ([$partial, ['address' => null] + $rdr, ['externalPort' => null] + $rdr,
    ['protocol' => 'SCTP'] + $rdr, ['externalPort' => '9443'] + $rdr, ['targetPort' => 65536] + $filter,
    ['targetAddress' => 'invalid'] + $filter, ['endpointVersion' => '0'] + $rdr,
    ['withdrawal' => 'Done'] + $rdr, ['extra' => true] + $rdr] as $bad) {
    rejects(fn() => $write([$bad]));
}
verify($store->mappings() === $state);
$saved = $write([$rdr, $filter]);
verify($saved['records']['@m-a']['deviations'] === [$rdr, $filter]);
$orphan = ['endpointVersion' => null, 'withdrawal' => 'Unknown'] + $filter;
verify(IncidentEvidence::validDeviation($orphan, null));
verify(!IncidentEvidence::validDeviation(['withdrawal' => 'Pending'] + $orphan, null));
verify(!IncidentEvidence::validDeviation($filter, null));

// A stop marker may override stored evidence only for the same mapping and attempt.
$change = ['phase' => 'Stopped', 'reason' => 'PortViolation', 'deviations' => [$filter]] + MappingRecovery::restriction($row);
$setMarker = fn($item) => file_put_contents("$dir.lock", json_encode(['@m-a' => $item], JSON_THROW_ON_ERROR));
$setMarker(['deviations' => [$partial]] + $change);
rejects(fn() => $service->execute('mappings', (object)[]));
$setMarker($change);
verify($service->execute('mappings', (object)[])['mappings'][0]['deviations'] === [$filter]);
$writes = StaticAnchor::$writes;
foreach (['mappingVersion', 'endpointVersion'] as $field) {
    $other = $change;
    $other[$field] = (string)((int)$row[$field] + 1);
    $other['deviations'][0]['endpointVersion'] = $other['endpointVersion'];
    $setMarker($other);
    foreach (['mappings', 'observe'] as $action) {
        $view = $service->execute($action, (object)[]);
        verify($view['mappings'][0]['deviations'] === [$rdr, $filter]);
        verify(!in_array('PortViolation', $view['mappings'][0]['reasons'], true));
        verify(!$view['protection']['complete'] && !$view['coverage']['runtime'] && $view['risks']);
    }
    rejects(fn() => $service->execute('recover', (object)[]));
    verify($store->mappings() === $saved && StaticAnchor::$writes === $writes);
}
file_put_contents("$dir.lock", '');

// Inject a truncated deviation directly into the disposable SQLite database.
$db = new \SQLite3("$dir/state.sqlite", SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$payload = json_decode($db->querySingle("SELECT payload FROM declarations WHERE mapping_id='m-a'"), true, 12, JSON_THROW_ON_ERROR);
$payload['deviations'] = [$partial];
$stmt = $db->prepare("UPDATE declarations SET payload=? WHERE mapping_id='m-a'");
$stmt->bindValue(1, json_encode($payload, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
$stmt->execute()->finalize();
verify($db->changes() === 1);
$db->close();
$writes = StaticAnchor::$writes;
rejects(fn() => $store->mappings());
rejects(fn() => $service->execute('observe', (object)[]));
verify(StaticAnchor::$writes === $writes);
