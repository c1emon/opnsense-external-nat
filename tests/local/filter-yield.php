<?php
namespace Clemon\ExternalNat;

$clock = 0;
require __DIR__ . '/../support/simulation.php';

// Advance monotonic time without sleeping or interrupting a load or its readback.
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
// Count preparation time, but let the first eligible attempt progress even on a slow device.
foreach (['load', 'preparation'] as $delay) {
    foreach (['opening', 'repair'] as $phase) {
        $before = $store->mappings()['records'];
        StaticAnchor::$live = [];
        if ($phase === 'opening') {
            InterfaceFacts::$link = 'Down';
            $service->inspectCycle();
            InterfaceFacts::$link = 'Up';
        }
        if ($delay === 'load') {
            StaticAnchor::$afterLoad = $advance;
            $service->inspectCycle();
        } else {
            StaticAnchor::$onRead = static function () use ($advance): void {
                StaticAnchor::$onRead = null;
                $advance();
            };
            $service->execute('rebind', (object)[]);
        }
        verify(count(StaticAnchor::$live) === 1, "$phase $delay");
        $key = array_key_first(StaticAnchor::$live);
        $saved = $store->locked(fn() => $store->mappings())['records'][$key];
        verify(($saved['endpointVersion'] === $before[$key]['endpointVersion']) === ($phase === 'repair'));
        verify($saved['result'] === 'Succeeded' && !$saved['confirming'] && !$saved['withdraw']);
        $core = fopen(simulatedFilterFile(), 'r+e');
        verify(flock($core, LOCK_EX | LOCK_NB));
        fclose($core);
        $service->inspectCycle();
        verify(count(StaticAnchor::$live) === 2 && $saved === $store->mappings()['records'][$key]);
    }
}

// Cross the deadline during the second repair's final authorization, after its PF read.
$live = StaticAnchor::$live;
$writes = StaticAnchor::$writes;
StaticAnchor::$live = [];
StaticAnchor::$afterLoad = static function () use ($advance): void {
    RuntimeReader::$onLocalRead = static function () use ($advance): void {
        // The first local read verifies the first load. The next authorizes the second.
        static $reads = 0;
        if (++$reads === 2) {
            RuntimeReader::$onLocalRead = null;
            $advance();
        }
    };
};
$service->execute('rebind', (object)[]);
verify(RuntimeReader::$onLocalRead === null);
verify(StaticAnchor::$writes === $writes + 1, 'late repair started');
$service->inspectCycle();
verify(StaticAnchor::$writes === $writes + 2 && StaticAnchor::$live == $live);

// The remote batch must finish under one expectedRevision even if its first load is slow.
applyBatch($store, $service, [], array_map(static fn($op) => $op->mapping->mappingId, $ops));
StaticAnchor::$afterLoad = $advance;
$reply = applyBatch($store, $service, $ops);
verify(array_column($reply['results'], 'reason') === [null, null] && count(StaticAnchor::$live) === 2);
