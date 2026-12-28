<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/lab45-build.php';
$build = lab45ExpectedBuild(array_slice($argv, 1));
require __DIR__ . '/https.php';

$capabilities = static function (string $role) use ($build): array {
    $data = callApi($role, 'v1/capabilities');
    verifyLab45Build($data, $build);
    return $data;
};
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$empty = $capabilities('write');
verify($empty['profiles'] === []);
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 3, 'maxEndpoints' => 2]);
$cap = $capabilities('write');
verify($cap['permissions'] === ['Read', 'Write'] && $cap['apiVersion'] === 'v1'
    && $cap['limits'] === ['maxMappings' => 3, 'maxEndpoints' => 2, 'maxBatch' => 8, 'maxRequestBytes' => 16384]);
$profiles = [['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP',
    'addressType' => 'Static', 'multipleExternalEntries' => []]];
verify($cap['profiles'] === ($build['compatibility'] === 'Unsupported'
    && in_array($build['pluginVersion'], ['0.8.0', '0.8.1', '0.9.0'], true) ? [] : $profiles));
echo "Guest compatibility {$cap['compatibility']} on {$cap['platformVersion']} with {$cap['pluginVersion']}\n";
verify($capabilities('discover')['permissions'] === []);
callApi('discover', 'v1/status', null, 403);
$create = example('create-delete')[1]->request->body;
$create->expectedRevision = $cap['revision'];
foreach (['read', 'partial', 'limited'] as $role) {
    verify($capabilities($role)['permissions'] === ['Read']);
    callApi($role, 'v1/apply', $create, 403);
    callApi($role, 'v1/resume', (object)['expectedRevision' => $cap['revision'], 'eventId' => 'unknown'], 403);
}
echo "Read, partial Write and readonly Write checks passed\n";
$interfaces = callApi('read', 'v1/interfaces', (object)[])['interfaces'];
verify(count($interfaces) === 1 && $interfaces[0]['interface'] === 'wan'
    && in_array('10.40.0.2', array_column($interfaces[0]['addresses'], 'address'), true));
$check = example('check-association')[0]->request->body;
$check->expectedRevision = $cap['revision'];
$checked = callApi('read', 'v1/check', $check);
verify($checked['revision'] === $cap['revision'] && count($checked['results']) === 3);
$view = callApi('read', 'v1/observe');
$status = callApi('read', 'v1/status');
verify($status['health'] === 'Ready' && $view['protection'] === $status['protection']
    && $status['protection']['complete'] && is_string($view['changeToken'])
    && $view['changeToken'] === $status['changeToken'] && !$view['risks']);
callApi('write', 'v1/apply', (object)[], 400);
$reply = callApi('write', 'v1/apply', $create);
verify(validVersions($cap['revision'], $reply['revision'], $reply['results']) && $reply['results'][0]['outcome'] === 'Accepted');
callApi('write', 'v1/apply', $create, 409);
$view = callApi('read', 'v1/observe');
verify($view['changeToken'] !== $status['changeToken'] && $view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Match');
verify(callApi('read', 'v1/status')['usage'] === ['mappings' => 1, 'endpoints' => 1]);
$rows = $store->mappings()['records'];
$rows['@m-a']['entry']['targetAddress'] = '10.50.0.11';
$store->locked(function ($lock) use ($rows) {
    StaticAnchor::load($rows, $lock);
    return [];
});
$service->inspectCycle();
$view = callApi('read', 'v1/observe');
verify($view['mappings'][0]['phase'] === 'Stopped' && $view['mappings'][0]['deviations'][0]['targetAddress'] === '10.50.0.11'
    && $view['mappings'][0]['deviations'][0]['withdrawal'] === 'Verified' && !$view['protection']['incidents']);
$body = example('stopped-restore')[3]->request->body;
$previous = $rows['@m-a']['endpointVersion'];
$body->expectedRevision = $view['revision'];
$reply = callApi('write', 'v1/apply', $body);
$result = $reply['results'][0];
verify($result['outcome'] === 'Accepted' && $result['reason'] === null && in_array('CommitSaved', $result['effects'], true)
    && validVersions($body->expectedRevision, $reply['revision'], $reply['results']));
$rows = $store->mappings()['records'];
$row = $rows['@m-a'];
verify($row['endpointVersion'] > $previous && $row['result'] === 'Succeeded' && !$row['confirming']);
verify(StaticAnchor::read($rows)['live'] === $rows);
echo "Immediate Restore committed a new endpoint and matched the kernel rules\n";
$rows['@m-a']['entry']['externalPort'] = 9443;
$store->locked(function ($lock) use ($rows) {
    StaticAnchor::load($rows, $lock);
    return [];
});
$view = callApi('read', 'v1/observe');
$status = callApi('read', 'v1/status');
verify($status['protection'] === $view['protection'] && $status['health'] === 'Degraded'
    && $status['protection']['complete'] && count($status['protection']['incidents']) === 1);
$event = $status['protection']['incidents'][0]['eventId'];
$reply = callApi('write', 'v1/apply', (object)['expectedRevision' => $status['revision'], 'upsert' => [], 'delete' => ['m-a']]);
verify($reply['results'][0]['outcome'] === 'Deleted');
$body = (object)['expectedRevision' => $reply['revision'], 'eventId' => $event];
$reply = callApi('write', 'v1/resume', $body);
verify($reply['eventId'] === $event && $reply['outcome'] === 'Resolved'
    && $reply['revision'] > $body->expectedRevision && $reply['protection']['complete'] && !$reply['protection']['incidents']);
callApi('write', 'v1/resume', $body, 409);
verify(!$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$capabilities('write');
echo "Seven native routes, quota, token, target drift, restore, incident, deletion and resume passed\n";
