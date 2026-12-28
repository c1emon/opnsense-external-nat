<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

[$tcp, $udp] = example('ipv6-firewall')[3]->request->body->upsert;
$dnat = example('create-delete')[1]->request->body->upsert[0];
$vip = $tcp->mapping->targetAddress;
$direct = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP', 'UDP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['rules' => [rule(), $direct]]);
verify(InterfaceFacts::$addresses6 === null);
$admin = "rdr on vtnet2 inet6 proto tcp from any to fd40::2 port = 8443 -> $vip port 443";
$conflict = fn($line) => DnatConflict::forEntry([$line], 'vtnet2', (array)$tcp->mapping);
verify($conflict($admin) === 'AdminConflict');
verify($conflict(str_replace(' -> ', ' tag admin -> ', $admin)) === 'AdminConflict');
verify($conflict("rdr on vtnet2 inet6 proto tcp from any to $vip port = 443 -> fd92::4 port 80") === 'AdminConflict');
verify($conflict(str_replace(' port 443', ' port 444', $admin)) === 'Clear');
verify($conflict(str_replace('proto tcp', 'proto udp', $admin)) === 'Clear');
verify($conflict(str_replace('vtnet2', 'vtnet3', $admin)) === 'Clear');
verify($conflict(str_replace('vtnet2', 'wan', $admin)) === 'Unknown');
verify($conflict(str_replace($vip, '<alias>', $admin)) === 'Unknown');
verify($conflict(str_replace('= 8443', '= 8000:9000', $admin)) === 'Unknown');
verify($conflict(str_replace(['8443', ' port 443'], ['443', ''], $admin)) === 'AdminConflict');
verify(DnatConflict::forEntry([], 'vtnet2', ['externalPort' => 80] + (array)$tcp->mapping) === 'Unknown');
StaticAnchor::$nat = [$admin];
verify(applyBatch($store, $service, [$tcp])['results'][0]['reason'] === 'AdminConflict');
StaticAnchor::$nat = [str_replace($vip, '<alias>', $admin)];
verify(applyBatch($store, $service, [$tcp])['results'][0]['reason'] === 'EvidenceIncomplete');
StaticAnchor::$nat = [];
verify(!StaticAnchor::$live);

// One shared anchor with one old-style DNAT pair and two independent single filters.
$reply = applyBatch($store, $service, [$tcp, $dnat, $udp]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Accepted', 'Accepted']);
$rows = $store->mappings()['records'];
$text = StaticAnchor::render($rows);
verify(substr_count($text, "\n") === 4 && substr_count($text, 'rdr ') === 1 && substr_count($text, ' tagged ') === 1);
$saved = StaticAnchor::$live;
$labels = [];
foreach (['tcp' => ' flags S/SA', 'udp' => ''] as $protocol => $flags) {
    $key = "@direct-$protocol";
    $pf = $saved[$key];
    verify(!$pf['rdrRules'] && count($pf['filterRules']) === 1);
    verify(preg_match('/label "(enat_fw_[a-f0-9]{16})"$/D', $pf['filterRules'][0], $m) === 1);
    $labels[] = $m[1];
    $pass = "pass in quick on vtnet2 inet6 proto $protocol from any to $vip port 443$flags keep state label \"{$m[1]}\"";
    verify(StaticAnchor::render([$rows[$key]]) === "$pass\n" && str_contains($text, "$pass\n"));
    verify($pf['filterRules'][0] === str_replace('port 443', 'port = 443', $pass));
}
verify($labels[0] !== $labels[1]);
$snapshot = static fn() => StaticAnchor::read($rows);
verify($snapshot()['complete'] && $snapshot()['live'] === $rows);
$line = $saved['@direct-tcp']['filterRules'][0];
// Earlier admin filters stay in front of the fixed hook. A later rule
// invalidates the hook, regardless of how closely the child filter matches.
$inspect = static fn($tail) => PfObservation::inspect(static fn() => [
    'nat' => "rdr-anchor \"external-nat\" all\n", 'filter' => "block in quick all\nanchor \"external-nat\" all\n$tail",
    'children' => '', 'rdrRules' => '', 'filterRules' => "$line\n",
], 'vtnet2', $vip, 443, $vip, 443, $labels[0], direct: true);
verify($inspect('')['runtime']['result'] === 'Match');
verify($inspect("pass all\n")['runtime']['result'] === 'Unknown');
$filter = &StaticAnchor::$live['@direct-tcp']['filterRules'];
$filter = [$line, $line];
verify($snapshot()['reports']['@direct-tcp']['runtime']['result'] === 'Different');
foreach ([' flags S/SA' => '', 'inet6' => 'inet', 'keep state' => 'no state', 'in quick' => 'out quick'] as $from => $to) {
    $filter = [str_replace($from, $to, $line)];
    $sample = $snapshot();
    verify(!$sample['complete'] && !$sample['removable'] && !isset($sample['live']['@direct-tcp']));
}
$filter = [strstr($line, ' label ', true)];
$sample = $snapshot();
verify(!$sample['complete'] && $sample['removable'] && !isset($sample['live']['@direct-tcp']));
verify(count($sample['foreign']) === 1 && IncidentEvidence::standalone($sample['foreign'][0]));
$bareUdp = strstr($saved['@direct-udp']['filterRules'][0], ' label ', true);
verify(IncidentEvidence::standalone(PfObservation::parse($bareUdp, 'Filter')));
$filter = [$line];
unset($filter);
$natPass = $saved['@m-a']['filterRules'][0];
StaticAnchor::$live['@m-a']['filterRules'] = [strstr($natPass, ' tagged ', true)];
$sample = $snapshot();
$report = $sample['reports']['@m-a']['runtime'];
verify($report['result'] === 'Different' && !isset($sample['live']['@m-a']) && count($sample['live']) === 2);
verify(in_array('IsolationViolation', array_column(IncidentEvidence::associated($rows['@m-a'], $report['rules'])['findings'], 0), true));
StaticAnchor::$live = $saved;

// Verified absence alone permits a same-version repair. An administrative redirect later
// stops just the TCP listener. Shrinking that listener preserves all other rules.
unset(StaticAnchor::$live['@direct-tcp']);
$service->inspectCycle();
verify(StaticAnchor::$live['@direct-tcp'] === $saved['@direct-tcp']);
StaticAnchor::$nat = [$admin];
$service->execute('observe', (object)[]);
$stopped = $store->mappings()['records']['@direct-tcp'];
verify($stopped['phase'] === 'Stopped' && $stopped['reason'] === 'AdminConflict');
verify(!isset(StaticAnchor::$live['@direct-tcp']) && count(StaticAnchor::$live) === 2);
verify(StaticAnchor::$live['@m-a'] === $saved['@m-a'] && StaticAnchor::$live['@direct-udp'] === $saved['@direct-udp']);
StaticAnchor::$nat = [];
verify(!applyBatch($store, $service, [], ['direct-tcp', 'm-a', 'direct-udp'])['risks']);
verify(!$store->mappings()['records'] && !StaticAnchor::$live);

// IPv6 readiness is independent of both the WAN address list and the IPv4 pair.
foreach ([null, false] as $enabled) {
    InterfaceFacts::$ipv6Enabled = $enabled;
    $result = applyBatch($store, $service, [$tcp])['results'][0];
    verify($result['outcome'] === 'Rejected' && $result['reason'] === ($enabled === null ? 'EvidenceIncomplete' : 'NoAddress'));
    verify(!$store->mappings()['records'] && !StaticAnchor::$live);
}
InterfaceFacts::$ipv6Enabled = true;
verify(applyBatch($store, $service, [$tcp])['results'][0]['outcome'] === 'Accepted');
$before = $store->mappings();
$live = StaticAnchor::$live;
$writes = StaticAnchor::$writes;
InterfaceFacts::$ipv6Enabled = null;
$view = $service->execute('observe', (object)[]);
verify(!$view['coverage']['runtime'] && $view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Unknown');
verify(applyBatch($store, $service, [$dnat])['results'][0]['reason'] === 'EvidenceIncomplete');
verify(StaticAnchor::$writes === $writes && StaticAnchor::$live === $live && $store->mappings() === $before);
InterfaceFacts::$ipv6Enabled = true;
verify(applyBatch($store, $service, [$dnat])['results'][0]['outcome'] === 'Accepted');
$pair = StaticAnchor::$live['@m-a'];
InterfaceFacts::$ipv6Enabled = false;
$view = $service->execute('observe', (object)[]);
verify($view['mappings'][0]['phase'] === 'Paused' && $view['mappings'][1]['endpoints'][0]['runtime']['result'] === 'Match');
verify(StaticAnchor::$live === ['@m-a' => $pair]);
InterfaceFacts::$ipv6Enabled = null;
$service->execute('rebind', (object)[]);
verify(StaticAnchor::$live === ['@m-a' => $pair] && $store->mappings()['records']['@direct-tcp']['phase'] === 'Paused');
InterfaceFacts::$ipv6Enabled = true;
$service->execute('rebind', (object)[]);
$resumed = $store->mappings()['records']['@direct-tcp'];
verify($resumed['mappingVersion'] === $before['records']['@direct-tcp']['mappingVersion']);
verify(StaticAnchor::$live['@direct-tcp']['endpointVersion'] > $live['@direct-tcp']['endpointVersion']);
verify(StaticAnchor::$live['@m-a'] === $pair && InterfaceFacts::$addresses6 === null);
verify(!applyBatch($store, $service, [], ['direct-tcp', 'm-a'])['risks'] && !StaticAnchor::$live);
