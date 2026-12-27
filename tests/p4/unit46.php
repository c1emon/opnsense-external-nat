<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

function fwrite($stream, string $data): int|false
{
    global $shortWrites, $partial;
    if (!empty($shortWrites) && str_contains($data, '"incidents"')) {
        --$shortWrites;
        return $partial ? \fwrite($stream, substr($data, 0, 11)) : 0;
    }
    return \fwrite($stream, $data);
}

$op = example('create-delete')[1]->request->body->upsert[0];
$restore = example('stopped-restore')[3]->request->body->upsert[0];
$observe = fn() => (new MappingService($store))->execute('observe', (object)[]);
$row = fn() => $store->mappings(true)['records']['@m-a'];
$stop = function () use ($service, $store) {
    $service->maintenance('disable', '{}');
    $service->maintenance('enable', json_encode(['expectedRevision' => $store->mappings()['revision']]));
};
$db = new \SQLite3("$dir/state.sqlite");
$rules = $db->querySingle('SELECT rules FROM authorization');
configure($store, $service, ['maxEndpoints' => 0]);
applyBatch($store, $service, [$op]);
foreach (['CapacityExceeded', 'NoAddress'] as $reason) {
    if ($reason === 'NoAddress') {
        $stop();
        InterfaceFacts::$addresses = [];
        applyBatch($store, $service, [$restore]);
    }
    $before = $row();
    verify($before['reason'] === $reason && StaticAllocation::waiting($before));
    $db->exec("UPDATE authorization SET rules='broken'");
    rejects(fn() => (new MappingService($store))->inspectCycle());
    verify($observe()['mappings'][0]['reasons'] === ['EvidenceIncomplete'] && $row() === $before);
    $db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'");
    InterfaceFacts::$addresses = ['10.40.0.2', '10.40.0.3'];
    if ($reason === 'CapacityExceeded') {
        configure($store, $service, ['maxEndpoints' => 1]);
    }
    (new MappingService($store))->inspectCycle();
    verify($row()['result'] === 'Succeeded' && isset(StaticAnchor::$live['@m-a']));
}
echo "Waiting and paused declarations survived unreadable policy and recovered\n";

$bad = ['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2', 'destinationPort' => 9443, 'device' => 'vtnet2',
    'translation' => ['address' => '10.50.0.10', 'port' => 443]];
$live = StaticAnchor::$live;
$stop();
configure($store, $service, ['maxEndpoints' => 2]);
$peer = (object)['intent' => 'Create', 'mapping' => example('check-association')[0]->request->body->candidates[2]];
applyBatch($store, $service, [$peer]);
$reads = 0;
StaticAnchor::$onRead = function () use (&$reads, $live, $bad) {
    if (++$reads === 2) {
        StaticAnchor::$live += $live;
    } elseif ($reads === 5) {
        StaticAnchor::$modified['@m-a'] = [$bad];
        StaticAnchor::$nat = ['rdr on vtnet2 inet proto tcp from any to 10.40.0.2 port = 8445 -> 10.50.0.12 port 445'];
        StaticAnchor::$onRead = null;
    }
};
$view = $observe();
verify($reads === 5 && count($view['protection']['incidents']) === 1 && $row()['withdraw']);
verify($store->mappings()['records']['@m-c']['reason'] === 'AdminConflict');
StaticAnchor::$nat = [];
StaticAnchor::$modified = [];
verify(applyBatch($store, $service, [$restore])['results'][0]['outcome'] === 'Rejected');
$observe();
verify($store->mappings()['records']['@m-c']['phase'] === 'Stopped' && !StaticAnchor::$live);
function resolveOne(StateStore $store, MappingService $service): void
{
    $state = $store->mappings();
    verify(count($state['incidents']) === 1);
    verify($service->execute('resume', (object)['expectedRevision' => $state['revision'],
        'eventId' => array_key_first($state['incidents'])])['outcome'] === 'Resolved');
}
resolveOne($store, $service);
echo "Late violation after withdrawal required explicit resolution\n";

foreach ([[1, false], [1, true], [2, in_array('--partial', $argv, true)]] as [$failures, $partial]) {
    $shortWrites = $failures;
    verify(applyBatch($store, $service, [$restore])['results'][0]['reason'] === null);
    $inject = function () use ($bad, $db) {
        StaticAnchor::$modified['@m-a'] = [$bad];
        $db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
    };
    if ($failures === 2 && $partial) {
        $live = StaticAnchor::$live;
        $stop();
        $reads = 0;
        StaticAnchor::$onRead = function () use (&$reads, $live, $inject) {
            if (++$reads === 2) {
                StaticAnchor::$live = $live;
            } elseif ($reads === 5) {
                StaticAnchor::$onRead = null;
                $inject();
            }
        };
    } else {
        $inject();
    }
    $view = $observe();
    verify(!$shortWrites && !$view['protection']['complete'] && !StaticAnchor::$live && !StaticAnchor::$modified
        && in_array('SaveFailed', array_column($view['risks'], 'reason'), true));
    $db->exec('DROP TRIGGER outage');
    verify(count($view['protection']['incidents']) === 1);
    $deviation = $view['mappings'][0]['deviations'][0];
    verify($deviation['externalPort'] === 9443 && $deviation['withdrawal'] === 'Pending'
        && $view['mappings'][0]['phase'] === $row()['phase']);
    if ($failures === 2) {
        $fresh = new MappingService(new StateStore($dir, $dir . '.lock'));
        rejects(fn() => $fresh->inspectCycle());
        rejects(fn() => $fresh->execute('resume', (object)['expectedRevision' => $store->snapshot()['revision'],
            'eventId' => $view['protection']['incidents'][0]['eventId']]));
        rejects(fn() => $fresh->maintenance('enable', json_encode(['expectedRevision' => $store->snapshot()['revision']])));
        rejects(fn() => applyBatch($store, $fresh, [$restore]));
        $later = $fresh->execute('observe', (object)[]);
        verify(!$later['protection']['complete'] && !StaticAnchor::$live
            && in_array('SaveFailed', array_column($later['risks'], 'reason'), true));
    } else {
        (new MappingService($store))->inspectCycle();
        verify($row()['phase'] === 'Stopped' && !StaticAnchor::$live);
        verify(array_key_first($store->mappings()['incidents']) === $view['protection']['incidents'][0]['eventId']);
        verify(applyBatch($store, $service, [$restore])['results'][0]['outcome'] === 'Rejected');
        resolveOne($store, $service);
    }
}
$db->close();
echo "SQLite refusal plus short stop-marker writes never reopened the old endpoint\n";
