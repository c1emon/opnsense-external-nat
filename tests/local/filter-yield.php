<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// Advance monotonic time during the first load without sleeping or interrupting its readback.
$clock = 0;
function hrtime(bool $asNumber): int
{
    global $clock;
    verify($asNumber);
    return $clock;
}

$ops = example('static-tcp-udp')[1]->request->body->upsert;
$rule = ['externalPorts' => ['56301'], 'targetPorts' => ['56301'], 'protocols' => ['TCP', 'UDP']] + rule();
configure($store, $service, ['rules' => [$rule]]);
verify(array_column(applyBatch($store, $service, $ops)['results'], 'outcome') === ['Accepted', 'Accepted']);

$advance = static function () use (&$clock) {
    $clock += 4000000000;
};
foreach (['opening', 'repair'] as $phase) {
    StaticAnchor::$live = [];
    StaticAnchor::$afterLoad = $advance;
    $service->inspectCycle();
    verify(count(StaticAnchor::$live) === 1, $phase);
    $key = array_key_first(StaticAnchor::$live);
    $saved = $store->mappings()['records'][$key];
    verify($saved['result'] === 'Succeeded' && !$saved['confirming'] && !$saved['withdraw']);
    $core = fopen(simulatedFilterFile(), 'r+e');
    verify(flock($core, LOCK_EX | LOCK_NB));
    fclose($core);
    $service->inspectCycle();
    verify(count(StaticAnchor::$live) === 2 && $saved === $store->mappings()['records'][$key]);
}
