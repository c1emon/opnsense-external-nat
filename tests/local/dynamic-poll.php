<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

function unlink(string $path): bool
{
    return $path !== ($GLOBALS['refuseUnlink'] ?? null) && \unlink($path);
}

$dynamic = ['addressTypes' => ['Dynamic']] + rule();
configure($store, $service, ['rules' => [$dynamic]]);
$state = $store->mappings();
$path = $dir . '.lock.stability';
$discover = static fn() => $store->locked(static fn() => InterfaceQuery::discover($state,
    static fn($name) => $store->stability->read($state, InterfaceFacts::current($name))))['interfaces'][0];
$check = example('check-association')[0]->request->body;
$check->expectedRevision = $state['revision'];
InterfaceFacts::$addresses = ['10.40.0.2'];
foreach ([1000, 61000] as $time) {
    InterfaceFacts::$monotonic = $time;
    $service->execute('check', $check);
    $service->dispatch('observe', '{}', static fn() => null);
    verify($discover()['state'] === 'NotReady' && !file_exists($path));
}
$service->execute('recover', (object)[]);
verify(file_exists($path) && $discover()['state'] === 'NotReady');
InterfaceFacts::$monotonic = 101000;
$service->inspectCycle();
verify($discover()['state'] === 'NotReady');
InterfaceFacts::$monotonic = 121000;
verify($discover()['state'] === 'NotReady');
$service->inspectCycle();
verify($discover()['state'] === 'Ready' && $store->mappings() === $state && !StaticAnchor::$writes);
$observe = static fn() => $service->execute('observe', (object)[])['changeToken'];
$token = $observe();
InterfaceFacts::$monotonic++;
verify($token && $observe() === $token);
// Missed network events are discovered by the next worker. A second address has its own clock.
InterfaceFacts::$addresses[] = '10.40.0.3';
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(array_column($discover()['addresses'], 'state') === ['Available', 'Stabilizing']);
// Negative evidence from a read must survive restoration before the next poll.
InterfaceFacts::$addresses = ['10.40.0.3'];
$observe();
InterfaceFacts::$addresses = ['10.40.0.2', '10.40.0.3'];
verify(array_column($discover()['addresses'], 'state') === ['Stabilizing', 'Stabilizing']);
InterfaceFacts::$addresses = ['10.40.0.3'];
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(array_column($discover()['addresses'], 'state') === ['Available']);
InterfaceFacts::$link = 'Unknown';
$observe();
InterfaceFacts::$link = 'Up';
verify(!file_exists($path) && $discover()['state'] === 'NotReady');
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($discover()['state'] === 'Ready');

// An observed outage may span many patrols. A read cannot reopen even a mature address.
InterfaceFacts::$link = 'Down';
$observe();
for ($i = 0; $i < 4; $i++) {
    InterfaceFacts::$monotonic += 60000;
    $service->inspectCycle();
    verify($discover()['reasons'] === ['LinkDown']);
}
InterfaceFacts::$link = 'Up';
InterfaceFacts::$instance = 'new-link';
verify($discover()['state'] === 'NotReady');
$service->inspectCycle();
verify($discover()['state'] === 'Ready');

// An observed replacement invalidates the old wait even if B never opens.
$a = '10.40.0.3';
$b = '10.40.0.2';
foreach ([[$b], ['10.41.0.1']] as $other) {
    InterfaceFacts::$addresses = [];
    $service->inspectCycle();
    InterfaceFacts::$addresses = $other;
    $discover();
    InterfaceFacts::$addresses = [$a];
    $service->inspectCycle();
    InterfaceFacts::$monotonic += 59999;
    $service->inspectCycle();
    verify($discover()['state'] === 'NotReady');
    InterfaceFacts::$monotonic++;
    $service->inspectCycle();
    verify($discover()['state'] === 'Ready');
}
// A persistent alias is not a replacement. Once it disappears, even a read
// which sees it alone must invalidate the old A before the next poll.
$ungranted = '10.41.0.1';
InterfaceFacts::$addresses = [$a, $ungranted];
$service->inspectCycle();
InterfaceFacts::$addresses = [$ungranted];
$service->inspectCycle();
InterfaceFacts::$addresses = [$a, $ungranted];
$service->inspectCycle();
verify($discover()['state'] === 'Ready');
InterfaceFacts::$addresses = [$a];
$discover();
InterfaceFacts::$addresses = [$ungranted];
$discover();
InterfaceFacts::$addresses = [$a];
$service->inspectCycle();
verify($discover()['state'] === 'NotReady');
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($discover()['state'] === 'Ready');
// A -> B -> A with a fully stable B also resets A. A partial wait cannot survive loss.
InterfaceFacts::$addresses = [$b];
$service->inspectCycle();
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($discover()['state'] === 'Ready');
InterfaceFacts::$addresses = [$a];
$service->inspectCycle();
verify($discover()['state'] === 'NotReady');
InterfaceFacts::$monotonic += 59000;
$service->inspectCycle();
InterfaceFacts::$addresses = [];
$service->inspectCycle();
InterfaceFacts::$monotonic += 2000;
InterfaceFacts::$addresses = [$a];
$service->inspectCycle();
verify($discover()['state'] === 'NotReady');
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify($discover()['state'] === 'Ready');
$refuseUnlink = $path;
$store->locked(static function ($lock) use ($store, $state) {
    $run = new MappingOperation($store, $lock, []);
    $run->state = $state;
    OperationFacts::sampleInterface($run);
    verify($run->blocked && $store->stability->blocked());
    verify(OperationFacts::interfaceFacts($run)['dynamic']['IPv4'] === ['10.40.0.3' => 'Stabilizing']);
    return [];
});
unset($refuseUnlink);
InterfaceFacts::$link = 'Down';
$service->inspectCycle();
verify($discover()['reasons'] === ['LinkDown'] && !file_exists($path));
InterfaceFacts::$link = 'Up';
$service->inspectCycle();
verify($discover()['state'] === 'NotReady' && $store->mappings() === $state && !StaticAnchor::$writes);
unlink($path);
echo "Dynamic poll without mappings, read-only discovery and event recovery passed\n";
