<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$live = StaticAnchor::$live;
$before = $store->mappings();
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
$version = fn() => $db->querySingle('PRAGMA user_version');
verify($version() === 9);
$db->exec('DROP TABLE sharing');
$db->exec('PRAGMA user_version=8');
$sharing = [(array)example('static-multiple-entries')[0]->response->body->profiles[0]];
$next = ['sharing' => $sharing] + StateStore::configuration($before);
verify($store->mappings() === $before && !$store->snapshot()['sharing']);
verify(!$service->configure($next, true)['affected'] && $version() === 8);
$db->exec("CREATE TRIGGER outage BEFORE INSERT ON declarations BEGIN SELECT RAISE(ABORT, 'outage'); END");
rejects(fn() => $service->configure($next, false));
verify($version() === 8 && $db->querySingle("SELECT sql FROM sqlite_schema WHERE name='sharing'") === null);
verify($store->mappings() === $before && StaticAnchor::$live === $live);
$db->exec('DROP TRIGGER outage');
verify($service->configure($next, false)['committed']);
$after = $store->mappings();
verify($version() === 9 && $after['sharing'] === $sharing && $after['revision'] === (string)((int)$before['revision'] + 1));
verify($after['records'] === $before['records'] && StaticAnchor::$live === $live);
verify(StaticAnchor::read($after['records'])['live'] === $after['records']);

// A persistent Delete can be interrupted before the PF withdrawal. The next
// observer, startup recovery or inspection only shrinks and retains v8.
configure($store, $service, ['sharing' => []]);
foreach ([['observe', 'recover'], ['inspect']] as $actions) {
    $db->exec('DROP TABLE sharing');
    $db->exec('PRAGMA user_version=8');
    StaticAnchor::$readable = false;
    $failed = applyBatch($store, $service, [], ['m-a']);
    StaticAnchor::$readable = true;
    verify($version() === 8 && $failed['results'][0]['outcome'] === 'Unknown'
        && $store->mappings()['records']['@m-a']['phase'] === 'Deleting' && StaticAnchor::$live);
    $service = new MappingService(new StateStore($dir, "$dir.lock"));
    foreach ($actions as $action) {
        $service->execute($action, (object)[]);
        verify(!StaticAnchor::$live && $version() === 8);
    }
    verify(!$store->mappings()['records']);
    verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted' && $version() === 9);
}

// Rebind can both withdraw and expand. Upgrade only when admitting a new attempt.
$db->exec('DROP TABLE sharing');
$db->exec('PRAGMA user_version=8');
InterfaceFacts::$addresses = [];
$service->execute('rebind', (object)[]);
verify(!StaticAnchor::$live && $version() === 8);
InterfaceFacts::$addresses = ['10.40.0.2'];
$service->execute('rebind', (object)[]);
verify(StaticAnchor::$live && $version() === 9);

// A broken switch is not a grant. Preserve the unreadable bytes through a verified shrink.
$bad = str_replace('"family":', '"family":"IPv6","family":', json_encode($sharing, JSON_THROW_ON_ERROR));
$db->exec("UPDATE sharing SET profiles='$bad'");
rejects(fn() => $store->mappings());
verify($store->mappings(true)['policyUnreadable']);
$db->exec("UPDATE sharing SET profiles='{}'");
rejects(fn() => $store->mappings());
$unknown = $store->mappings(true);
verify($unknown['policyUnreadable'] && !$unknown['rules'] && !$unknown['sharing']);
$reply = $service->execute('apply', (object)['expectedRevision' => $unknown['revision'], 'delete' => ['m-a'], 'upsert' => []]);
verify($reply['results'][0]['outcome'] === 'Deleted' && !$store->mappings(true)['records'] && !StaticAnchor::$live);
verify($db->querySingle('SELECT profiles FROM sharing') === '{}' && $version() === 9);
$db->close();
