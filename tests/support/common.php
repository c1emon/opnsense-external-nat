<?php
namespace Clemon\ExternalNat;

function simulatedFilterFile(): string
{
    static $path;
    if (!isset($path)) {
        $path = tempnam(sys_get_temp_dir(), 'enat-filter-');
        verify($path !== false && chmod($path, 0600));
        register_shutdown_function(static fn() => unlink($path));
    }
    return $path;
}

function simulatedStore(string $dir): StateStore
{
    return new StateStore($dir, "$dir.lock", simulatedFilterFile());
}

function verify(bool $ok, string $message = ''): void
{
    if (!$ok) {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
        throw new \RuntimeException(basename($caller['file']) . ':' . $caller['line'] . ' ' . $message);
    }
}

function rejects(callable $operation): void
{
    try {
        $operation();
    } catch (\Exception) {
        return;
    }
    verify(false, 'Expected rejection');
}

// Run the same fixed-version checks against the simulator and the PF text reader.
function verifyAnchorDrift(array $row, callable $read): void
{
    $rules = $read(['@m-a' => $row])['reports']['@m-a']['runtime']['rules'];
    verify(array_column($rules, 'kind') === ['Rdr', 'Filter']);
    $changed = [['device' => 'vtnet3'] + $row];
    foreach (['externalPort' => 9555, 'targetAddress' => '10.50.0.99', 'targetPort' => 444] as $field => $value) {
        $changed[] = ['entry' => [$field => $value] + $row['entry']] + $row;
    }
    foreach ($changed as $other) {
        $pf = $read(['@m-a' => $other]);
        $runtime = $pf['reports']['@m-a']['runtime'];
        verify($pf['complete'] && !$pf['live'] && $runtime['result'] === 'Different' && $runtime['rules'] === $rules);
    }
    // The external address participates in the ownership tag, unlike the device and ports.
    $row['entry']['externalAddress'] = '10.40.0.3';
    $pf = $read(['@m-a' => $row]);
    verify(!$pf['live'] && !$pf['complete'] && $pf['removable'] && $pf['foreign'] === $rules);
    verify($pf['reports']['@m-a']['runtime']['result'] === 'Missing');
}

function verifyUnparseableFilter(array $pf): void
{
    $report = $pf['reports']['@m-a'];
    verify(!$pf['complete'] && !$pf['live'] && !$pf['removable'] && !$pf['foreign']);
    verify(PfObservation::ordinaryMissing($report) && array_column($report['runtime']['rules'], 'kind') === ['Rdr']);
}

function example(string $scenario): array
{
    $root = getenv('ENAT_EXAMPLES') ?: __DIR__ . '/../../../external-nat-controller/contracts/gateway/v1/examples';
    return json_decode(file_get_contents("$root/$scenario.json"), false, 32, JSON_THROW_ON_ERROR)->steps;
}

function rule(): array
{
    return ['name' => 'lab', 'enabled' => true, 'families' => ['IPv4'], 'modes' => ['DNAT'],
        'protocols' => ['TCP'], 'addressTypes' => ['Static'], 'addressCategories' => ['Private'],
        'externalCIDRs' => ['10.40.0.0/24'], 'externalPorts' => ['8443', '8445']];
}

function classes(string $lib): void
{
    require_once "$lib/autoload.php";
}

function guest(): array
{
    verify(PHP_SAPI === 'cli' && getenv('ENAT_DISPOSABLE_LAB') === '1'
        && trim(shell_exec('hostname')) === 'OPNsense.internal'
        && str_contains(shell_exec('ifconfig vtnet1'), '52:54:00:00:77:01'));
    classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
    $store = new StateStore();
    verify(!$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    return [$store, new MappingService($store)];
}

function configure(StateStore $store, MappingService $service, array $changes): array
{
    $config = array_replace(StateStore::configuration($store->mappings()), $changes);
    $result = $service->configure(StaticPolicy::parse(json_encode($config, JSON_THROW_ON_ERROR)), false);
    verify($result['committed'] && !$result['risks']);
    return $result;
}

function applyBatch(StateStore $store, MappingService $service, array $ops = [], array $delete = []): array
{
    $raw = json_encode(['expectedRevision' => $store->snapshot()['revision'], 'upsert' => $ops, 'delete' => $delete], JSON_THROW_ON_ERROR);
    $body = MappingRequest::parse('apply', $raw);
    $reply = $service->execute('apply', $body);
    verify(validVersions($body->expectedRevision, $reply['revision'], $reply['results']));
    return $reply;
}

function clearLab(StateStore $store, MappingService $service): void
{
    $ids = array_map(static fn($row) => $row['entry']['mappingId'], array_values($store->mappings()['records']));
    if ($ids) {
        $reply = applyBatch($store, $service, [], $ids);
        verify(array_column($reply['results'], 'outcome') === array_fill(0, count($ids), 'Deleted'));
    }
    configure($store, $service, ['rules' => [], 'interface' => 'wan', 'maxMappings' => 0, 'maxEndpoints' => 0]);
    verify(!$store->mappings()['records'] && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
}

function validVersions(string $base, string $revision, array $items): bool
{
    foreach ($items as $item) {
        $row = (array)$item;
        $version = $row['mappingVersion'];
        if ($row['outcome'] === 'Accepted') {
            if (!in_array($row['operation'], ['Create', 'Restore'], true) || $version === null
                || $version <= $base || $version > $revision) {
                return false;
            }
        } elseif ($version === null ? in_array($row['outcome'], ['Updated', 'Unchanged'], true) : $version > $base) {
            return false;
        }
    }
    return true;
}
