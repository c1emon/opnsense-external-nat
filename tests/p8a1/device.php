<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require_once __DIR__ . '/timing.php';

verify(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'BSD' && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
    && trim(shell_exec('uname -m')) === 'amd64');
foreach ([0, 1, 2] as $i) {
    verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
}
verify($argc === 5 && in_array($argv[2], ['static', 'dynamic', 'mixed'], true)
    && in_array($argv[3], ['0', '10', '50', '100', '500'], true) && preg_match('/^[1-8]$/D', $argv[4]));
classes(require __DIR__ . '/native.php');
verify(DeviceCapabilities::full(DeviceCapabilities::build()) && count(VerifiedBuild::COMBINATIONS) === 10);
$store = new StateStore();
$service = new MappingService($store);

// Never count a post-reply failure as a successful sample.
function syslog(int $priority, string $message): bool
{
    throw new \RuntimeException('Unexpected service diagnostic during benchmark');
}

[, $action, $scenario] = $argv;
$inventory = (int)$argv[3];
$batch = (int)$argv[4];
$total = $inventory + $batch;
$types = match ($scenario) {
    'static' => ['Static'],
    'dynamic' => ['Dynamic'],
    'mixed' => ['Dynamic', 'Static'],
};
$policy = ['maxMappings' => $total, 'maxEndpoints' => $total, 'sharing' => [],
    'rules' => [['addressTypes' => $types, 'externalCIDRs' => ['10.40.0.2/32'],
        'externalPorts' => ['20000-' . (20000 + $total - 1)], 'targetCIDRs' => ['10.92.0.40/32'],
        'targetPorts' => ['30000-' . (30000 + $total - 1)]] + rule()]];
$entries = [];
for ($i = 0; $i < $total; ++$i) {
    $type = $types[$i % count($types)];
    $entries["m-$i"] = ['mappingId' => "m-$i", 'interface' => 'wan', 'mode' => 'DNAT', 'family' => 'IPv4',
        'protocol' => 'TCP', 'addressType' => $type, 'externalPort' => 20000 + $i,
        'targetAddress' => '10.92.0.40', 'targetPort' => 30000 + $i]
        + ($type === 'Static' ? ['externalAddress' => '10.40.0.2'] : []);
}
$seed = array_slice($entries, 0, $inventory);
$add = array_slice($entries, $inventory);
$validate = static function (int $count) use ($store, $entries): array {
    $state = $store->mappings();
    verify($state['registerAnchors'] && $state['interface'] === 'wan' && !$state['incidents']
        && !$state['orphans'] && empty($state['policyUnreadable']));
    $records = $state['records'];
    verify(StaticAllocation::usage($records) === ['mappings' => $count, 'endpoints' => $count]);
    foreach ($records as $key => $row) {
        $id = $row['entry']['mappingId'];
        verify(isset($entries[$id]) && (int)substr($id, 2) < $count);
        $entry = $entries[$id] + ['externalAddress' => ''];
        if (isset($row['parent'])) {
            verify($row['parent'] === "@$id" && $key === "@$id/10.40.0.2");
            $entry['externalAddress'] = '10.40.0.2';
        } else {
            verify($key === "@$id");
        }
        verify(MappingIdentity::sameNetwork($entry, $row['entry']));
        if ($row['endpointVersion'] !== null) {
            verify($row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && !$row['confirming'] && !$row['withdraw'], 'Endpoint not confirmed');
        }
    }
    $pf = StaticAnchor::read($records);
    verify($pf['complete'] && $pf['hooks'] && !$pf['foreign'] && count($pf['live']) === $count);
    if (!$count) {
        verify(!$records && PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    }
    return $state;
};
$dispatch = static function (string $name, string $op, array $body) use ($service): array {
    $raw = json_encode((object)$body, JSON_THROW_ON_ERROR);
    return Profile::run($name, static function () use ($service, $op, $raw) {
        $service->dispatch($op, $raw, static function (array $result) use (&$reply): void {
            Profile::reply();
            $reply = $result;
        });
        return $reply;
    });
};
$apply = static function (string $name, string $intent, array $group) use ($store, $dispatch): void {
    $expectedRevision = $store->snapshot()['revision'];
    $upsert = $delete = [];
    foreach ($group as $id => $mapping) {
        if ($intent === 'Delete') {
            $delete[] = $id;
        } else {
            if ($intent === 'Update') {
                $mapping['metadata'] = ['description' => 'updated'];
            }
            $upsert[] = compact('intent', 'mapping');
        }
    }
    $reply = $dispatch($name, 'apply', compact('expectedRevision', 'upsert', 'delete'));
    $results = $reply['results'];
    verify(!$reply['risks'] && validVersions($expectedRevision, $reply['revision'], $results)
        && count($results) === count($group) && !array_diff(array_keys($group), array_column($results, 'mappingId')));
    $expected = match ($intent) { 'Create' => 'Accepted', 'Update' => 'Updated', 'Delete' => 'Deleted' };
    foreach ($results as $item) {
        verify($item['outcome'] === $expected && $item['reason'] === null, $expected);
    }
};
$count = match ($action) {
    'empty', 'configure', 'warm', 'seed', 'clear' => 0,
    'check', 'create', 'drain' => $inventory,
    'update', 'queries', 'capabilities', 'status', 'interfaces', 'observe', 'inspect', 'delete' => $total,
    default => throw new \InvalidArgumentException('Unknown device action'),
};
$state = $validate($count);
if (in_array($action, ['configure', 'empty'], true)) {
    verify($state['rules'] === [] && $state['sharing'] === [], 'Expected no existing grants');
} else {
    verify(StateStore::configuration($state) == StaticPolicy::config(
        ['revision' => $state['revision'], 'interface' => 'wan'] + $policy));
}
$ready = null;
if (in_array($action, ['seed', 'create'], true)) {
    verify(is_file('/tmp/p8a1.receipts') && trim(shell_exec('jls -j m4back name')) === 'm4back');
    exec('jexec m4back sockstat -4 -wl -P tcp', $listeners, $exit);
    verify($exit === 0);
    $ports = [];
    foreach ($listeners as $line) {
        if (preg_match('/\s10\.92\.0\.40:(30[0-4][0-9]{2}|3050[0-7])\s/', $line, $match)) {
            $ports[] = (int)$match[1];
        }
    }
    sort($ports);
    verify($ports === range(30000, 30507), 'Incomplete TCP4 backend');
}
if ($scenario !== 'static' && in_array($action, ['warm', 'seed', 'check', 'create'], true)) {
    if ($action === 'warm') {
        $service->inspectCycle();
    }
    $facts = $store->locked(static fn() => $store->stability->observe($state, InterfaceFacts::current(...)));
    $ready = ($facts['dynamic']['IPv4']['10.40.0.2'] ?? null) === 'Available';
    verify($action === 'warm' || $ready, 'Dynamic IPv4 not stable');
}
if ($action === 'configure' || $action === 'clear') {
    $target = $action === 'configure' ? $policy
        : ['maxMappings' => 0, 'maxEndpoints' => 0, 'sharing' => [], 'rules' => []];
    $config = StaticPolicy::config(['revision' => $state['revision'], 'interface' => 'wan'] + $target);
    $result = Profile::run($action, static fn() => $service->configure($config, false));
    verify($result['committed'] && !$result['risks']);
    $config['revision'] = $result['revision'];
    if ($service->needsRebind()) {
        $service->execute('rebind', (object)[]);
    }
    $cap = Snapshot::capabilities(Snapshot::local($store));
    verify(count($cap['profiles']) === ($action === 'clear' ? 0 : count($types)));
} elseif ($action === 'seed' || $action === 'drain') {
    foreach (array_chunk($seed, 8, true) as $index => $group) {
        $apply("$action.$index", $action === 'seed' ? 'Create' : 'Delete', $group);
    }
    $count = $action === 'seed' ? $inventory : 0;
} elseif ($action === 'check') {
    $reply = $dispatch('check', 'check', ['expectedRevision' => $state['revision'], 'candidates' => array_values($add)]);
    verify($reply['revision'] === $state['revision'] && count($reply['results']) === $batch
        && array_column($reply['results'], 'mappingId') === array_keys($add)
        && array_column($reply['results'], 'decision') === array_fill(0, $batch, 'Allow')
        && array_column($reply['results'], 'reason') === array_fill(0, $batch, null));
} elseif (in_array($action, ['create', 'update', 'delete'], true)) {
    $apply($action, ucfirst($action), $add);
    $count = $action === 'delete' ? $inventory : $total;
} elseif ($action === 'inspect') {
    Profile::run('inspect', static fn() => $service->inspectCycle());
    verify($store->mappings() === $state);
}
if ($action === 'queries' || $action === 'capabilities') {
    $cap = Profile::run('capabilities', static fn() => Snapshot::capabilities(Snapshot::local($store)));
    verify($cap['compatibility'] === 'Full' && count($cap['profiles']) === count($types));
}
if ($action === 'queries' || $action === 'status') {
    $status = Profile::run('status', static fn() => Snapshot::status(Snapshot::local($store)));
    verify($status['usage'] === ['mappings' => $total, 'endpoints' => $total] && $status['health'] !== 'Degraded');
}
if ($action === 'queries' || $action === 'interfaces') {
    $interfaces = Profile::run('interfaces', static fn() => InterfaceQuery::snapshot($store));
    verify(count($interfaces['interfaces']) === 1 && $interfaces['interfaces'][0]['state'] === 'Ready');
}
if ($action === 'queries' || $action === 'observe') {
    $view = $dispatch('observe', 'observe', []);
    verify(!$view['risks'] && $view['coverage']['runtime'] && $view['coverage']['declarations']);
    $expected = $entries;
    foreach ($view['mappings'] as $item) {
        $id = $item['mapping']['mappingId'];
        $mapping = $item['mapping'];
        unset($mapping['metadata']);
        verify(isset($expected[$id]) && $mapping == $expected[$id]);
        unset($expected[$id]);
        verify($item['phase'] === 'Active' && count($item['endpoints']) === 1 && empty($item['waiting']));
        $endpoint = $item['endpoints'][0];
        verify($endpoint['address'] === '10.40.0.2' && $endpoint['commit']['result'] === 'Succeeded'
            && $endpoint['runtime']['result'] === 'Match');
    }
    verify(!$expected);
}
$after = $validate($count);
if ($action === 'configure' || $action === 'clear') {
    verify(StateStore::configuration($after) == $config && $after['revision'] === $config['revision']);
}
if ($action === 'update') {
    foreach ($add as $id => $entry) {
        verify($after['records']["@$id"]['entry']['metadata']['description'] === 'updated');
    }
}
echo json_encode(['mode' => getenv('P8A1_MODE') ?: 'plain', 'action' => $action, 'scenario' => $scenario,
    'inventory' => $inventory, 'batch' => $batch, 'ready' => $ready, 'count' => $count, 'revision' => $after['revision'],
    'operations' => (object)Profile::$results], JSON_THROW_ON_ERROR), "\n";
