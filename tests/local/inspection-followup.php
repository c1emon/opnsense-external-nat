<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
applyBatch($store, $service, [$op]);
$service->inspectCycle();
$hint = $store->hint->get();
verify(isset($hint['lastSuccessTick']) && !isset($hint['pendingInspection']));
$previous = gmdate('c', time() - 20);
$store->locked(fn() => [$store->hint->set(['lastSuccess' => $previous, 'lastSuccessTick' => $hint['lastSuccessTick'] - 20] + $hint)]);

// Fail only after the observation lock has been released and recalculation begins.
InterfaceFacts::$monotonic += 60000;
$injected = false;
StaticAnchor::$onRead = static function () use ($store, &$injected) {
    if (isset($store->hint->get()['pendingInspection'])) {
        $injected = StaticAnchor::$disabledOnce = true;
    }
};
rejects(fn() => $service->inspectCycle());
$inspection = ManagementStatus::read($store)['inspection'];
verify($injected && !$inspection['fresh'] && $inspection['failure'] === 'EvidenceIncomplete');
verify($inspection['lastSuccess'] === $previous && $store->hint->get()['lastSuccessTick'] === $hint['lastSuccessTick'] - 20);
StaticAnchor::$onRead = null;
$service->inspectCycle();
$inspection = ManagementStatus::read($store)['inspection'];
verify($inspection['fresh'] && $inspection['lastSuccess'] !== $previous);

// A delayed failure from an older cycle cannot invalidate the new cycle.
$store->locked(function () use ($store) {
    $newer = ['pendingInspection' => 200] + $store->hint->get();
    $store->hint->set($newer);
    Reconciliation::finishInspection($store, 100, false);
    verify($store->hint->get() === $newer);
    return [];
});
