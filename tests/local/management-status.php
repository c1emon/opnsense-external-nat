<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$status = static fn() => ManagementStatus::read($store);
$store->hint->reset();
$empty = $status();
verify(!$empty['fresh'] && $empty['mounted'] === null && $empty['runtime'] === null
    && $empty['inspection']['lastSuccess'] === null && $empty['inspection']['checkedAt'] === null);
verify($empty['inspection']['pfUnavailable'] === null && !$empty['inspection']['fresh'] && $empty['health'] === 'Unknown');
SimulatedBuild::$plugin = 'candidate';
$candidate = $status();
verify($candidate['pluginVersion'] === 'candidate' && $candidate['compatibility'] === 'Unsupported'
    && !$candidate['profiles'] && $candidate['authorized']);
verify($candidate['combinations'] && !$candidate['deviceCombinations'] && $candidate['health'] !== 'Ready');
SimulatedBuild::$readable = false;
$missing = ManagementRequest::execute($store, 'status', '');
verify($missing['platformCoverage'] === 'unavailable' && $missing['compatibility'] === null
    && $missing['pluginVersion'] === null && $missing['platformVersion'] === null
    && !$missing['profiles'] && !$missing['deviceCombinations'] && $missing['health'] === 'Unknown'
    && $missing['authorized'] && $missing['emergencyDisabled'] === false);
SimulatedBuild::$readable = true;
SimulatedBuild::$plugin = VerifiedBuild::FULL_VERSION;
configure($store, $service, ['rules' => []]);
$denied = $status();
verify($denied['compatibility'] === 'Full' && !$denied['authorized'] && !$denied['profiles']);
configure($store, $service, ['rules' => [rule()], 'inspectionMinutes' => 5]);
$service->execute('inspect', (object)[]);
$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
$service->execute('inspect', (object)[]);
$before = $store->mappings();
$hint = $store->hint->get();
$writes = StaticAnchor::$writes;
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads) { ++$reads; };
$ok = $status();
verify($ok['platformCoverage'] === 'baseline' && $ok['platformBaseline'] === 'OPNsense 26.7 CE Nano amd64');
SimulatedBuild::$platform = '27.1';
$other = $status();
verify($other['platformVersion'] === '27.1' && $other['platformCoverage'] === 'unlisted');
foreach (['revision', 'health', 'compatibility', 'profiles', 'deviceCombinations', 'authorized'] as $field) {
    verify($other[$field] == $ok[$field]);
}
SimulatedBuild::$architecture = 'arm64';
$wrong = $status();
verify($wrong['platformCoverage'] === 'incompatible' && $wrong['compatibility'] === 'Unsupported'
    && !$wrong['profiles'] && $wrong['health'] !== 'Ready');
SimulatedBuild::$architecture = 'amd64';
SimulatedBuild::$platform = '26.7';
verify($ok['inspection']['intervalMinutes'] === 5);
verify($ok['fresh'] && $ok['mounted'] && $ok['profiles'] && $ok['runtime']['Match'] === 1);
verify(array_keys($ok['runtime']) === ['Match', 'Missing']);
verify($ok['inspection']['lastSuccess'] !== null && $ok['inspection']['lastSuccess'] === $ok['inspection']['checkedAt']);
verify(!array_intersect(['token', 'changeToken', 'sharing', 'records', 'rules'], array_keys($ok)));
verify($ok['inspection']['fresh'] && $ok['health'] === 'Ready' && $ok['inspection']['pfUnavailable'] === false);
$console = ManagementStatus::console($store);
verify($console['health'] === 'Ready' && is_string($console['changeToken']) && $console['compatibility'] === 'Full');
SimulatedBuild::$readable = false;
$unconfirmed = ManagementStatus::console($store);
verify($unconfirmed['health'] === 'Unknown' && $unconfirmed['changeToken'] === null
    && $unconfirmed['inspection'] === $console['inspection'] && $unconfirmed['protection'] === $console['protection']);
rejects(fn() => Snapshot::local($store));
SimulatedBuild::$readable = true;
foreach ([180 => true, 370 => false, -60 => false] as $age => $fresh) {
    $then = gmdate('c', time() - $age);
    $store->locked(fn() => [$store->hint->set(['checkedAt' => $then, 'lastSuccess' => $then,
        'lastSuccessTick' => $hint['lastSuccessTick'] - $age] + $hint)]);
    $report = $status();
    verify($report['fresh'] && $report['inspection']['fresh'] === $fresh && ($report['health'] === 'Ready') === $fresh);
}
$store->locked(fn() => [$store->hint->set($hint)]);
$file = $store->evidenceFile;
$data = json_decode(file_get_contents($file), true);
foreach ([180 => true, 370 => false] as $age => $fresh) {
    file_put_contents($file, json_encode(['tick' => $data['tick'] - $age, 'checkedAt' => time() - $age] + $data));
    $aged = $status();
    verify(($aged['health'] === 'Ready') === $fresh);
    verify($aged['fresh'] === $fresh && $aged['mounted'] === ($fresh ?: null)
        && $aged['risks']['Unknown'] === (int)!$fresh && ($aged['runtime'] !== null) === $fresh);
}
file_put_contents($file, json_encode(['mappings' => []] + $data));
verify(!$status()['fresh']);
file_put_contents($file, json_encode($data));
verify(!$reads && $writes === StaticAnchor::$writes && $before === $store->mappings() && $hint === $store->hint->get());
StaticAnchor::$onRead = null;
StaticAnchor::$readable = false;
rejects(fn() => $service->execute('inspect', (object)[]));
$failed = $status();
verify(!$failed['inspection']['fresh'] && $failed['health'] === 'Degraded');
verify(!$failed['fresh'] && $failed['mounted'] === null && $failed['inspection']['failure'] === 'EvidenceIncomplete'
    && $failed['inspection']['lastSuccess'] === $ok['inspection']['lastSuccess']);
StaticAnchor::$readable = true;
applyBatch($store, $service, [], ['m-a']);
StaticAnchor::$failLoads = 1;
applyBatch($store, $service, [$op]);
verify($status()['nextRetry'] === $store->mappings()['records']['@m-a']['retry']['due']);

// CLI and UI agree on missing metadata while preserving the CLI's per-mapping retry details.
$retry = ManagementStatus::console($store);
verify($retry['retries'] === [['mappingId' => 'm-a'] + $store->mappings()['records']['@m-a']['retry']]);
$rollback = str_repeat('b', 32);
file_put_contents("$dir.lock", json_encode(['rollback' => ['audit' => str_repeat('a', 64), 'rollbackId' => $rollback]]));
SimulatedBuild::$readable = false;
$unconfirmed = ManagementStatus::console($store);
$report = $status();
verify($unconfirmed['revision'] === $retry['revision'] && $unconfirmed['retries'] === $retry['retries']
    && !$unconfirmed['protection']['complete'] && $unconfirmed['rollbackId'] === $rollback
    && $unconfirmed['health'] === 'Degraded' && $unconfirmed['changeToken'] === null);
foreach (['pluginVersion', 'platformVersion', 'compatibility', 'profiles', 'rollbackId', 'revision'] as $key) {
    verify($unconfirmed[$key] === $report[$key]);
}
SimulatedBuild::$readable = true;
file_put_contents("$dir.lock", '');

// The same three-minute inspection age allowed above is late for a Dynamic owner.
applyBatch($store, $service, [], ['m-a']);
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$dynamic = clone $op;
$dynamic->mapping = clone $op->mapping;
unset($dynamic->mapping->externalAddress);
$dynamic->mapping->addressType = 'Dynamic';
InterfaceFacts::$addresses = ['10.40.0.2'];
applyBatch($store, $service, [$dynamic]);
$service->execute('inspect', (object)[]);
verify($service->needsRebind() && !$status()['inspection']['fresh']);
$service->inspectCycle();
$recent = $status();
verify($recent['inspection']['intervalMinutes'] === 1 && $recent['inspectionMinutes'] === 5
    && $recent['inspection']['fresh']);
$then = gmdate('c', time() - 180);
$store->locked(fn() => [$store->hint->set(['checkedAt' => $then, 'lastSuccess' => $then,
    'lastSuccessTick' => intdiv(hrtime(true), 1000000000) - 180] + $store->hint->get())]);
$late = $status();
verify(!$late['inspection']['fresh'] && $late['health'] !== 'Ready' && $late['fresh']);
applyBatch($store, $service, [], ['m-a']);
verify($status()['inspection']['intervalMinutes'] === 5);

// A standalone unowned rule remains actionable without any declaration.
[$tcp] = example('ipv6-firewall')[3]->request->body->upsert;
$vip = $tcp->mapping->targetAddress;
$direct = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['rules' => [$direct]]);
applyBatch($store, $service, [$tcp]);
$pass = StaticAnchor::$live['@direct-tcp'];
applyBatch($store, $service, [], ['direct-tcp']);
StaticAnchor::$live['unknown'] = $pass;
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
$alone = $status();
verify($alone['health'] === 'Degraded' && !$alone['usage']['mappings'] && $alone['orphanCount'] === 1
    && count($alone['incidents']) === 1 && $alone['incidents'][0]['mappingIds'] === []
    && $alone['incidents'][0]['reason'] === 'PortViolation' && $alone['incidents'][0]['at'] === null);
