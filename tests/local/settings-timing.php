<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$initial = StateStore::configuration($store->mappings());
verify($initial['stabilitySeconds'] === 60 && $initial['inspectionMinutes'] === 1);
foreach (['stabilitySeconds' => 86400, 'inspectionMinutes' => 1440] as $field => $limit) {
    foreach ([null, false, 0, -1, 1.5, '1', $limit + 1, PHP_INT_MAX, 1e25] as $bad) {
        rejects(fn() => $service->configure([$field => $bad] + $initial, true));
    }
    foreach ([1, $limit] as $value) {
        $service->configure([$field => $value] + $initial, true);
    }
}
verify(StateStore::configuration($store->mappings()) === $initial);
$dynamic = ['addressTypes' => ['Dynamic']] + rule();
configure($store, $service, ['stabilitySeconds' => 120, 'inspectionMinutes' => 5, 'rules' => [$dynamic]]);
$state = simulatedStore($dir)->mappings();
verify($state['inspectionMinutes'] === 5 && $state['stabilitySeconds'] === 120);
$pending = "$dir/pending";
$worker = tmpfile();
$tick = static fn(int $minute) => InspectionWorker::tick($store, $pending, $worker, $minute);
$last = static fn() => stream_get_contents($worker, -1, 0);
$ip = '10.40.0.2';
InterfaceFacts::$addresses = [$ip];
$address = static fn() => $store->locked(static fn() =>
    $store->stability->observe($store->mappings(), InterfaceFacts::current(...)))['dynamic']['IPv4'][$ip];
$tick(100);
verify($last() === '100' && $address() === 'Stabilizing');
InterfaceFacts::$monotonic += 60000;
$tick(101);
verify($last() === '100' && $address() === 'Stabilizing');
InterfaceFacts::$monotonic += 60000;
$tick(102);
verify($last() === '100' && $address() === 'Available');
InterfaceFacts::$monotonic += 90001;
$tick(104);
verify($last() === '100' && $address() === 'Stabilizing');
$tick(105);
verify($last() === '105');
touch($pending);
$tick(106);
verify(!file_exists($pending) && $last() === '106');
InterfaceFacts::$monotonic += 60000;
$tick(107);
configure($store, $service, ['stabilitySeconds' => 10]);
verify($address() === 'Stabilizing');
$tick(108);
InterfaceFacts::$monotonic += 10000;
verify($address() === 'Stabilizing');
$tick(109);
verify($address() === 'Available');
configure($store, $service, ['inspectionMinutes' => 6]);
verify($address() === 'Stabilizing');
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
applyBatch($store, $service, [$op]);
verify(InspectionWorker::intervalMinutes($store->mappings()) === 1);
InterfaceFacts::$addresses[] = '10.40.0.3';
$tick(110);
array_pop(InterfaceFacts::$addresses);
$tick(111);
verify(is_array($store->mappings()['records']['@m-a']['reset']));
configure($store, $service, ['stabilitySeconds' => 15]);
verify($store->mappings()['records']['@m-a']['reset'] === true);
$tick(112);
InterfaceFacts::$monotonic += 14999;
$tick(113);
verify(!StaticAnchor::$live);
InterfaceFacts::$monotonic++;
$tick(114);
verify(count(StaticAnchor::$live) === 1);

$state = $store->mappings();
$state['rollbackId'] = bin2hex(random_bytes(16));
$state['audit'] = str_repeat('1', 64);
$state = $store->locked(fn() => $store->saveMappings($state));
foreach (['stabilitySeconds', 'inspectionMinutes'] as $field) {
    $change = [$field => 1] + StateStore::configuration($state);
    rejects(fn() => $service->configure($change, true));
    rejects(fn() => $service->configure($change, false));
}
verify($store->mappings() === $state);
