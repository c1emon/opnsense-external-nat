<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

[$tcp, $udp] = example('ipv6-firewall')[3]->request->body->upsert;
$vip = $tcp->mapping->targetAddress;
$direct = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP', 'UDP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['rules' => [$direct]]);
applyBatch($store, $service, [$tcp, $udp]);
$saved = StaticAnchor::$live;
$line = $saved['@direct-tcp']['filterRules'][0];
$state = $store->mappings();
$row = $state['records']['@direct-tcp'];
foreach ([
    ['443', '444', 'PortViolation'],
    [$vip, '2606:4700:ffff::42', 'IsolationViolation'],
    ['vtnet2', 'vtnet3', 'IsolationViolation'],
    [['proto tcp', ' flags S/SA'], ['proto udp', ''], 'IsolationViolation'],
] as [$from, $to, $reason]) {
    StaticAnchor::$live['@direct-tcp']['filterRules'] = [str_replace($from, $to, $line)];
    $report = StaticAnchor::read($state['records'])['reports']['@direct-tcp'];
    verify($report['runtime']['result'] === 'Different');
    $evidence = IncidentEvidence::associated($row, $report['runtime']['rules']);
    verify($evidence['reason'] === $reason && array_column($evidence['findings'], 0) === [$reason]);
}

// A rollback acknowledgement rechecks the admin translations and never reloads PF.
StaticAnchor::$live = $saved;
$id = $state['rollbackId'] = bin2hex(random_bytes(16));
$state['audit'] = str_repeat('1', 64);
$state = $store->locked(fn() => $store->saveMappings($state));
$writes = StaticAnchor::$writes;
StaticAnchor::$nat = ["rdr on vtnet2 inet6 proto tcp from any to fd40::2 port = 8443 -> $vip port 443"];
rejects(fn() => $service->acknowledgeRollback($state['revision'], $id));
StaticAnchor::$nat = [];
verify($service->acknowledgeRollback($state['revision'], $id)['acknowledged'] === $id);
verify(StaticAnchor::$writes === $writes);

// Retain the actual address and port through failed withdrawal and SQLite reopen.
$other = '2606:4700:ffff::42';
StaticAnchor::$live['@direct-tcp']['filterRules'] = [str_replace("$vip port = 443", "$other port = 444", $line)];
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
$again = new StateStore($dir, "$dir.lock");
$service = new MappingService($again);
$resolve = fn($id) => $service->execute('resume', (object)['expectedRevision' => $again->mappings()['revision'], 'eventId' => $id]);
$state = $again->mappings();
$bad = $state['records']['@direct-tcp'];
verify($bad['phase'] === 'Stopped' && $bad['entry'] === $row['entry'] && $bad['withdraw']);
verify($bad['deviations'] === [['address' => $other, 'endpointVersion' => $row['endpointVersion'],
    'protocol' => 'TCP', 'externalPort' => 444, 'targetAddress' => $other, 'targetPort' => 444, 'withdrawal' => 'Pending']]);
verify(array_column($state['incidents'], 'reason') === ['PortViolation', 'IsolationViolation']);
verify($resolve(array_key_first($state['incidents']))['outcome'] === 'Rejected');
StaticAnchor::$failLoads = 0;
$service->inspectCycle();
verify(StaticAnchor::$live === ['@direct-udp' => $saved['@direct-udp']]);
verify($again->mappings()['records']['@direct-tcp']['deviations'][0]['withdrawal'] === 'Verified');
foreach (array_keys($state['incidents']) as $event) {
    verify($resolve($event)['outcome'] === 'Resolved');
}
verify(!isset(StaticAnchor::$live['@direct-tcp']));
$restore = (object)['intent' => 'Restore', 'mapping' => $tcp->mapping];
verify(applyBatch($again, $service, [$restore])['results'][0]['outcome'] === 'Accepted');
verify(StaticAnchor::$live['@direct-tcp']['endpointVersion'] !== $row['endpointVersion']);
verify(!applyBatch($again, $service, [], ['direct-tcp', 'direct-udp'])['risks'] && !StaticAnchor::$live);

// No declaration exists. A lone untagged pass is evidence of an opening by itself.
StaticAnchor::$live['unknown'] = $saved['@direct-udp'];
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
$state = $again->mappings();
verify(!$state['records'] && count($state['orphans']) === 1 && count($state['incidents']) === 1);
$orphan = $state['orphans'][0];
verify($orphan['protocol'] === 'UDP' && $orphan['address'] === $vip && $orphan['externalPort'] === 443);
$id = array_key_first($state['incidents']);
$event = $state['incidents'][$id];
verify($event['reason'] === 'PortViolation' && $event['items'][0]['mappingId'] === null);
foreach (['translation' => ['address' => $other, 'port' => 444], 'tag' => 'bad', 'tagged' => 'bad'] as $key => $value) {
    $invalid = $event;
    $invalid['items'][0]['observed'][$key] = $value;
    rejects(fn() => StateStore::publicIncidents([$id => $invalid]));
}
verify($resolve($id)['outcome'] === 'Rejected');
StaticAnchor::$failLoads = 0;
$service->inspectCycle();
verify(!StaticAnchor::$live && !$again->mappings()['orphans']);
verify($resolve($id)['outcome'] === 'Resolved' && !$again->mappings()['incidents']);
