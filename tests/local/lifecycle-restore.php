<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
applyBatch($store, $service, [$op]);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
$before = $store->mappings();
$key = '@m-a/10.40.0.2';
verify($before['records'][$key]['result'] === 'Succeeded' && isset(StaticAnchor::$live[$key]));
$root = "$dir-offline";
verify(mkdir($root, 0700));
$src = "$root/source";
$dest = "$root/staged";
$meta = LifecycleBackup::create($store, $src);
$hash = hash_file('sha256', "$src/state.sqlite");
rejects(fn() => LifecycleRestore::prepare($src, "$src/nested", $meta['revision']));
verify(LifecycleBackup::verify($src) === $meta);
rejects(fn() => LifecycleRestore::resetEvidence($store, $meta['revision']));
rejects(fn() => LifecycleRestore::prepare($src, $dest, '0'));
verify(!file_exists($dest));
$result = LifecycleRestore::prepare($src, $dest, $meta['revision']);
verify(!$result['installed'] && $result['emergencyDisabled'] && !$result['retiring']);
verify($result['revision'] === (string)((int)$meta['revision'] + 1));
rejects(fn() => LifecycleRestore::prepare($src, $dest, $meta['revision']));
verify(hash_file('sha256', "$src/state.sqlite") === $hash);
verify($store->mappings() === $before && isset(StaticAnchor::$live[$key]));
$restored = simulatedStore("$dest/ready");
$after = $restored->mappings();
verify($after['emergencyDisabled'] && $after['records']['@m-a']['reset'] === true);
verify($after['records'][$key]['phase'] === 'Stopped' && $after['records'][$key]['withdraw']);
verify($after['records'][$key]['endpointVersion'] === $before['records'][$key]['endpointVersion']);
// A full-machine restore can revive previous device files even when the database is stopped.
foreach (['stability', 'hint', 'evidence'] as $suffix) {
    verify(file_put_contents("$dest/ready.lock.$suffix", 'previous') === 8);
}
rejects(fn() => LifecycleRestore::resetEvidence($restored, $meta['revision']));
verify(LifecycleRestore::resetEvidence($restored, $after['revision'])['evidenceReset']);
foreach (['stability', 'hint', 'evidence'] as $suffix) {
    verify(!file_exists("$dest/ready.lock.$suffix"));
}
// Simulate startup with an old rule still present. Only the isolated copy may change.
(new MappingService($restored))->inspectCycle();
verify(!StaticAnchor::$live && $restored->mappings()['emergencyDisabled']);
verify($store->mappings() === $before);

// Historical mid-batch copies can include an unconfirmed attempt. Never infer success or replay it.
foreach (['Pending', 'confirming'] as $phase) {
    $oldCopy = "$root/$phase";
    LifecycleBackup::stage($src, $oldCopy);
    $db = new \SQLite3("$oldCopy/state.sqlite", SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $fields = $phase === 'Pending' ? "'$.result','Pending','$.appliedAt',null" : "'$.confirming',json('true')";
    $db->exec("UPDATE attempts SET payload=json_set(payload,$fields)");
    verify($db->changes() === 1 && $db->close());
    LifecycleRestore::prepare($oldCopy, "$oldCopy-work", $meta['revision']);
    $rows = simulatedStore("$oldCopy-work/ready")->mappings()['records'];
    verify(count($rows) === 2 && $rows[$key]['phase'] === 'Stopped' && $rows[$key]['withdraw']);
    verify($rows[$key]['endpointVersion'] === $before['records'][$key]['endpointVersion']);
    verify($phase === 'Pending' ? $rows[$key]['result'] === 'Pending' : $rows[$key]['confirming']);
}

$state = $before;
$state['retiring'] = true;
$state['records']['@m-a']['phase'] = 'Deleting';
$state['records'][$key]['withdraw'] = true;
DynamicRows::sync($state['records']);
$state = $store->saveMappings($state);
$copy = LifecycleBackup::create($store, "$root/retired");
$result = LifecycleRestore::prepare("$root/retired", "$root/retired-work", $copy['revision']);
$old = simulatedStore("$root/retired-work/ready")->mappings();
verify($old['retiring'] && $old['emergencyDisabled'] && $old['records']['@m-a']['phase'] === 'Deleting');
echo "Offline restore preserves deletion and retirement, stops active entries and invalidates stability\n";
