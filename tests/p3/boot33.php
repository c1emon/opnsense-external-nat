<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
$path = '/root/enat-before-reboot.json';
if (($argv[1] ?? null) === 'prepare') {
    [$store, $service] = guest();
    verify(!file_exists($path));
    $op = example('create-delete')[1]->request->body->upsert[0];
    $op->mapping->externalAddress = '10.0.2.15';
    configure($store, $service, ['rules' => [array_replace(rule(), ['externalCIDRs' => ['10.0.2.15/32']])],
        'maxMappings' => 1, 'maxEndpoints' => 1]);
    applyBatch($store, $service, [$op]);
    $row = $store->mappings()['records']['@m-a'];
    verify($row['result'] === 'Succeeded' && !$row['confirming']);
    verify(file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR)) > 0);
    echo "Saved pre-reboot history\n";
} elseif (($argv[1] ?? null) === 'verify' && getenv('ENAT_DISPOSABLE_LAB') === '1') {
    classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
    $store = new StateStore();
    $expected = json_decode(file_get_contents($path), true, 12, JSON_THROW_ON_ERROR);
    $rows = $store->mappings()['records'];
    verify($rows === ['@m-a' => $expected] && StaticAnchor::read($rows)['live'] === $rows);
    echo "Unchanged successful history and live pair after reboot\n";
} else {
    exit(2);
}
