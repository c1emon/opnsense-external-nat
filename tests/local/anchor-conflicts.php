<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$independent = ['rdr-anchor "miniupnpd" all', 'rdr-anchor "other/*" all'];
$dnat = example('create-delete')[1]->request->body->upsert[0];
$direct = example('ipv6-firewall')[3]->request->body->upsert[0];
$vip = $direct->mapping->targetAddress;
$inspect = static fn(array $lines, $op) => DnatConflict::forEntry($lines, 'vtnet2', (array)$op->mapping);
$redirect = "rdr on vtnet2 inet6 proto tcp from any to fd40::2 port = 8443 -> $vip port 443";
$ingress = "rdr on vtnet2 inet6 proto tcp from any to $vip port = 443 -> fd92::4 port 80";
$admin = 'rdr on vtnet2 inet proto tcp from any to 10.40.0.2 port = 8443 -> 10.50.0.12 port 443';

// Only exact independent calls are out of scope. Unknown evidence must survive in either order.
foreach ([$dnat, $direct] as $op) {
    verify($inspect($independent, $op) === 'Clear');
    foreach (['rdr-anchor "external-nat" all', 'rdr-anchor "external-nat/*" all',
        'rdr-anchor "../external-nat" all', 'rdr-anchor "*" all', 'rdr-anchor "other" on vtnet2 all',
        'rdr-anchor "other" all extra', 'binat-anchor "other" all', 'unclassified'] as $unknown) {
        verify($inspect([$unknown, ...$independent], $op) === 'Unknown');
        verify($inspect([...$independent, $unknown], $op) === 'Unknown');
    }
}
verify($inspect([...$independent, $admin], $dnat) === 'AdminConflict');
verify($inspect([...$independent, str_replace('10.40.0.2', '<wan>', $admin)], $dnat) === 'Unknown');
verify($inspect([$redirect, ...$independent], $direct) === 'AdminConflict');
verify($inspect([...$independent, $ingress], $direct) === 'AdminConflict');
verify($inspect([...$independent, str_replace($vip, '<vip>', $redirect)], $direct) === 'Unknown');
$udp6 = 'rdr on vtnet2 inet6 proto udp from any to fd40::2 port = 56301 -> fd92::11 port 56301';
foreach (['TCP' => 'Clear', 'UDP' => 'AdminConflict'] as $protocol => $expected) {
    verify(DnatConflict::inspect([...$independent, $udp6], 'vtnet2', 'fd40::2', 56301, $protocol) === $expected);
}

// Exercise allocation, reload of existing entries and same-version repair in a shared ruleset.
$firewall = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['rules' => [['addressTypes' => ['Static', 'Dynamic']] + rule(), $firewall]]);
InterfaceFacts::$addresses = ['10.40.0.2'];
StaticAnchor::$nat = $independent;
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$dynamic = ['intent' => 'Create', 'mapping' => ['mappingId' => 'follow', 'addressType' => 'Dynamic',
    'externalPort' => 8445, 'targetPort' => 444] + (array)$dnat->mapping];
unset($dynamic['mapping']['externalAddress']);
$reply = applyBatch($store, $service, [$dnat, $direct, $dynamic]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Accepted', 'Accepted']);
$service->inspectCycle();
$live = StaticAnchor::$live;
verify(count($live) === 3 && isset($live['@direct-tcp'], $live['@m-a'], $live['@follow/10.40.0.2']));
// Exercise the actual two-pass parser as well as the service's simulated PF boundary.
$line = $live['@direct-tcp']['filterRules'][0];
verify(preg_match('/label "(enat_fw_[a-f0-9]{16})"$/D', $line, $label) === 1);
foreach (['' => 'Clear', "$redirect\n" => 'AdminConflict'] as $prefix => $expected) {
    $report = PfObservation::inspect(static fn() => [
        'nat' => $prefix . $independent[0] . "\nrdr-anchor \"external-nat\" all\n" . $independent[1] . "\n",
        'filter' => "anchor \"external-nat\" all\nanchor \"miniupnpd\" all\n",
        'children' => '', 'rdrRules' => '', 'filterRules' => "$line\n",
    ], 'vtnet2', $vip, 443, $vip, 443, $label[1], direct: true);
    verify($report['runtime']['result'] === 'Match' && $report['coverage']['conflicts']
        && $report['conflict'] === $expected && $report['blocked'] === ($expected !== 'Clear'));
}
$view = $service->execute('observe', (object)[]);
verify($view['coverage']['runtime'] && $view['coverage']['risks'] && !$view['risks']);
StaticAnchor::$nat = [...$independent, str_replace($vip, '<vip>', $redirect)];
$view = $service->execute('observe', (object)[]);
verify(!$view['coverage']['runtime'] && $view['changeToken'] === null && StaticAnchor::$live === $live);
StaticAnchor::$nat = $independent;
unset(StaticAnchor::$live['@direct-tcp']);
$service->inspectCycle();
verify(StaticAnchor::$live == $live);

// A visible translation to the direct VIP must still stop that listener alone.
StaticAnchor::$nat = [...$independent, $redirect];
$service->execute('observe', (object)[]);
$row = $store->mappings()['records']['@direct-tcp'];
verify($row['phase'] === 'Stopped' && $row['reason'] === 'AdminConflict');
unset($live['@direct-tcp']);
verify(StaticAnchor::$live == $live);
$reply = applyBatch($store, $service, [], ['direct-tcp', 'm-a', 'follow']);
verify(!$reply['risks'] && !StaticAnchor::$live && !$store->mappings()['records']);
verify(StaticAnchor::$nat === [...$independent, $redirect]);
