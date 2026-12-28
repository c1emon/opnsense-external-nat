<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';
require __DIR__ . '/../support/legacy.php';

$steps = example('static-multiple-entries');
sharedConfig($store, $service, $steps[0]->response->body);
[, $d, $c, $b, $a] = $steps[2]->request->body->upsert;
$direct = example('ipv6-firewall')[3]->request->body->upsert[0];
$vip = $direct->mapping->targetAddress;
$rule = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
configure($store, $service, ['maxMappings' => 5, 'maxEndpoints' => 4,
    'rules' => array_merge($store->mappings()['rules'], [$rule])]);
applyBatch($store, $service, [$a, $b, $c, $direct]);
// Reopening after address loss separates the logical and actual versions.
InterfaceFacts::$addresses = [];
$service->execute('rebind', (object)[]);
InterfaceFacts::$addresses = ['10.40.0.2', '10.40.0.3'];
$service->execute('rebind', (object)[]);
applyBatch($store, $service, [$d]);

// Stop a Direct owner with an unresolved deviation. Its original
// label still associates the altered filter, but cannot make it a matching rule.
$line = StaticAnchor::$live['@direct-tcp']['filterRules'][0];
StaticAnchor::$live['@direct-tcp']['filterRules'][0] = str_replace("$vip port = 443", "$vip port = 444", $line);
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
StaticAnchor::$failLoads = 0;
$before = $store->mappings();
$stopped = $before['records']['@direct-tcp'];
verify($before['sharing'] && $before['incidents'] && $stopped['phase'] === 'Stopped' && $stopped['withdraw']
    && $stopped['deviations'][0]['withdrawal'] === 'Pending');
verify($before['records']['@m-d']['reason'] === 'CapacityExceeded' && $before['records']['@m-d']['endpointVersion'] === null);
verify($before['records']['@m-a']['appliedAt'] !== null
    && $before['records']['@m-a']['endpointVersion'] > $before['records']['@m-a']['mappingVersion']);
// A crash after loading PF can leave a Pending endpoint alongside the successful peers.
$before['records']['@m-c']['result'] = 'Pending';
$before['records']['@m-c']['appliedAt'] = null;
$live = StaticAnchor::$live;
$writes = StaticAnchor::$writes;
foreach (['@m-a' => 'enat_', '@direct-tcp' => 'enat_fw_'] as $key => $prefix) {
    $row = $before['records'][$key];
    $identity = $row['entry']['mappingId'] . ':' . $row['entry']['externalAddress'] . ':' . $row['endpointVersion'];
    $tag = $prefix . substr(hash('sha256', $identity), 0, 16);
    verify(str_contains($live[$key]['filterRules'][0], "label \"$tag\""));
}

$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
$version = fn() => $db->querySingle('PRAGMA user_version');
$upgrade = fn() => $store->locked(fn() => $store->saveMappings($before));
installLegacy($db, $before, 9);
verify($store->mappings() === $before && $version() === 9);

// An ambiguous withdrawal flag must not be silently collapsed during conversion.
$db->exec("UPDATE declarations SET payload='{\"withdraw\":true,' || substr(payload, 2) WHERE mapping_id='m-a'");
rejects(fn() => $store->mappings(true));
rejects($upgrade);
verify($version() === 9);
installLegacy($db, $before, 9);

// A stale but intact caller snapshot cannot overwrite a broken original association.
$db->exec("UPDATE declarations SET endpoint_version=NULL WHERE mapping_id='m-c'");
rejects(fn() => $store->mappings(true));
rejects($upgrade);
verify($version() === 9 && $db->querySingle("SELECT endpoint_version IS NULL FROM declarations WHERE mapping_id='m-c'") === 1);
installLegacy($db, $before, 9);

// A write can succeed at SQL level but fail verification. The entire migration,
// including its DDL and revision bump, must still be reversible at this point.
$db->exec('CREATE TRIGGER drift AFTER UPDATE ON protection BEGIN UPDATE gateway SET revision=revision+1; END');
rejects($upgrade);
verify($version() === 9 && $store->mappings() === $before);
$db->exec('DROP TRIGGER drift');
$after = $upgrade();
$reopened = (new StateStore($dir, "$dir.lock"))->mappings();
verify($version() === 10 && $after === $reopened);
verify(MappingRecord::confirms($after, ['revision' => (string)((int)$before['revision'] + 1)] + $before));
verify($db->querySingle('SELECT count(*) FROM declarations') === 5 && $db->querySingle('SELECT count(*) FROM attempts') === 4);
verify(StaticAllocation::usage($after['records']) === ['mappings' => 5, 'endpoints' => 4]);
verify(StaticAnchor::$writes === $writes && StaticAnchor::$live === $live);
$pf = StaticAnchor::read($after['records']);
verify($pf['complete'] && array_keys($pf['live']) === ['@m-a', '@m-b', '@m-c']
    && $pf['reports']['@direct-tcp']['runtime']['result'] === 'Different');
$db->close();
