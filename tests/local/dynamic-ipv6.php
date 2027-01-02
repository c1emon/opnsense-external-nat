<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$a = '2606:4700::2';
$b = '2606:4700::10';
$rule = ['addressTypes' => ['Dynamic'], 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + rule();
$profile = ['family' => 'IPv6', 'mode' => 'DNAT', 'addressType' => 'Dynamic', 'protocol' => 'TCP',
    'multipleExternalEntries' => ['Addresses']];
$mapping = ['mappingId' => 'multi', 'interface' => 'wan', 'family' => 'IPv6', 'mode' => 'DNAT',
    'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443];
$op = ['intent' => 'Create', 'mapping' => $mapping];
$observe = static fn() => $service->execute('observe', (object)[])['mappings'][0];
$endpoints = static fn() => array_column($observe()['endpoints'], null, 'address');
$poll = static function (int $ms = 0) use ($service): void {
    InterfaceFacts::$monotonic += $ms;
    $service->inspectCycle();
};
InterfaceFacts::$addresses6 = [$b, $a];
configure($store, $service, ['rules' => [$rule], 'maxEndpoints' => 1]);
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$poll(60000);
verify(!$endpoints() && count($observe()['waiting']) === 2 && $observe()['waiting'][0]['reason'] === 'EntryConflict');
configure($store, $service, ['sharing' => [$profile]]);
$poll();
$first = $endpoints();
verify(array_keys($first) === [$a] && $observe()['waiting'] === [['address' => $b, 'reason' => 'CapacityExceeded']]);
configure($store, $service, ['maxEndpoints' => 2]);
$poll();
$both = $endpoints();
verify(count($both) === 2 && $both[$a]['endpointVersion'] === $first[$a]['endpointVersion']);
verify(StaticAllocation::usage($store->mappings()['records']) === ['mappings' => 1, 'endpoints' => 2]);
verify(count(StaticAnchor::$live) === 2 && substr_count(StaticAnchor::render(array_filter($store->mappings()['records'],
    static fn($row) => isset($row['parent']))), 'rdr on') === 2);
rejects(fn() => configure($store, $service, ['sharing' => []]));
InterfaceFacts::$addresses6 = [$b];
$poll(1000);
verify(array_keys($endpoints()) === [$b] && count(StaticAnchor::$live) === 1);
InterfaceFacts::$addresses6[] = $a;
// The remaining B never changed. A read alone cannot reopen A, but its
// completed wait can be reused on the first trusted recovery poll.
verify(array_keys($endpoints()) === [$b]);
$poll();
$back = $endpoints();
verify(count($back) === 2 && $back[$a]['endpointVersion'] > $both[$a]['endpointVersion']
    && $back[$b]['endpointVersion'] === $both[$b]['endpointVersion'] && $back[$b]['commit'] === $both[$b]['commit']);
// A can disappear again during either confirmation of its saved success.
// The surviving B keeps its original evidence even if A returns on the next poll.
foreach ([2, 3] as $read) {
    InterfaceFacts::$addresses6 = [$b];
    $poll();
    InterfaceFacts::$addresses6 = [$a, $b];
    StaticAnchor::$afterLoad = static function () use ($read, $b): void {
        StaticAnchor::$onRead = static function () use (&$read, $b): void {
            if (--$read === 0) {
                StaticAnchor::$onRead = null;
                InterfaceFacts::$addresses6 = [$b];
            }
        };
    };
    $poll();
    verify(!StaticAnchor::$onRead && !StaticAnchor::$afterLoad && array_keys(StaticAnchor::$live) === ["@multi/$b"]);
    verify($observe()['phase'] === 'Active' && array_keys($endpoints()) === [$b]);
    InterfaceFacts::$addresses6 = [$a, $b];
    $poll();
    $next = $endpoints();
    verify($next[$a]['endpointVersion'] > $back[$a]['endpointVersion']
        && $next[$b]['endpointVersion'] === $both[$b]['endpointVersion'] && $next[$b]['commit'] === $both[$b]['commit']);
    $back = $next;
}
// Losing A and gaining C in one observation does not replace the entire set.
$c = '2606:4700::20';
InterfaceFacts::$addresses6 = [$b, $c];
$poll(1000);
verify(array_keys($endpoints()) === [$b] && $observe()['reasons'] === ['Stabilizing']);
InterfaceFacts::$addresses6[] = $a;
$poll(1000);
$mixed = $endpoints();
verify(count($mixed) === 2 && $mixed[$a]['endpointVersion'] > $back[$a]['endpointVersion']
    && $mixed[$b]['endpointVersion'] === $both[$b]['endpointVersion'] && $mixed[$b]['commit'] === $both[$b]['commit']
    && $observe()['reasons'] === ['Stabilizing']);
$poll(58999);
verify(count($endpoints()) === 2 && $observe()['reasons'] === ['Stabilizing']);
$poll(1);
verify($observe()['waiting'] === [['address' => $c, 'reason' => 'CapacityExceeded']]);
InterfaceFacts::$addresses6 = [$a, $b];
$poll();
// A partially revoked rule keeps the other address, then full revocation stops the declaration.
configure($store, $service, ['rules' => [['externalCIDRs' => ["$b/128"]] + $rule]]);
verify(array_keys($endpoints()) === [$b] && count(StaticAnchor::$live) === 1);
configure($store, $service, ['rules' => []]);
verify(!StaticAnchor::$live && $observe()['phase'] === 'Stopped');
configure($store, $service, ['rules' => [$rule]]);
$poll();
verify(!StaticAnchor::$live && $observe()['phase'] === 'Stopped');
verify(applyBatch($store, $service, [['intent' => 'Restore'] + $op])['results'][0]['outcome'] === 'Accepted');
$poll(60000);
verify(count(StaticAnchor::$live) === 2);
// Even a new session cannot turn an unreadable address family into proven loss.
$prior = $endpoints();
// A missing family cannot hide an independent per-address policy revocation.
$narrowed = $store->mappings();
$narrowed['rules'][0]['externalCIDRs'] = ["$a/128"];
DynamicFollow::restrict($narrowed, null, [], 'vtnet2', false);
verify(!$narrowed['records']['@multi/' . $a]['withdraw']
    && $narrowed['records']['@multi/' . $b]['exiting']);
InterfaceFacts::$addresses6 = null;
verify($service->execute('inspect', (object)[])['failure']);
verify(count(StaticAnchor::$live) === 2);
InterfaceFacts::$instance = 'redial';
verify($service->execute('inspect', (object)[])['failure']);
verify(count(StaticAnchor::$live) === 2);
// A reboot independently invalidates the old pairs, even if the second probe fails.
InterfaceFacts::$boot = 'boot2';
StaticAnchor::$onRead = static function (): void {
    StaticAnchor::$onRead = null;
    InterfaceFacts::$link = 'Unknown';
};
verify($service->execute('inspect', (object)[])['failure']);
verify(InterfaceFacts::$link === 'Unknown' && !StaticAnchor::$live && !$endpoints());
InterfaceFacts::$link = 'Up';
InterfaceFacts::$addresses6 = [$a, $b];
$poll();
$poll(59999);
verify(!StaticAnchor::$live);
$poll(1);
verify(count(StaticAnchor::$live) === 2 && $endpoints()[$a]['endpointVersion'] > $prior[$a]['endpointVersion']);
// One altered destination stops the whole mapping and preserves its deviation.
$key = '@multi/' . $b;
StaticAnchor::$live[$key]['rdrRules'][0] = str_replace('fd92::40', 'fd92::41', StaticAnchor::$live[$key]['rdrRules'][0]);
$stopped = $observe();
verify($stopped['phase'] === 'Stopped' && !StaticAnchor::$live
    && $stopped['deviations'][0]['targetAddress'] === 'fd92::41' && $stopped['deviations'][0]['withdrawal'] === 'Verified');
verify(applyBatch($store, $service, [], ['multi'])['results'][0]['outcome'] === 'Deleted');
verify(!$store->mappings()['records']);

// Replacing the whole IPv6 group is different from a partial loss.
InterfaceFacts::$addresses6 = [$a];
$poll();
$poll(60000);
foreach ([$b, $a] as $ip) {
    InterfaceFacts::$addresses6 = [$ip];
    $poll(1);
    $discover = static fn() => InterfaceQuery::snapshot($store)['interfaces'][0]['addresses'];
    verify(array_column($discover(), 'state', 'address') === [$ip => 'Stabilizing']);
    $poll(60000);
    verify(array_column($discover(), 'state', 'address') === [$ip => 'Available']);
}

// Partial revocation keeps the parent Active. Only the exiting child is a withdrawal task.
InterfaceFacts::$addresses6 = [$a, $b];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$poll(60000);
verify(count(StaticAnchor::$live) === 2);
$config = StateStore::configuration($store->mappings());
$config['rules'][0]['externalCIDRs'] = ["$b/128"];
StaticAnchor::$failLoads = 1;
verify($service->configure($config, false)['withdrawalCheck'] === 'Unconfirmed');
$saved = $store->mappings();
$exiting = $saved['records']["@multi/$a"];
verify($exiting['phase'] === 'Active' && $exiting['withdraw'] && $exiting['exiting']);
$raw = json_encode(['rollback' => [], "@multi/$a" => MappingRecovery::restriction($exiting)], JSON_THROW_ON_ERROR);
file_put_contents("$dir.lock", $raw);
try {
    $service->inspectCycle();
    verify(false);
} catch (StateInvalid) {
    verify(array_keys(StaticAnchor::$live) === ["@multi/$b"]);
    verify($store->mappings() === $saved && file_get_contents("$dir.lock") === $raw);
}
