<?php
// Fail the independent SQLite read after COMMIT, never the transaction itself.
namespace Clemon\ExternalNat;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || trim(shell_exec('hostname')) !== 'OPNsense.internal'
    || !str_contains(shell_exec('ifconfig vtnet0'), '52:54:00:00:77:00')) {
    exit(2);
}
foreach (['MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}

function fileperms($path)
{
    global $failures;
    if ($failures > 0 && str_ends_with($path, 'state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $row = json_decode($db->querySingle('SELECT payload FROM static_state'), true)['records']['@m-a'] ?? null;
        $db->close();
        if ($row && $row['result'] === 'Succeeded') {
            --$failures;
            throw new \RuntimeException('Injected post-commit read failure');
        }
    }
    return \fileperms($path);
}

function verify($ok)
{
    if (!$ok) {
        throw new \RuntimeException('Unconfirmed lab result');
    }
}
$store = new StateStore();
$service = new MappingService($store);
$sample = json_decode(file_get_contents(__DIR__ . '/../../contracts/gateway/v1/examples/create-delete.json'));
foreach ([1 => 'Match', 2 => 'Missing', 3 => 'Missing'] as $count => $runtime) {
    $s = $store->mappings();
    verify(!$s['records'] && $s['grant'] === StaticPolicy::grant('10.40.0.2', '10.50.0.10', '8443:443,8444:444'));
    $request = $sample->steps[1]->request->body;
    $request->expectedRevision = $s['revision'];
    $failures = $count;
    $result = $service->execute('apply', $request);
    $first = $result['results'][0];
    verify($first['outcome'] === 'Accepted' && $first['mappingVersion'] !== null);
    $effects = $first['effects'];
    verify(in_array('RecoveryBlocked', $effects, true) === ($count === 2));
    verify(in_array('WithdrawalVerified', $effects, true) === ($count !== 1));
    echo "failures=$count effects=" . implode(',', $effects) . "\n";
    if ($count === 3) {
        verify(!empty($result['risks']));
        verify(!array_diff(['MappingSaved', 'OpeningStarted', 'RevisionAdvanced', 'WithdrawalVerified'], $first['effects']));
        verify(StaticAnchor::read($store->mappings()['records'])['live'] === []);
        $result = (new MappingService(new StateStore()))->execute('observe', (object)[]);
    } else {
        verify(!$result['risks'] && in_array('CommitSaved', $effects, true));
    }
    verify(!$failures);
    $actual = $store->mappings()['records']['@m-a'] ?? null;
    verify($actual['result'] === 'Succeeded' && $actual['appliedAt'] !== null);
    verify($actual['phase'] === ($count === 1 ? 'Active' : 'Stopped'));
    verify(StaticAnchor::read(['@m-a' => $actual])['reports']['@m-a']['runtime']['result'] === $runtime);
    $delete = $sample->steps[3]->request->body;
    $delete->expectedRevision = $result['revision'];
    verify($service->execute('apply', $delete)['results'][0]['outcome'] === 'Deleted');
    echo "Post-commit failures=$count: $runtime, history retained, deleted\n";
}

// Fail the first load only. It must not be followed by another create in this batch.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $failLoad;
    if (!empty($failLoad) && $command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        $failLoad = false;
        return false;
    }
    return \proc_open($command, $spec, $pipes, $cwd, $env);
}

$second = json_decode(file_get_contents(__DIR__ . '/../../contracts/gateway/v1/examples/local-denial.json'));
$body = $second->steps[1]->request->body;
$request->expectedRevision = $store->snapshot()['revision'];
$request->upsert[] = $body->upsert[0];
$failLoad = true;
$batch = $service->execute('apply', $request);
verify(!$failLoad && !$batch['risks'] && $batch['results'][0]['outcome'] === 'Accepted'
    && $batch['results'][1]['reason'] === 'ExecutionBlocked');
$view = $service->execute('observe', (object)[]);
verify(!$view['risks'] && count($view['mappings']) === 1
    && $view['mappings'][0]['endpoints'][0]['commit']['result'] === 'Failed');
$body->expectedRevision = $view['revision'];
verify($service->execute('apply', $body)['results'][0]['outcome'] === 'Accepted');
$view = $service->execute('observe', (object)[]);
verify($view['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Missing'
    && $view['mappings'][1]['endpoints'][0]['runtime']['result'] === 'Match');
$delete->delete[] = 'm-b';
$delete->expectedRevision = $view['revision'];
verify(array_column($service->execute('apply', $delete)['results'], 'outcome') === ['Deleted', 'Deleted']);
echo "Load failure: batch halted, independent next request succeeded, bulk withdrawal verified\n";
