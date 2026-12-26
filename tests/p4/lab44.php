<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/https.php';

function submit(array $ops, array $delete = []): array
{
    global $store;
    return callApi('write', 'v1/apply', (object)['expectedRevision' => $store->mappings()['revision'],
        'upsert' => $ops, 'delete' => $delete])['results'];
}
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 1]);
$op = example('create-delete')[1]->request->body->upsert[0];
$restore = example('stopped-restore')[3]->request->body->upsert[0];
verify($restore->intent === 'Restore');
verify(submit([$op])[0]['outcome'] === 'Accepted');
$rows = $store->mappings()['records'];
$original = $rows['@m-a'];
$rows['@m-a']['entry']['externalPort'] = 9443;
$store->locked(function ($lock) use ($rows) {
    StaticAnchor::load($rows, $lock);
    return [];
});
$view = callApi('write', 'v1/observe');
$event = $view['protection']['incidents'][0]['eventId'];
verify($view['mappings'][0]['phase'] === 'Stopped' && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
callApi('maintenance', 'maintenance/disable', (object)[]);
$body = (object)['eventId' => $event, 'expectedRevision' => $store->mappings()['revision']];
foreach (['read', 'limited', 'maintenance'] as $role) {
    callApi($role, 'v1/resume', $body, 403);
}
$reply = callApi('write', 'v1/resume', $body);
verify($reply['outcome'] === 'Resolved' && $reply['eventId'] === $event && $reply['protection']['emergencyDisabled']);
callApi('write', 'v1/resume', $body, 409);
verify(!callApi('write', 'v1/status')['protection']['incidents']);
verify(submit([$restore])[0]['outcome'] === 'Rejected');
callApi('maintenance', 'maintenance/enable', (object)['expectedRevision' => $store->mappings()['revision']]);
echo "Guest HTTPS scoped resume, stale replay, ACL and retained stop passed\n";
exec('/sbin/ifconfig vtnet1 inet 10.40.0.2 -alias', $out, $code);
verify(!$code);
$result = submit([$restore])[0];
verify($result['outcome'] === 'Accepted' && $result['reason'] === 'NoAddress'
    && $result['mappingVersion'] > $original['mappingVersion']);
$waiting = $store->mappings()['records']['@m-a'];
verify($waiting['phase'] === 'Paused' && $waiting['endpointVersion'] === null && !$waiting['deviations']);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
exec('/sbin/ifconfig vtnet1 inet 10.40.0.2/24 alias', $out, $code);
verify(!$code);
fclose($worker);
// No Controller calls until a native worker has committed the new attempt.
exec('/usr/local/sbin/configctl -d external-nat inspect', $out, $code);
verify(!$code);
for ($i = 0; $i < 160; ++$i) {
    $row = $store->mappings()['records']['@m-a'];
    if ($row['result'] === 'Succeeded' && !$row['confirming']) {
        break;
    }
    usleep(250000);
}
verify($row['mappingVersion'] === $waiting['mappingVersion'] && $row['endpointVersion'] > $original['endpointVersion']
    && $row['result'] === 'Succeeded' && !$row['confirming']);
verify(StaticAnchor::read(['@m-a' => $row])['live'] === ['@m-a' => $row]);
verify(flock($worker = fopen('/var/run/external-nat.worker', 'c+'), LOCK_SH));
verify(submit([$restore])[0]['outcome'] === 'Unchanged');
verify(submit([], ['m-a'])[0]['outcome'] === 'Deleted');
echo "Guest Paused Restore followed by independent new version and PF readback passed\n";
configure($store, $service, ['maxEndpoints' => 2]);
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$op, $peer]);
$rows = $store->mappings()['records'];
$rows['@m-a']['entry']['externalPort'] = 8445;
$load = fn($records) => $store->locked(function ($lock) use ($records) {
    StaticAnchor::load($records, $lock);
    return [];
});
$load($rows);
$event = $service->execute('observe', (object)[])['protection']['incidents'][0]['eventId'];
$service->maintenance('disable', '{}');
$load(['@m-c' => $rows['@m-c']]);
$tryResume = fn() => $service->execute('resume', (object)[
    'expectedRevision' => $store->mappings()['revision'], 'eventId' => $event]);
verify($tryResume()['outcome'] === 'Rejected');
$load(['@m-c' => $rows['@m-c']]);
$store->locked(function () use ($store) {
    $state = $store->mappings();
    $state['records']['@m-c']['withdraw'] = true;
    return $store->saveMappings($state);
});
verify($tryResume()['outcome'] === 'Rejected');
$load([]);
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)) && $tryResume()['outcome'] === 'Rejected');
$service->retryWithdrawals();
verify($tryResume()['outcome'] === 'Resolved');
$service->maintenance('enable', json_encode(['expectedRevision' => $store->mappings()['revision']]));
clearLab($store, $service);
echo "Overlapping stopped live peer blocked resolution until verified withdrawal\n";
