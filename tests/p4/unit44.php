<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

function fileperms(string $path): int|false
{
    global $fault, $store;
    if (isset($fault) && str_ends_with($path, '/state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $version = $db->querySingle('SELECT revision FROM gateway');
        $db->close();
        if ($version === $fault[0]) {
            $action = $fault[1];
            $fault = $action === 'both' ? [$version, 'readback'] : null;
            if ($action === 'disable') {
                $store->requestDisable();
            } else {
                return false;
            }
        }
    }
    return \fileperms($path);
}

$op = example('create-delete')[1]->request->body->upsert[0];
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
$restore = example('stopped-restore')[3]->request->body->upsert[0];
$submit = fn() => applyBatch($store, $service, [$restore])['results'][0];
$observe = fn() => $service->execute('observe', (object)[]);
$enable = fn() => $service->maintenance('enable', json_encode(['expectedRevision' => $store->mappings()['revision']]));
$disable = fn() => $service->maintenance('disable', '{}');
$resolve = function ($eventId) use ($store, $service) {
    $body = (object)['expectedRevision' => $store->mappings()['revision'], 'eventId' => $eventId];
    $reply = $service->execute('resume', MappingRequest::parse('resume', json_encode($body)));
    MappingChannel::validateResume($body, $reply);
    return $reply;
};
verify($submit()['reason'] === 'NotFound');
applyBatch($store, $service, [$op]);
$original = $store->mappings()['records']['@m-a'];
$bad = ['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.3', 'destinationPort' => 9443, 'device' => 'vtnet2',
    'translation' => ['address' => '10.50.0.11', 'port' => 443]];
StaticAnchor::$modified['@m-a'] = [$bad];
StaticAnchor::$failLoads = 3;
$events = array_column($observe()['protection']['incidents'], 'eventId');
verify(count($events) === 2 && $resolve($events[0])['outcome'] === 'Rejected');
StaticAnchor::$failLoads = 0;
$disable();
verify($resolve('nonexistent')['outcome'] === 'Rejected');
$fault = [(int)$store->mappings()['revision'] + 1, 'readback'];
$reply = $resolve($events[0]);
verify($reply['outcome'] === 'Unknown' && array_column($observe()['protection']['incidents'], 'eventId') === [$events[1]]);
$fault = [(int)$store->mappings()['revision'] + 1, 'disable'];
verify($resolve($events[1])['outcome'] === 'Unknown');
verify(!$observe()['protection']['incidents'] && $submit()['outcome'] === 'Rejected');
$enable();
$stopped = $store->mappings()['records']['@m-a'];
verify($stopped['deviations'][0]['withdrawal'] === 'Verified');
$restore->mapping->metadata = (object)['description' => 'changed'];
verify($submit()['reason'] === 'MetadataMismatch');
unset($restore->mapping->metadata);
InterfaceFacts::$link = 'Unknown';
verify($submit()['outcome'] === 'Rejected');
InterfaceFacts::$link = 'Down';
StaticAnchor::$nat = ['rdr on vtnet2 inet proto tcp from any to 10.40.0.2 port = 8443 -> 10.50.0.12 port 443'];
verify($submit()['reason'] === 'AdminConflict' && $store->mappings()['records']['@m-a'] === $stopped);
StaticAnchor::$nat = [];
$reply = $submit();
verify($reply['reason'] === 'LinkDown' && $reply['effects'] === ['MappingSaved', 'RevisionAdvanced']);
$paused = $store->mappings()['records']['@m-a'];
verify($paused['phase'] === 'Paused' && !$paused['deviations'] && $paused['endpointVersion'] === null);
InterfaceFacts::$link = 'Up';
(new MappingService($store))->inspectCycle();
verify($submit()['outcome'] === 'Unchanged' && StaticAnchor::$live['@m-a']['endpointVersion'] > $original['endpointVersion']);
echo "Scoped resolution, unconfirmed readback, disable race, restore conflict and link recovery passed\n";
$disable();
$enable();
configure($store, $service, ['maxMappings' => 1, 'maxEndpoints' => 0]);
$reply = $submit();
verify($reply['outcome'] === 'Accepted' && $reply['reason'] === 'CapacityExceeded');
verify($observe()['mappings'][0]['waiting'][0]['reason'] === 'CapacityExceeded');
configure($store, $service, ['maxMappings' => 2, 'maxEndpoints' => 1]);
(new MappingService($store))->inspectCycle();
verify(isset(StaticAnchor::$live['@m-a']));
$disable();
$enable();
$reply = applyBatch($store, $service, [$peer, $restore]);
verify(count($reply['results']) === 2 && array_keys(StaticAnchor::$live) === ['@m-a']);
$disable();
$enable();
StaticAnchor::$failLoads = 1;
$reply = applyBatch($store, $service, [$restore], ['m-c']);
verify(array_column($reply['results'], 'outcome') === ['Deleted', 'Accepted']);
$row = $store->mappings()['records']['@m-a'];
verify($row['result'] === 'Failed' && $row['retry']['failures'] === 1);
$state = $store->mappings();
$state['records']['@m-a']['retry']['due'] = time();
$store->locked(fn() => $store->saveMappings($state));
(new MappingService($store))->inspectCycle();
verify(StaticAnchor::$live['@m-a']['endpointVersion'] > $row['endpointVersion']);
StaticAnchor::$modified['@m-a'] = [$bad];
$events = $observe()['protection']['incidents'];
applyBatch($store, $service, [], ['m-a']);
foreach ($events as $event) {
    $reply = $resolve($event['eventId']);
    verify($reply['outcome'] === 'Resolved');
}
verify(!$reply['protection']['incidents'] && !$store->mappings()['records']);
echo "Quota allocation, delete priority, new-version retry and last deletion resolution passed\n";
applyBatch($store, $service, [$op]);
$originalRules = StaticAnchor::$live;
$disable();
$enable();
configure($store, $service, ['maxEndpoints' => 0]);
$old = $store->mappings()['records']['@m-a'];
foreach ([1, 2, 3] as $at) {
    StaticAnchor::$onRead = function () use (&$at, $originalRules) {
        if (--$at === 0) {
            StaticAnchor::$live = $originalRules;
            StaticAnchor::$onRead = null;
        }
    };
    verify($submit()['outcome'] === 'Rejected');
    verify(!StaticAnchor::$live && $store->mappings()['records']['@m-a'] === $old);
}
StaticAnchor::$modified['@m-a'] = [array_replace($bad, ['destination' => '10.40.0.2', 'destinationPort' => 8443])];
verify($submit()['outcome'] === 'Rejected');
verify($store->mappings()['records']['@m-a']['deviations'][0]['targetAddress'] === '10.50.0.11');
configure($store, $service, ['maxEndpoints' => 2]);
verify($submit()['outcome'] === 'Accepted');
applyBatch($store, $service, [$peer]);
StaticAnchor::$modified['@m-a'] = [array_replace($bad, ['destination' => '10.40.0.2'])];
$event = $observe()['protection']['incidents'][0]['eventId'];
StaticAnchor::$failLoads = 5;
StaticAnchor::$modified['@m-c'] = [array_replace($bad, ['destination' => '10.40.0.2', 'destinationPort' => 9555,
    'translation' => ['address' => '10.50.0.77', 'port' => 445]])];
$observe();
$reply = $resolve($event);
verify($reply['outcome'] === 'Resolved' && count($reply['protection']['incidents']) === 1);
verify($submit()['outcome'] === 'Rejected');
StaticAnchor::$failLoads = 0;
(new MappingService($store))->inspectCycle();
$resolve($reply['protection']['incidents'][0]['eventId']);
verify($submit()['outcome'] === 'Accepted');
$restorePeer = (object)['mapping' => $peer->mapping, 'intent' => 'Restore'];
verify(applyBatch($store, $service, [$restorePeer])['results'][0]['outcome'] === 'Accepted');
StaticAnchor::$modified['@m-a'] = [array_replace($bad, ['destination' => '10.40.0.2', 'destinationPort' => 8445])];
$event = $observe()['protection']['incidents'][0]['eventId'];
$peerRules = StaticAnchor::read($store->mappings()['records'])['reports']['@m-c']['runtime']['rules'];
verify($peerRules[0]['destinationPort'] === 8445 && $peerRules[0]['translation'] === ['address' => '10.50.0.10', 'port' => 445]);
StaticAnchor::$failLoads = 2;
$disable();
verify(isset(StaticAnchor::$live['@m-c']) && $resolve($event)['outcome'] === 'Rejected');
StaticAnchor::$failLoads = 0;
StaticAnchor::$live = [];
verify($store->mappings()['records']['@m-c']['withdraw'] && $resolve($event)['outcome'] === 'Rejected');
(new MappingService($store))->inspectCycle();
verify($resolve($event)['outcome'] === 'Resolved');
echo "Stopped residuals blocked at three boundaries, independent incident resolved under peer failure\n";
$enable();
verify($submit()['reason'] === null && StaticAnchor::$live);
$rev = $store->mappings()['revision'];
$fault = [(int)$rev + 1, 'both'];
rejects(fn() => $service->maintenance('retire', json_encode(['expectedRevision' => $rev, 'confirmRetire' => true])));
verify($fault === null && $store->mappings()['retiring'] && !StaticAnchor::$live);
(new MappingService($store))->inspectCycle();
verify($store->mappings()['retiring'] && !StaticAnchor::$live);
echo "Unconfirmed retirement shrank the anchor before the next inspection\n";
