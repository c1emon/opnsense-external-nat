<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$ops = example('static-dual-stack')[4]->request->body->upsert;
$byId = [];
foreach ($ops as $op) {
    $byId[$op->mapping->mappingId] = $op;
}
$rule = ['families' => ['IPv4', 'IPv6'], 'protocols' => ['TCP', 'UDP'], 'addressCategories' => ['Private', 'ULA'],
    'externalCIDRs' => ['10.40.0.2/32', 'fd40::2/128'], 'externalPorts' => ['56301']] + rule();
configure($store, $service, ['rules' => [$rule]]);
InterfaceFacts::$addresses6 = ['fd40::2'];
$admin = 'rdr on vtnet2 inet6 proto udp from any to FD40:0::2 port = 56301 -> fd92::11 port 56301';
$conflict = fn($line, $id = 'm6-udp') => DnatConflict::forEntry([$line], 'vtnet2', (array)$byId[$id]->mapping);
verify($conflict($admin) === 'AdminConflict' && $conflict($admin, 'm6-tcp') === 'Clear');
verify($conflict($admin, 'm4-udp') === 'Clear');
verify($conflict(str_replace(' inet6 proto udp', '', $admin)) === 'AdminConflict');
verify($conflict(str_replace('FD40:0::2', 'fd40::3', $admin)) === 'Clear');
verify($conflict(str_replace('FD40:0::2', 'fd40::/64', $admin)) === 'Unknown');
verify($conflict(str_replace('= 56301', '= 56000:57000', $admin)) === 'Unknown');
verify($conflict(str_replace('fd92::11', '10.92.0.40', $admin)) === 'Unknown');
$binat = 'binat on vtnet2 inet6 from fd40::/64 to any -> fd92::/64';
verify($conflict($binat) === 'Unknown' && $conflict($binat, 'm4-udp') === 'Clear');

applyBatch($store, $service, $ops);
$rows = $store->mappings()['records'];
$text = explode("\n", trim(StaticAnchor::render($rows)));
verify(count($text) === 8);
foreach (array_values($rows) as $i => $row) {
    $entry = $row['entry'];
    $family = $entry['family'] === 'IPv4' ? 'inet' : 'inet6';
    $selector = "on vtnet2 $family proto " . strtolower($entry['protocol']) . ' from any to ';
    $pf = StaticAnchor::$live['@' . $entry['mappingId']];
    verify(preg_match('/ tag (enat_[a-f0-9]{16}) /', $pf['rdrRules'][0], $m) === 1);
    $tag = $m[1];
    $target = "{$entry['targetAddress']} port 56301";
    verify($text[$i] === "rdr $selector{$entry['externalAddress']} port 56301 tag $tag -> $target");
    verify($text[$i + 4] === "pass in quick $selector$target tagged $tag keep state label \"$tag\"");
    verify(str_contains($pf['filterRules'][0], ' flags S/SA') === ($entry['protocol'] === 'TCP'));
}
$rdr = StaticAnchor::$live['@m6-udp']['rdrRules'][0];
verify(PfObservation::parse(str_replace('fd40::2', 'FD40:0000::2', $rdr), 'Rdr')['destination'] === 'fd40::2');
verify(!PfObservation::parse(str_replace('inet6', 'inet', $rdr), 'Rdr'));
verify(!PfObservation::parse(str_replace('fd92::40', '10.92.0.40', $rdr), 'Rdr'));

// Refuse a full-anchor repair while another live family has incomplete address evidence.
$before = StaticAnchor::$writes;
$tcp = StaticAnchor::$live['@m4-tcp'];
unset(StaticAnchor::$live['@m4-tcp']);
InterfaceFacts::$addresses6 = null;
rejects(fn() => $service->inspectCycle());
verify(StaticAnchor::$writes === $before && !isset(StaticAnchor::$live['@m4-tcp']));
InterfaceFacts::$addresses6 = ['fd40::2'];
$service->inspectCycle();
verify(StaticAnchor::$live['@m4-tcp'] === $tcp && count(StaticAnchor::$live) === 4);

// An IPv6 administrator conflict stops only the matching protocol in that family.
StaticAnchor::$nat = [$admin];
$service->execute('observe', (object)[]);
$rows = $store->mappings()['records'];
verify($rows['@m6-udp']['phase'] === 'Stopped' && $rows['@m6-udp']['reason'] === 'AdminConflict');
verify(!isset(StaticAnchor::$live['@m6-udp']) && count(StaticAnchor::$live) === 3);
verify(StaticAnchor::$live['@m4-tcp'] === $tcp);

// Keep an observed IPv6 pair even under an IPv4 tag and across a failed shrink.
$pair = &StaticAnchor::$live['@m4-tcp'];
foreach (['rdrRules', 'filterRules'] as $key) {
    $pair[$key][0] = str_replace([' inet ', '10.40.0.2', '10.92.0.40'], [' inet6 ', 'fd40::7', 'fd92::70'], $pair[$key][0]);
}
unset($pair);
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
$again = new StateStore($dir, "$dir.lock");
$state = $again->mappings();
$drift = $state['records']['@m4-tcp'];
verify($drift['phase'] === 'Stopped' && $drift['entry']['family'] === 'IPv4');
verify($drift['deviations'][0]['address'] === 'fd40::7' && $drift['deviations'][0]['targetAddress'] === 'fd92::70');
verify($drift['deviations'][0]['withdrawal'] === 'Pending');
$event = array_values($state['incidents'])[0];
verify($event['reason'] === 'IsolationViolation' && $event['items'][0]['observed']['family'] === 'IPv6');
StaticAnchor::$failLoads = 0;
(new MappingService($again))->inspectCycle();
$state = $again->mappings();
verify($state['records']['@m4-tcp']['deviations'][0]['withdrawal'] === 'Verified');
verify(!isset(StaticAnchor::$live['@m4-tcp']) && count(StaticAnchor::$live) === 2);
