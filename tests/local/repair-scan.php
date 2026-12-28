<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

configure($store, $service, ['rules' => [['externalPorts' => ['8443-8446']] + rule()]]);
$ops = [];
for ($i = 0; $i < 4; ++$i) {
    $op = example('create-delete')[1]->request->body->upsert[0];
    $op->mapping->mappingId = "m-$i";
    $op->mapping->externalPort += $i;
    $op->mapping->targetPort += $i;
    $ops[] = $op;
}
$repair = static fn() => $service->execute('rebind', (object)[]);

// Adding healthy peers before the missing entry must not add full PF reads.
$counts = [];
foreach ([[$ops[0]], array_slice($ops, 1)] as $batch) {
    verify(array_column(applyBatch($store, $service, $batch)['results'], 'outcome') === array_fill(0, count($batch), 'Accepted'));
    $records = $store->mappings()['records'];
    $live = StaticAnchor::$live;
    unset(StaticAnchor::$live[array_key_last($records)]);
    $reads = 0;
    StaticAnchor::$onRead = static function () use (&$reads): void {
        ++$reads;
    };
    $repair();
    StaticAnchor::$onRead = null;
    verify(StaticAnchor::$live == $live && $store->mappings()['records'] === $records);
    $counts[] = $reads;
}
verify($counts[0] > 0 && $counts[0] === $counts[1]);

// Missing does not imply repairable. Unknown conflicts still require a final evidence check.
StaticAnchor::$live = [];
StaticAnchor::$nat = ['unrecognized translation'];
$reads = 0;
$writes = StaticAnchor::$writes;
StaticAnchor::$onRead = static function () use (&$reads): void {
    ++$reads;
};
$repair();
verify($reads === 2 && StaticAnchor::$writes === $writes && !StaticAnchor::$live);
StaticAnchor::$onRead = null;
StaticAnchor::$nat = [];
$repair();
verify(StaticAnchor::$live == $live);

// A candidate that recovered since discovery must not trigger a load.
unset(StaticAnchor::$live['@m-1']);
$writes = StaticAnchor::$writes;
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads, $live): void {
    if (++$reads === 2) {
        StaticAnchor::$live = $live;
    }
};
$repair();
verify($reads >= 2 && StaticAnchor::$writes === $writes && StaticAnchor::$live == $live);
StaticAnchor::$onRead = null;

// A later repair must retain the earlier load in the same anchor.
unset(StaticAnchor::$live['@m-0'], StaticAnchor::$live['@m-2']);
$repair();
verify(StaticAnchor::$writes === $writes + 2 && StaticAnchor::$live == $live && $store->mappings()['records'] === $records);

// A verified rollback and backoff for one entry still allow an independent repair.
unset(StaticAnchor::$live['@m-0'], StaticAnchor::$live['@m-2']);
StaticAnchor::$failLoads = 1;
$repair();
$after = $store->mappings()['records'];
unset($live['@m-0']);
verify(StaticAnchor::$live == $live && $after['@m-0']['retry']['failures'] === 1);
unset($after['@m-0']['retry']);
verify($after === $records);
