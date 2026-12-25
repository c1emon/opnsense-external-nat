<?php
namespace Clemon\ExternalNat;

// Only installed code and a fresh disposable OPNsense guest.
if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || trim(shell_exec('hostname')) !== 'OPNsense.internal'
    || !str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01')) {
    exit(2);
}
foreach (['MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}

function verify(bool $ok): void
{
    if (!$ok) {
        throw new \RuntimeException('Unexpected lab result');
    }
}

function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $fail;
    if ($fail && $command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        $fail = false;
        return false;
    }
    return \proc_open($command, $spec, $pipes, $cwd, $env);
}

function admin(string $action, ?array $config = null): array
{
    $proc = \proc_open(['php', '/usr/local/opnsense/scripts/external-nat/admin.php', $action],
        [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if ($config) {
        fwrite($pipes[0], json_encode($config, JSON_THROW_ON_ERROR));
    }
    fclose($pipes[0]);
    $reply = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    verify(proc_close($proc) === 0);
    return json_decode($reply, true, 12, JSON_THROW_ON_ERROR);
}

// Fail both independent reads only after the new configuration has committed.
function fileperms($path)
{
    global $failReads, $revokedRevision;
    if ($failReads > 0 && str_ends_with($path, 'state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $revision = $db->querySingle('SELECT revision FROM gateway');
        $db->close();
        if ($revision === $revokedRevision) {
            --$failReads;
            throw new \RuntimeException('Injected read failure');
        }
    }
    return \fileperms($path);
}

$examples = getenv('ENAT_EXAMPLES') ?: __DIR__ . '/../../../external-nat-controller/contracts/gateway/v1/examples';
$body = json_decode(file_get_contents("$examples/create-delete.json"), false, 32, JSON_THROW_ON_ERROR)->steps[1]->request->body;
$mode = $argv[1] ?? 'load';
verify(in_array($mode, ['load', 'reads', 'drift'], true));
$failReads = 0;
$fail = false;
$store = new StateStore();
$service = new MappingService($store);
verify(!$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$config = admin('export');
verify(!$config['rules'] && !$config['maxMappings'] && !$config['maxEndpoints']);
$a = ['name' => 'a', 'families' => ['IPv4'], 'modes' => ['DNAT'], 'protocols' => ['TCP'],
    'addressTypes' => ['Static'], 'addressCategories' => ['Private'], 'externalCIDRs' => ['10.40.0.2/32'],
    'externalPorts' => ['8443'], 'targetCIDRs' => ['10.50.0.10/32'], 'targetPorts' => ['443']];
$b = array_replace($a, ['name' => 'b', 'externalPorts' => ['8444'], 'targetPorts' => ['444']]);
$config['rules'] = [$a, $b, array_replace($a, ['name' => 'duplicate'])];
$config['maxMappings'] = $config['maxEndpoints'] = 2;
admin('commit', $config);
$body->expectedRevision = $store->snapshot()['revision'];
$second = clone $body->upsert[0]->mapping;
$second->mappingId = 'm-b';
$second->externalPort = 8444;
$second->targetPort = 444;
$body->upsert[] = (object)['intent' => 'Create', 'mapping' => $second];
$result = $service->execute('apply', $body);
echo json_encode($result), PHP_EOL;
$records = $store->mappings()['records'];
verify(count(StaticAnchor::read($records)['live']) === 2);
$config = admin('export');
$config['maxMappings'] = $config['maxEndpoints'] = 0;
$config['rules'][0]['enabled'] = false;
verify(admin('commit', $config)['affected'] === [] && $records === $store->mappings()['records']);
$config = admin('export');
$config['rules'][2]['enabled'] = false;
verify(admin('preflight', $config)['affected'] === ['m-a'] && count(StaticAnchor::read($records)['live']) === 2);
if ($mode === 'drift') {
    $changed = $records;
    $changed['@m-b']['entry']['targetAddress'] = '10.50.0.11';
    $store->locked(function ($lock) use ($changed) {
        StaticAnchor::load($changed, $lock);
        return [];
    });
    verify(admin('retry-withdrawals')['revision'] === $config['revision']);
    verify(StaticAnchor::read($changed)['live'] === $changed);
    verify(admin('commit', $config)['affected'] === ['m-a']);
    $rows = $store->mappings()['records'];
    verify($rows['@m-a']['reason'] === 'LocalDenied' && $rows['@m-b']['phase'] === 'Stopped'
        && $rows['@m-b']['deviations'][0]['targetAddress'] === '10.50.0.11'
        && $rows['@m-b']['deviations'][0]['withdrawal'] === 'Verified');
    $config = admin('export');
    $config['rules'] = [];
    verify(admin('commit', $config)['affected'] === []);
} else {
    if ($mode === 'reads') {
        $revokedRevision = (int)$config['revision'] + 1;
        $failReads = 2;
        try {
            $service->configure($config, false);
            throw new \RuntimeException('Unconfirmed configuration reported success');
        } catch (\RuntimeException $error) {
            verify($error->getMessage() === 'Injected read failure' && !$failReads);
        }
        verify(array_keys(StaticAnchor::read($records)['live']) === ['@m-b']);
        verify($store->mappings()['records']['@m-a']['withdraw']);
    } else {
        $fail = true;
        $report = $service->configure($config, false);
        verify(!$fail && $report['committed'] && $report['risks'][0]['mappingIds'] === ['m-a']);
        $stopped = $store->mappings()['records'];
        verify($stopped['@m-a']['withdraw'] && $stopped['@m-a']['phase'] === 'Stopped'
            && $stopped['@m-a']['reason'] === 'LocalDenied' && count(StaticAnchor::read($stopped)['live']) === 2);
        echo "Committed revocation with failed PF load retained risk\n";
    }
    verify(!admin('retry-withdrawals')['risks']);
    $after = $store->mappings()['records'];
    verify(StaticAnchor::read($after)['live'] === ['@m-b' => $records['@m-b']]);
    verify(!$after['@m-a']['withdraw'] && $after['@m-a']['appliedAt'] === $records['@m-a']['appliedAt']);
    $config = admin('export');
    $config['rules'][0]['enabled'] = true;
    admin('commit', $config);
    verify($store->mappings()['records'] === $after && StaticAnchor::read($after)['live'] === ['@m-b' => $records['@m-b']]);
    $config = admin('export');
    $config['rules'] = [];
    verify(admin('commit', $config)['affected'] === ['m-b']);
}
verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
$delete = (object)['expectedRevision' => $store->snapshot()['revision'], 'upsert' => [], 'delete' => ['m-a', 'm-b']];
verify(array_column($service->execute('apply', $delete)['results'], 'outcome') === ['Deleted', 'Deleted']);
verify(!$store->mappings()['records'] && admin('inspect-anchors')['emptyVerified']);
echo "P2.1 $mode passed, declarations and anchor empty\n";
