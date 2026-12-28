<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$steps = example('static-multiple-entries');
sharedConfig($store, $service, $steps[0]->response->body);
[$e, $d, $c, $b, $a] = $steps[2]->request->body->upsert;
verify(array_column(applyBatch($store, $service, [$a, $b, $c])['results'], 'reason') === [null, null, null]);
$rows = $store->mappings()['records'];
$pairs = StaticAnchor::$live;
$lines = explode("\n", trim(StaticAnchor::render($rows)));
verify(count($lines) === 6);
$tags = [];
foreach (array_keys($rows) as $i => $key) {
    $entry = $rows[$key]['entry'];
    verify(preg_match('/ tag (enat_[0-9a-f]{16}) -> /', $lines[$i], $m) === 1);
    $tag = $tags[$key] = $m[1];
    verify(str_contains($lines[$i], "to {$entry['externalAddress']} port {$entry['externalPort']} tag $tag -> 10.92.0.40 port 56301"));
    verify(str_contains($lines[$i + 3], "to 10.92.0.40 port 56301 tagged $tag keep state label \"$tag\""));
}
verify(count(array_unique($tags)) === count($rows));
verify(StaticAnchor::read($rows)['live'] === $rows);

// Matching the same VIP and port cannot identify a filter across two owners.
$pass = $pairs['@m-b']['filterRules'][0];
StaticAnchor::$live['@m-b']['filterRules'][0] = str_replace("tagged {$tags['@m-b']}", "tagged {$tags['@m-a']}", $pass);
$pf = StaticAnchor::read($rows);
verify(!$pf['complete'] && !$pf['removable'] && isset($pf['live']['@m-c']));
verify($pf['reports']['@m-a']['runtime']['result'] === 'Different'
    && $pf['reports']['@m-b']['runtime']['result'] === 'Missing');
StaticAnchor::$live = $pairs;

// Failed shrink leaves the pending ownership and capacity reserved. Retry
// removes only its own pair, without filling a missing peer as a side effect.
StaticAnchor::$failLoads = 1;
$reply = applyBatch($store, $service, [], ['m-b']);
$pending = $store->mappings()['records'];
verify($reply['results'][0]['outcome'] === 'Unknown' && $reply['risks']);
verify($pending['@m-b']['phase'] === 'Deleting' && $pending['@m-b']['withdraw'] && StaticAnchor::$live === $pairs);
verify(StaticAllocation::usage($pending) === ['mappings' => 3, 'endpoints' => 3]);
rejects(fn() => configure($store, $service, ['sharing' => []]));
unset(StaticAnchor::$live['@m-c']);
verify(applyBatch($store, $service, [], ['m-b'])['results'][0]['outcome'] === 'Deleted');
verify(StaticAnchor::$live === ['@m-a' => $pairs['@m-a']]);
$service->execute('rebind', (object)[]);
verify(StaticAnchor::$live === array_diff_key($pairs, ['@m-b' => true]));
verify($store->mappings()['records'] === array_diff_key($rows, ['@m-b' => true]));

// An administrator rule excludes only its own external tuple.
StaticAnchor::$nat = ['rdr on vtnet2 inet proto tcp from any to 10.40.0.2 port = 56302 -> 10.92.0.55 port 56302'];
$service->execute('observe', (object)[]);
$after = $store->mappings()['records'];
verify($after['@m-c']['phase'] === 'Stopped' && $after['@m-c']['reason'] === 'AdminConflict');
verify(StaticAnchor::$live === ['@m-a' => $pairs['@m-a']] && $after['@m-a'] === $rows['@m-a']);
verify(!$service->maintenance('disable', '{}')['risks'] && !StaticAnchor::$live);
