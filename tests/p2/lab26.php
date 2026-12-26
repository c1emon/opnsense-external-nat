<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$first = example('create-delete')[1]->request->body->upsert[0];
$second = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 2, 'maxEndpoints' => 2]);
applyBatch($store, $service, [$first, $second]);
$db = new \SQLite3('/usr/local/var/external-nat/state.sqlite');
$db->enableExceptions(true);
foreach (['10.50.0.11', '10.50.0.12'] as $index => $target) {
    $before = $store->mappings();
    $changed = $before['records'];
    $changed['@m-a']['entry']['targetAddress'] = $target;
    $store->locked(function ($lock) use ($changed) {
        StaticAnchor::load($changed, $lock);
        return [];
    });
    $db->exec("CREATE TRIGGER lab_stop BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'lab'); END");
    try {
        $view = $service->execute('observe', (object)[]);
        verify($view['risks'] && !$view['coverage']['risks'] && $before === $store->mappings());
        verify(array_keys(StaticAnchor::read($before['records'])['live']) === ['@m-c']);
    } finally {
        $db->exec('DROP TRIGGER lab_stop');
    }
    $row = $service->execute('observe', (object)[])['mappings'][0];
    verify($row['phase'] === 'Stopped' && $row['deviations'][$index]['targetAddress'] === $target
        && $row['deviations'][$index]['withdrawal'] === 'Verified');
}
$db->close();
clearLab($store, $service);
echo "PF containment on failed storage, retained peer and repeated deviation recovery passed\n";
