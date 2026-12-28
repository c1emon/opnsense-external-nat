<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
$state = $store->mappings();
$original = $state['records']['@m-a'];
verify(!$original['confirming'] && $original['result'] === 'Succeeded');
$state['records']['@m-a']['confirming'] = true;
$store->locked(fn() => $store->saveMappings($state));
$service = new MappingService($store);
verify($service->execute('mappings', (object)[])['risks'] !== []);
$service->execute('observe', (object)[]);
$row = $store->mappings()['records']['@m-a'];
verify($row === array_replace($original, ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked']));
verify(!StaticAnchor::$live);
applyBatch($store, $service, [], ['m-a']);

// Reject only the release transaction. The previous committed success must survive.
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER fail_release BEFORE INSERT ON attempts
    WHEN json_extract(NEW.payload, '$.confirming') = 0
    AND (SELECT json_extract(payload, '$.phase') FROM declarations WHERE mapping_id=NEW.mapping_id) = 'Active'
    AND (SELECT revision FROM gateway) > NEW.endpoint_version + 1
    BEGIN SELECT RAISE(ABORT, 'release'); END");
applyBatch($store, $service, [$op]);
$db->close();
$row = $store->mappings()['records']['@m-a'];
verify($row['phase'] === 'Stopped' && !$row['withdraw'] && !$row['confirming']
    && $row['result'] === 'Succeeded' && $row['appliedAt'] && !StaticAnchor::$live);
echo "Interrupted and aborted confirmation preserved successful history and revoked PF\n";
