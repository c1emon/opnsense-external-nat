<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/simulation.php';
require __DIR__ . '/../support/lab45-build.php';

function file_get_contents($path)
{
    global $products;
    $key = basename($path);
    if (dirname($path) === '/usr/local/opnsense/version' && isset($products[$key])) {
        return json_encode($products[$key], JSON_THROW_ON_ERROR);
    }
    return \file_get_contents($path);
}

function syslog($level, $message): bool
{
    global $isolate;
    if ($level === LOG_CRIT && str_contains($message, 'Isolate')) {
        $isolate = true;
    }
    return true;
}

$products = [
    'core' => ['product_id' => 'opnsense', 'product_arch' => 'amd64', 'product_version' => '26.7'],
    'external-nat' => ['product_id' => 'os-external-nat', 'product_arch' => 'amd64', 'product_version' => '0.6.7'],
];
$snapshot = Snapshot::local($store);
// The current code cannot claim Full using historical product metadata.
$candidate = Snapshot::capabilities($snapshot);
verify($candidate['compatibility'] === 'Unsupported');
$qualified = ['compatibility' => 'Full'] + $candidate;
$full = lab45ExpectedBuild(['--full=0.6.7']);
verifyLab45Build($qualified, $full);
// The historical package and the pre-qualification candidate carry their own Snapshot code.
$historical = ['pluginVersion' => '0.6.6'] + $qualified;
verifyLab45Build($historical, lab45ExpectedBuild([]));
$expected = lab45ExpectedBuild(['--candidate=0.6.7']);
verifyLab45Build($candidate, $expected);
rejects(fn() => verifyLab45Build($candidate, $full));
rejects(fn() => verifyLab45Build($historical, $full));
rejects(fn() => verifyLab45Build($qualified, lab45ExpectedBuild([])));
rejects(fn() => verifyLab45Build($candidate, lab45ExpectedBuild([])));
foreach ([$historical, $qualified, ['pluginVersion' => '0.6.8'] + $candidate,
    ['platformVersion' => '26.7.1'] + $candidate] as $wrong) {
    rejects(fn() => verifyLab45Build($wrong, $expected));
}
rejects(fn() => lab45ExpectedBuild(['--candidate=0.6.8']));
rejects(fn() => lab45ExpectedBuild(['--candidate=0.6.7', 'extra']));
rejects(fn() => lab45ExpectedBuild(['--full=0.6.8']));
rejects(fn() => lab45ExpectedBuild(['--candidate=0.6.7', '--full=0.6.7']));
foreach ([['platformVersion' => '26.7.1'], ['pluginVersion' => '0.6.6'], ['pluginVersion' => '0.6.8'], ['verifiedBuild' => false]] as $other) {
    verify(Snapshot::capabilities($other + $snapshot)['compatibility'] === 'Unsupported');
}
$products['external-nat']['product_version'] = '0.9.0';
$lab = Snapshot::capabilities(Snapshot::local($store));
verifyLab45Build($lab, lab45ExpectedBuild(['--candidate=0.9.0']));
verify(!$lab['profiles']);
rejects(fn() => verifyLab45Build($lab, lab45ExpectedBuild(['--full=0.9.0'])));
$products['external-nat']['product_version'] = '0.10.0';
$lab = Snapshot::capabilities(Snapshot::local($store));
verify($lab['compatibility'] === 'Unsupported' && !$lab['profiles']);
foreach (['core' => 'product_id', 'external-nat' => 'product_arch'] as $product => $field) {
    $original = $products[$product][$field];
    $products[$product][$field] = 'unexpected';
    $wrongBuild = Snapshot::capabilities(Snapshot::local($store));
    verify($wrongBuild['compatibility'] === 'Unsupported' && $wrongBuild['profiles'] === []);
    $products[$product][$field] = $original;
}
$products['external-nat']['product_version'] = '0.6.7';
verifyLab45Build(['pluginVersion' => '0.9.0'] + $candidate, lab45ExpectedBuild(['--candidate=0.9.0']));
$current = ['pluginVersion' => '0.8.1'] + $qualified;
$currentCandidate = ['pluginVersion' => '0.8.1'] + $candidate;
verifyLab45Build($current, lab45ExpectedBuild(['--full=0.8.1']));
verifyLab45Build($currentCandidate, lab45ExpectedBuild(['--candidate=0.8.1']));
rejects(fn() => verifyLab45Build($current, lab45ExpectedBuild(['--candidate=0.8.1'])));
rejects(fn() => verifyLab45Build($currentCandidate, lab45ExpectedBuild(['--full=0.8.1'])));
rejects(fn() => verifyLab45Build($current, lab45ExpectedBuild(['--full=0.8.0'])));
rejects(fn() => lab45ExpectedBuild(['--candidate=0.8.1', '--full=0.8.1']));
verifyLab45Build(['pluginVersion' => '0.8.0'] + $qualified, lab45ExpectedBuild(['--full=0.8.0']));
$prequalification = ['pluginVersion' => '0.8.0'] + $candidate;
verifyLab45Build($prequalification, lab45ExpectedBuild(['--candidate=0.8.0']));
rejects(fn() => verifyLab45Build($current, lab45ExpectedBuild(['--candidate=0.8.0'])));
rejects(fn() => verifyLab45Build($prequalification, lab45ExpectedBuild(['--full=0.8.0'])));
verifyLab45Build(['pluginVersion' => '0.7.0'] + $qualified, lab45ExpectedBuild(['--full=0.7.0']));
verifyLab45Build(['pluginVersion' => '0.7.0'] + $candidate, lab45ExpectedBuild(['--candidate=0.7.0']));
$products['external-nat']['product_version'] = VerifiedBuild::FULL_VERSION;
$status = fn() => Snapshot::status(Snapshot::local($store));
$observe = fn() => $service->execute('observe', (object)[]);
$op = example('create-delete')[1]->request->body->upsert[0];
applyBatch($store, $service, [$op]);
$view = $observe();
verify($status()['health'] === 'Ready' && $status()['changeToken'] === $view['changeToken']);
StaticAnchor::$disabled = true;
$observe();
verify($status()['health'] === 'Degraded' && $status()['changeToken'] === null);
StaticAnchor::$disabled = false;
$observe();
verify($status()['health'] === 'Ready');
InterfaceFacts::$failBinding = true;
$view = $observe();
verify(!$view['coverage']['runtime'] && $status()['health'] === 'Unknown' && $status()['changeToken'] === null);
$observe();
verify($status()['health'] === 'Ready');
$db = new \SQLite3("$dir/state.sqlite");
$rules = $db->querySingle('SELECT rules FROM authorization');
$token = $status()['changeToken'];
$db->exec("UPDATE authorization SET rules='broken'");
verify($status()['changeToken'] === null);
$db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'");
verify($status()['changeToken'] === null);
$next = $observe()['changeToken'];
verify(is_string($next) && $next !== $token);
$db->exec("UPDATE authorization SET rules='broken'");
$rev = $store->mappings(true)['revision'];
$body = (object)['candidates' => [$op->mapping], 'expectedRevision' => '0'];
verify($service->execute('check', $body)['error']['code'] === 'RevisionConflict');
$body->expectedRevision = $rev;
$reply = $service->execute('check', $body);
verify($reply['revision'] === $rev && $reply['results'][0]['decision'] === 'Unknown'
    && $reply['results'][0]['reason'] === 'PolicyUnreadable');
$db->exec("UPDATE authorization SET rules='" . \SQLite3::escapeString($rules) . "'");
verify($status()['changeToken'] === null && $observe()['changeToken'] !== $next);
$db->close();
echo "Readiness invalidation and versioned check under unreadable policy passed\n";
StaticAnchor::$foreign = true;
StaticAnchor::$foreignRules = [
    ['protocol' => 'TCP', 'kind' => 'Rdr', 'device' => 'vtnet3', 'tag' => 'extra', 'source' => 'any',
        'destination' => '10.40.0.2', 'destinationPort' => 8443, 'translation' => ['address' => '10.50.0.99', 'port' => 443]],
    ['protocol' => 'TCP', 'kind' => 'Filter', 'device' => 'vtnet3', 'label' => 'other', 'tagged' => 'extra', 'quick' => true,
        'source' => 'any', 'destination' => '10.50.0.99', 'destinationPort' => 443],
];
StaticAnchor::$failLoads = 3;
$view = $observe();
$events = $status()['protection']['incidents'];
verify(count($events) === 1 && $events[0]['reason'] === 'IsolationViolation' && $events[0]['mappingIds'] === []
    && $view['protection'] === $status()['protection'] && $status()['health'] === 'Degraded');
StaticAnchor::$foreign = false;
StaticAnchor::$foreignRules = [];
StaticAnchor::$failLoads = 0;
$observe();
$body = (object)['expectedRevision' => $store->mappings()['revision'], 'eventId' => $events[0]['eventId']];
$reply = $service->execute('resume', $body);
verify($reply['outcome'] === 'Resolved');
MappingChannel::validateResume($body, $reply);
foreach ([['revision' => $body->expectedRevision], ['eventId' => 'other'], ['outcome' => 'Accepted'],
    ['results' => []], ['protection' => ['complete' => false] + $reply['protection']],
    ['protection' => ['incidents' => $events] + $reply['protection']]] as $change) {
    rejects(fn() => MappingChannel::validateResume($body, $change + $reply));
}
$isolate = false;
rename("$dir/state.sqlite", "$dir/offline");
try {
    rejects(fn() => $service->maintenance('disable', '{}'));
    verify($store->disabling() && $isolate);
} finally {
    rename("$dir/offline", "$dir/state.sqlite");
}
(new MappingService($store))->inspectCycle();
verify($status()['protection']['emergencyDisabled'] && !StaticAnchor::$live);
echo "Unassociated isolation violation, malformed resume replies and emergency outage handoff passed\n";
$emergency = example('emergency-restore');
$view = $observe();
verify($view['protection'] === (array)$emergency[2]->response->body->protection
    && $view['mappings'][0]['phase'] === $emergency[2]->response->body->mappings[0]->phase);
$service->maintenance('enable', json_encode(['expectedRevision' => $view['revision']]));
$view = $observe();
verify($view['protection'] === (array)$emergency[4]->response->body->protection && !StaticAnchor::$live);
$reply = applyBatch($store, $service, $emergency[5]->request->body->upsert);
verify($reply['results'][0]['outcome'] === $emergency[5]->response->body->results[0]->outcome);
$incident = example('incident-save-failure')[2]->response->body;
StaticAnchor::$modified['@m-a'] = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2',
    'destinationPort' => 9443, 'device' => 'vtnet2', 'translation' => ['address' => '10.50.0.10', 'port' => 443]]];
$db = new \SQLite3("$dir/state.sqlite");
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
$view = $observe();
verify($view['mappings'][0]['phase'] === $incident->mappings[0]->phase && !$view['protection']['complete']
    && $view['protection'] === $status()['protection'] && $status()['health'] === 'Degraded'
    && $view['protection']['incidents'][0]['reason'] === $incident->protection->incidents[0]->reason
    && in_array($incident->risks[0]->reason, array_column($view['risks'], 'reason'), true));
$db->exec('DROP TRIGGER outage');
$db->close();
$view = $observe();
verify($view['protection']['complete'] && !StaticAnchor::$live);
applyBatch($store, $service, [], ['m-a']);
$body = example('stopped-resume')[6]->request->body;
$body->eventId = $view['protection']['incidents'][0]['eventId'];
$body->expectedRevision = $store->mappings()['revision'];
$reply = $service->execute('resume', $body);
verify($reply['outcome'] === example('stopped-resume')[6]->response->body->outcome);
$orphan = example('orphan-filter')[0]->response->body->risks[0];
StaticAnchor::$foreign = true;
StaticAnchor::$foreignRules = [['protocol' => 'TCP', 'kind' => 'Filter', 'destination' => '10.50.0.99', 'destinationPort' => 443]];
StaticAnchor::$failLoads = 3;
$risk = $observe()['risks'][0];
verify($risk['scope'] === $orphan->scope && $risk['mappingIds'] === $orphan->mappingIds
    && $risk['deviations'][0]['targetAddress'] === $orphan->deviations[0]->targetAddress
    && $risk['deviations'][0]['externalPort'] === null);
echo "Shared emergency, incident persistence failure, deleted event and orphan cases passed\n";
