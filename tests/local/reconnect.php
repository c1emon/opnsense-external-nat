<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
$create = MappingRequest::parse('apply', json_encode(['expectedRevision' => $store->snapshot()['revision'],
    'upsert' => [$op], 'delete' => []], JSON_THROW_ON_ERROR));
$service->execute('apply', $create); // discard response
$again = fn() => new MappingService(new StateStore($dir, "$dir.lock"));
$observe = fn() => $again()->execute('observe', (object)[]);
$before = $store->mappings();
verify($before['records']['@m-a']['result'] === 'Succeeded' && count($observe()['mappings']) === 1);
$store->locked(function () use ($observe) {
    rejects($observe);
    return [];
});
verify($before === $store->mappings());

$wrong = [
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 8443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.11', 'port' => 443],
];
StaticAnchor::$modified['@m-a'] = [$wrong];
StaticAnchor::$failLoads = 3;
$view = $observe();
$stopped = $view['mappings'][0];
verify(!$view['protection']['incidents'] && $stopped['phase'] === 'Stopped'
    && $stopped['mappingVersion'] === $before['records']['@m-a']['mappingVersion']
    && $stopped['mapping'] === $before['records']['@m-a']['entry']);
verify($view['risks'][0]['scope'] === 'Mappings' && $view['risks'][0]['mappingIds'] === ['m-a']
    && $view['risks'][0]['reason'] === 'PendingOperation');
$b = $stopped['deviations'][0];
verify($b['targetAddress'] === '10.50.0.11' && $b['targetPort'] === 443 && $b['withdrawal'] === 'Pending');
StaticAnchor::$failLoads = 0;
$again()->inspectCycle();
verify(!$observe()['risks'] && !StaticAnchor::$live && StaticAllocation::usage($store->mappings()['records'])
    === ['mappings' => 1, 'endpoints' => 0]);
$b['withdrawal'] = 'Verified';
verify($observe()['mappings'][0]['deviations'] === [$b]);
$restore = example('stopped-restore')[3]->request->body->upsert[0];
verify(applyBatch($store, $again(), [$restore])['results'][0]['outcome'] === 'Accepted');
StaticAnchor::$modified['@m-a'] = [[
    'protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443,
    'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.11', 'port' => 443],
]];
StaticAnchor::$failLoads = 3;
$view = $observe();
verify($view['risks'] && $view['mappings'][0]['phase'] === 'Stopped');
$events = $view['protection']['incidents'];
verify(count($events) === 1);
StaticAnchor::$failLoads = 0;
$again()->inspectCycle();
$row = $store->mappings()['records']['@m-a'];
verify(!$observe()['risks'] && !StaticAnchor::$live && $row['entry'] === $before['records']['@m-a']['entry']);
verify($row['deviations'][0]['targetAddress'] === '10.50.0.11' && $row['deviations'][0]['withdrawal'] === 'Verified');
verify(applyBatch($store, $again(), [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
verify($observe()['protection']['incidents'] === $events);
$resume = (object)['expectedRevision' => $store->snapshot()['revision'], 'eventId' => $events[0]['eventId']];
$again()->execute('resume', $resume); // discard response, then reconcile by event ID
verify(!$observe()['protection']['incidents']);
$empty = $store->mappings();
foreach (['resume' => $resume, 'apply' => $create] as $action => $request) {
    verify(isset($again()->execute($action, $request)['error']));
    verify($store->mappings() === $empty && !StaticAnchor::$live);
}
echo "Reconnect, lock contention, pending drift, lost replies and stale writes passed\n";
