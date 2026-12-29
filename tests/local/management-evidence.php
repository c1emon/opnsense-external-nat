<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/sharing.php';

function unlink(string $path): bool
{
    return $path !== ($GLOBALS['preserveEvidence'] ?? null) && \unlink($path);
}

function rename(string $from, string $to): bool
{
    if ($to === ($GLOBALS['preserveEvidence'] ?? null)) {
        // Simulate both a failed publish and a successful rename followed by stale readback.
        return $GLOBALS['renameResult'];
    }
    return \rename($from, $to);
}

$read = fn() => $store->locked(fn() => ManagementEvidence::read($store, $store->mappings()));
$verify = fn() => ManagementVerification::verify($store);
verify(!$read()['fresh']);
applyBatch($store, $service, [example('create-delete')[1]->request->body->upsert[0]]);
$state = $store->mappings();
$writes = StaticAnchor::$writes;
$reply = $verify();
verify($reply['complete'] && $reply['fresh'] && $reply['containment'] === 'None');
$sample = $read();
verify($sample['source'] === 'manual' && $sample['mappings']['@m-a']['endpoints'][0]['runtime']['result'] === 'Match');
verify($state === $store->mappings() && StaticAnchor::$writes === $writes);
$store->locked(function () use ($verify) {
    rejects($verify);
    return [];
});

$file = $store->evidenceFile;
verify($reply['checkedAt'] === $sample['checkedAt']);
$preserveEvidence = $file;
foreach ([false, true] as $renameResult) {
    $reply = $verify();
    verify(!$reply['complete'] && !$reply['fresh'] && $reply['checkedAt'] === null);
    verify($read() === $sample && $sample['fresh']);
}
unset($preserveEvidence);
$reply = ManagementRequest::execute($store, 'verifyruntime', '{}');
verify($reply['complete'] && $read()['sampleId'] !== $sample['sampleId']);
$data = json_decode(file_get_contents($file), true);
foreach ([['revision' => '0'], ['checkedAt' => time() + 60], ['tick' => $data['tick'] + 60],
    ['tick' => $data['tick'] - 130, 'checkedAt' => time() - 130]] as $changes) {
    file_put_contents($file, json_encode($changes + $data));
    verify(!$read()['fresh'] && !$read()['mappings']);
}
file_put_contents($file, '{');
verify(!$read()['fresh']);
$service->execute('inspect', (object)[]);
verify($read()['source'] === 'inspection' && $read()['fresh']);
$store->hint->reset();
verify(!$read()['fresh']);
$service->execute('observe', (object)[]);
$last = $read();
verify($last['fresh'] && $last['source'] === 'observe');
StaticAnchor::$readable = false;
verify(!$verify()['complete'] && !$read()['fresh'] && $read()['checkedAt'] === $last['checkedAt']);
StaticAnchor::$readable = true;

// A missing pair is reportable but may not be reloaded by the query.
$live = StaticAnchor::$live;
StaticAnchor::$live = [];
$writes = StaticAnchor::$writes;
verify($verify()['complete'] && !StaticAnchor::$live && StaticAnchor::$writes === $writes);
verify($read()['mappings']['@m-a']['endpoints'][0]['runtime']['result'] === 'Missing');
StaticAnchor::$live = $live;
StaticAnchor::$modified['@m-a'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 8443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.11', 'port' => 443],
]];
$reply = $verify();
verify(!$reply['complete'] && $reply['containment'] === 'Confirmed' && !StaticAnchor::$live);
verify($store->mappings()['records']['@m-a']['phase'] === 'Stopped' && !$read()['fresh']);
applyBatch($store, $service, [], ['m-a']);
$service->inspectCycle();
applyBatch($store, $service, [example('create-delete')[1]->request->body->upsert[0]]);
verify((bool)StaticAnchor::$live);
RuntimeReader::$local[] = $store->mappings()['records']['@m-a']['entry']['targetAddress'];
StaticAnchor::$readable = false;
$reply = $verify();
verify(!$reply['complete'] && $reply['containment'] === 'Pending' && StaticAnchor::$live);
$row = $store->mappings()['records']['@m-a'];
verify($row['phase'] === 'Stopped' && $row['reason'] === 'LocalDenied' && $row['withdraw']);
StaticAnchor::$readable = true;
verify(!$service->retryWithdrawals()['risks'] && !StaticAnchor::$live);
array_pop(RuntimeReader::$local);
applyBatch($store, $service, [], ['m-a']);

// With no address, a Dynamic declaration has no PF report or withdrawal task.
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$dynamic = example('create-delete')[1]->request->body->upsert[0];
unset($dynamic->mapping->externalAddress);
$dynamic->mapping->addressType = 'Dynamic';
InterfaceFacts::$addresses = [];
verify(applyBatch($store, $service, [$dynamic])['results'][0]['outcome'] === 'Accepted');
RuntimeReader::$local[] = $dynamic->mapping->targetAddress;
StaticAnchor::$readable = false;
verify(!$verify()['complete']);
$rows = $store->mappings()['records'];
verify(array_keys($rows) === ['@m-a'] && $rows['@m-a']['phase'] === 'Stopped'
    && $rows['@m-a']['reason'] === 'LocalDenied' && !$rows['@m-a']['withdraw']);
unlink($file);
