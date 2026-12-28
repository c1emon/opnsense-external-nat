<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$a = '2606:4700::2';
$b = '2606:4700::10';
$rule = ['addressTypes' => ['Dynamic'], 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + rule();
$profile = ['family' => 'IPv6', 'mode' => 'DNAT', 'addressType' => 'Dynamic', 'protocol' => 'TCP',
    'multipleExternalEntries' => ['Addresses']];
$op = ['intent' => 'Create', 'mapping' => ['mappingId' => 'multi', 'interface' => 'wan', 'family' => 'IPv6',
    'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443]];
InterfaceFacts::$addresses6 = [];
configure($store, $service, ['rules' => [$rule], 'sharing' => [$profile]]);
verify(applyBatch($store, $service, [$op])['results'][0]['reason'] === 'WaitingForAddress');
verify($service->needsRebind());

$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads): void {
    ++$reads;
};
InterfaceFacts::$addresses6 = [$a];
$service->inspectCycle();
verify($reads > 2 && !StaticAnchor::$live);
$reads = 0;
InterfaceFacts::$monotonic += 59999;
$service->inspectCycle();
verify($reads > 2 && !StaticAnchor::$live);
InterfaceFacts::$monotonic += 1;
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ["@multi/$a"]);

// Let the inspection sample catch up with the independent opening.
$service->inspectCycle();
$state = $store->mappings();
$token = $store->hint->get()['token'];
$live = StaticAnchor::$live;
$writes = StaticAnchor::$writes;
$reads = 0;
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($reads === 2 && StaticAnchor::$writes === $writes);
verify(is_string($token) && $store->hint->get()['token'] === $token && $store->mappings() === $state);

// A missing child seen by observe must wait for a worker, even with a fresh token.
StaticAnchor::$live = [];
$reads = 0;
$service->dispatch('observe', '{}', static function (array $view): void {
    verify($view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Missing');
});
verify($reads === 2 && !StaticAnchor::$live && StaticAnchor::$writes === $writes);
$service->inspectCycle();
verify(StaticAnchor::$live === $live && StaticAnchor::$writes === $writes + 1);

$service->inspectCycle();
verify(is_string($store->hint->get()['token']));

// New work may appear between withdrawal and the final inspection sample.
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads): void {
    if (++$reads === 2) {
        StaticAnchor::$live = [];
    }
};
$service->inspectCycle();
verify($reads > 2 && StaticAnchor::$live === $live && StaticAnchor::$writes === $writes + 2);

// A second mature address has no endpoint yet. Prime the token before inspection
// so the existing healthy child alone cannot suppress the queued opening.
StaticAnchor::$onRead = null;
InterfaceFacts::$addresses6[] = $b;
$service->execute('recover', (object)[]);
InterfaceFacts::$monotonic += 60000;
$service->execute('recover', (object)[]);
$view = $service->execute('observe', (object)[]);
verify($view['changeToken'] && !$service->needsRebind() && StaticAnchor::$live === $live);
verify($view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Match');
verify($service->execute('observe', (object)[])['changeToken'] === $view['changeToken']);
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ["@multi/$a", "@multi/$b"]);
