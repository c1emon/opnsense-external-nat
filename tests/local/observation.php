<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
$state = $store->mappings();
$live = StaticAnchor::read($state['records']);
$before = StaticAnchor::$writes;
$facts = InterfaceFacts::current('wan');
$local = RuntimeReader::localAddresses();
$project = fn($pf, $binding) => MappingView::project($state, $pf, $binding, $local, [], false, time(), new StaticSharing());
$result = fn($view) => $view['mappings'][0]['endpoints'][0]['runtime']['result'];
$view = $project($live, $facts);
verify($result($view) === 'Match' && !$view['blocked'] && $view['runtimeKnown']);
$unknown = $project($live, null);
verify($result($unknown) === 'Unknown' && !$unknown['runtimeKnown']);
$sample = MappingView::sample($view, $facts, $local, $live);
verify(isset($view['mappings'][0]['endpoints'][0]['runtime']['checkedAt']));
verify(!isset($sample[0]['mappings'][0]['endpoints'][0]['runtime']['checkedAt']));

$partial = $live;
$partial['reports']['@m-a']['runtime']['result'] = 'Missing';
$partial['reports']['@m-a']['runtime']['rules'] = [['kind' => 'Rdr']];
verify($result($project($partial, $facts)) === 'Mismatch');
verify(PfObservation::ordinaryMissing($partial['reports']['@m-a']));
$partial['reports']['@m-a']['runtime']['rules'] = [];
verify($result($project($partial, $facts)) === 'Missing');

$row = $state['records']['@m-a'];
verifyAnchorDrift($row, StaticAnchor::read(...));
$drift = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.3', 'destinationPort' => 9555,
    'device' => 'vtnet3', 'translation' => ['address' => '10.50.0.99', 'port' => 443]]];
$classified = IncidentEvidence::associated($row, $drift);
verify($classified['reason'] === 'PortViolation');
verify(array_column($classified['findings'], 0) === ['PortViolation', 'IsolationViolation']);
verify(IncidentEvidence::deviations($row, $drift)[0]['targetAddress'] === '10.50.0.99');
verify($store->mappings() === $state && StaticAnchor::$writes === $before);
StaticAnchor::$live['@m-a']['filterRules'] = ['unparseable'];
$incomplete = StaticAnchor::read($state['records']);
verifyUnparseableFilter($incomplete);
verify($result($project($incomplete, $facts)) === 'Mismatch');
