<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
$state = $store->mappings();
$row = $state['records']['@m-a'];
$live = &StaticAnchor::$live['@m-a'];
$tcp = StaticAnchor::read($state['records'])['reports']['@m-a']['runtime']['rules'];
// Only an exact match, including both protocols, can deduplicate an event.
$store->locked(function ($lock) use ($store, $row, $tcp) {
    $run = new MappingOperation($store, $lock, []);
    $run->state = $store->mappings();
    $bad = [['destinationPort' => 9443] + $tcp[0]];
    [$type, $evidence] = IncidentEvidence::associated($row, $bad)['findings'][0];
    $run->state['incidents'] = [str_repeat('a', 32) => ['reason' => $type, 'items' => [$evidence]]];
    $original = $run->state['incidents'];
    StateStore::publicIncidents($original);
    foreach (['expected', 'observed'] as $side) {
        $invalid = $original;
        unset($invalid[str_repeat('a', 32)]['items'][0][$side]['protocol']);
        $marker = fopen('php://memory', 'w+');
        fwrite($marker, json_encode(['incidents' => $invalid], JSON_THROW_ON_ERROR));
        rejects(fn() => StateStore::markers($marker));
        fclose($marker);
        $snapshot = $store->mappings();
        rejects(fn() => $store->saveMappings(['incidents' => $invalid] + $snapshot));
        verify($store->mappings() === $snapshot);
    }
    $batch = [];
    IncidentRecorder::incident($run, $row, $bad, $batch);
    verify(!$batch && $run->state['incidents'] === $original);
    $other = $row;
    $other['entry']['protocol'] = 'UDP';
    IncidentRecorder::incident($run, $other, $bad, $batch);
    verify(count($run->state['incidents']) === 2);
    return [];
});
$live['filterRules'][0] = str_replace(['proto tcp', ' flags S/SA'], ['proto udp', ''], $live['filterRules'][0]);
$pf = StaticAnchor::read($state['records']);
$split = $pf['reports']['@m-a']['runtime'];
verify(!$pf['live'] && $pf['complete'] && $split['result'] === 'Different');
verify(array_column($split['rules'], 'protocol') === ['TCP', 'UDP']);
verify(!IncidentEvidence::associated($row, $split['rules'])['findings']);
$deviations = IncidentEvidence::deviations($row, $split['rules']);
verify(array_column($deviations, 'protocol') === ['TCP', 'UDP'] && $deviations[1]['address'] === null);
verify(!IncidentEvidence::foreign(['hooks' => true, 'foreign' => $split['rules']], $state, 'vtnet2', true)['findings']);

$live['rdrRules'][0] = str_replace('proto tcp', 'proto udp', $live['rdrRules'][0]);
$udp = StaticAnchor::read($state['records'])['reports']['@m-a']['runtime']['rules'];
verify(array_column($udp, 'protocol') === ['UDP', 'UDP']);
verify(!IncidentEvidence::associated($row, [$udp[0]])['findings']);
$foreign = IncidentEvidence::foreign(['hooks' => true, 'foreign' => $udp], $state, 'vtnet2', true);
verify(array_column($foreign['orphans'], 'protocol') === ['UDP', 'UDP']);
verify(array_column($foreign['findings'], 0) === ['PortViolation']);
$paired = IncidentEvidence::associated($row, $udp);
verify($paired['reason'] === 'IsolationViolation' && $paired['findings'][0][1]['pass'] === $udp[1]);

// Multiple matching filters must all survive the ordering-independent deduplication.
$also = ['source' => '192.0.2.8'] + $udp[1];
$extra = IncidentEvidence::associated($row, [...$udp, $also]);
verify(array_column(array_column($extra['findings'], 1), 'pass') === [$udp[1], $also]);

// Reopen SQLite across a failed shrink and confirm the actual protocol survives.
StaticAnchor::$failLoads = 4;
$service->execute('observe', (object)[]);
$again = new StateStore($dir, "$dir.lock");
$stopped = $again->mappings()['records']['@m-a'];
verify($stopped['phase'] === 'Stopped' && $stopped['entry']['protocol'] === 'TCP');
verify(count($stopped['deviations']) === 1 && $stopped['deviations'][0]['protocol'] === 'UDP'
    && $stopped['deviations'][0]['withdrawal'] === 'Pending');
StaticAnchor::$failLoads = 0;
(new MappingService($again))->inspectCycle();
$clean = $again->mappings();
verify(!$clean['orphans'] && !StaticAnchor::$live);
verify($clean['records']['@m-a']['deviations'][0]['withdrawal'] === 'Verified');
$event = array_values($clean['incidents'])[0];
verify($event['items'][0]['expected']['protocol'] === 'TCP' && $event['items'][0]['observed']['protocol'] === 'UDP');

// An unrelated pending TCP row cannot block a UDP-only event on the same port.
$pending = ['entry' => $row['entry'], 'withdraw' => true, 'deviations' => []];
$check = ['orphans' => [], 'records' => ['@m-a' => $pending]];
$sample = ['complete' => true, 'hooks' => true, 'live' => [], 'reports' => []];
$event = ['items' => [array_replace($foreign['findings'][0][1], ['verified' => true])]];
verify(IncidentResolution::resolved($check, $event, $sample));
$check['records']['@m-a']['entry']['protocol'] = 'UDP';
verify(!IncidentResolution::resolved($check, $event, $sample));
