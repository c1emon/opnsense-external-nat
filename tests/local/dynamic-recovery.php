<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

InterfaceFacts::$addresses = ['10.40.0.2'];
$dynamic = ['addressTypes' => ['Dynamic']] + rule();
configure($store, $service, ['rules' => [$dynamic]]);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
applyBatch($store, $service, [$op]);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
$key = '@m-a/10.40.0.2';
$original = $store->mappings()['records'][$key];
verify($original['result'] === 'Succeeded' && isset(StaticAnchor::$live[$key]));
// A simple PF disappearance can be repaired with the original successful version.
StaticAnchor::$live = [];
$service->inspectCycle();
verify(isset(StaticAnchor::$live[$key]) && $store->mappings()['records'][$key] === $original);
// Replay a crash after PF loaded, before the successful transaction was recorded.
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
$db->exec("UPDATE attempts SET payload=json_set(payload,'$.result','Pending','$.appliedAt',null)");
verify($db->changes() === 1);
$service = new MappingService(new StateStore($dir, "$dir.lock"));
$service->execute('recover', (object)[]);
$after = $store->mappings()['records'][$key];
verify(!StaticAnchor::$live && $after['result'] === 'Failed' && $after['retry']['failures'] === 1);
$service->inspectCycle();
verify(!StaticAnchor::$live);
$db->exec("UPDATE attempts SET payload=json_set(payload,'$.retry.due',1)");
$service->inspectCycle();
$retry = $store->mappings()['records'][$key];
verify(isset(StaticAnchor::$live[$key]) && $retry['endpointVersion'] > $original['endpointVersion']
    && $retry['mappingVersion'] === $original['mappingVersion'] && !isset($retry['retry']));
// A crash during final confirmation must stop rather than automatically retry.
$db->exec("UPDATE attempts SET payload=json_set(payload,'$.confirming',json('true'))");
$db->close();
$service->execute('recover', (object)[]);
$service->inspectCycle();
verify(!StaticAnchor::$live && $store->mappings()['records']['@m-a']['phase'] === 'Stopped');
