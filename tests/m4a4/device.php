<?php
namespace Clemon\ExternalNat;

// Run one step at a time on the disposable Nano guest. The WAN observer
// must verify both the PF pairs and the actual backend receipts in between.
require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && $argc === 2 && getenv('ENAT_DISPOSABLE_LAB') === '1'
    && trim(shell_exec('hostname')) === 'OPNsense.internal'
    && trim(shell_exec('pkg query %v opnsense')) === '26.7'
    && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
    && trim(shell_exec('uname -m')) === 'amd64');
foreach ([0, 1, 2] as $i) {
    verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
}
classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
$worker = fopen('/var/run/external-nat.worker', 'c+');
verify($worker && flock($worker, LOCK_SH));
$store = new StateStore();
$service = new MappingService($store);
$facts = InterfaceFacts::current('wan');
verify($facts['device'] === 'vtnet1' && OperationFacts::available($facts, '10.40.0.2')
    && OperationFacts::available($facts, '10.40.0.3'));
$step = $argv[1];
$state = $store->mappings();
$before = $state['records'];
verify(!$state['orphans'] && !$state['incidents'] && $state['registerAnchors']);
$cap = static function () use ($store): array {
    $s = Snapshot::local($store);
    return Snapshot::capabilities($s) + ['limits' => Snapshot::limits($s)];
};
$ops = [];
foreach (['a' => [2, 1], 'b' => [2, 2], 'c' => [3, 1], 'd' => [3, 2], 'e' => [2, 3], 'u' => [2, 1]] as $id => [$ip, $n]) {
    $op = example('static-dual-stack')[4]->request->body->upsert[$id === 'u' ? 1 : 0];
    $op->mapping->mappingId = "m-$id";
    $op->mapping->externalAddress = "10.40.0.$ip";
    $op->mapping->externalPort = 56300 + $n;
    verify($op->mapping->targetAddress === '10.92.0.40' && $op->mapping->targetPort === 56301
        && $op->mapping->protocol === ($id === 'u' ? 'UDP' : 'TCP'));
    $ops[$id] = $op;
}
$keys = static fn(string $ids) => array_map(static fn($id) => "@m-$id", str_split($ids));
$expect = static function (array $rows, string $ids) use ($keys, $ops): void {
    verify(count($rows) === strlen($ids) && !array_diff_key($rows, array_flip($keys($ids))), 'unexpected inventory');
    foreach ($rows as $key => $row) {
        verify(MappingIdentity::sameNetwork((array)$ops[substr($key, 3)]->mapping, $row['entry']));
    }
};
$configure = static function (array $modes, int $logical, int $actual, bool $lb = false) use ($cap, $store, $service): void {
    $profile = ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static',
        'multipleExternalEntries' => $modes];
    $rule = ['externalCIDRs' => ['10.40.0.2/32', '10.40.0.3/32'], 'targetCIDRs' => ['10.92.0.40/32'],
        'externalPorts' => [$lb ? '56301-56302' : '56301-56303'], 'targetPorts' => ['56301']] + rule();
    $rules = [$rule];
    if (!$lb) {
        $rules[] = ['name' => 'independent', 'protocols' => ['UDP'], 'externalCIDRs' => ['10.40.0.2/32'],
            'externalPorts' => ['56301']] + $rule;
    }
    configure($store, $service, ['rules' => $logical ? $rules : [], 'sharing' => $logical ? [$profile] : [],
        'maxMappings' => $logical, 'maxEndpoints' => $actual]);
    $c = $cap();
    if ($logical) {
        verify($c['compatibility'] === 'Full' && $c['profiles'][0] == $profile
            && count($c['profiles']) === count($rules)
            && ($lb || $c['profiles'][1]['multipleExternalEntries'] === [])
            && $c['limits']['maxMappings'] === $logical && $c['limits']['maxEndpoints'] === $actual);
    } else {
        verify(!$c['profiles']);
    }
    echo 'profiles ', json_encode($c['profiles']), " limits $logical/$actual\n";
};
if (in_array($step, ['lb', 'clear'], true)) {
    $expect($before, '');
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $step === 'lb' ? $configure(['Combined'], 3, 2, true) : $configure([], 0, 0);
    exit;
}
verify(is_file('/tmp/m4a3.receipts') && trim(shell_exec('jls -j m4back name')) === 'm4back');
// Before, additions (deliberately unsorted), deletions, live, waiting,
// explicitly rejected. No arbitrary IDs, policies or targets from the CLI.
$cases = [
    'addresses' => ['', 'ca', '', 'ac', '', ''],
    'drop-a' => ['ac', '', 'a', 'c', '', ''],
    'drop-c' => ['c', '', 'c', '', '', ''],
    'ports' => ['', 'ba', '', 'ab', '', ''],
    'mixed-denied' => ['ab', 'c', '', 'ab', '', 'c'],
    'drop-b' => ['ab', '', 'b', 'a', '', ''],
    'drop-last' => ['a', '', 'a', '', '', ''],
    'combined' => ['', 'edcba', '', 'abc', 'd', 'e'],
    'promote' => ['abcd', '', 'c', 'abd', '', ''],
    'shrink' => ['abd', '', 'd', 'ab', '', ''],
    'independent' => ['ab', 'u', '', 'abu', '', ''],
    'lost' => ['abu', 'c', '', 'u', '', 'c'],
    'recover' => ['abu', '', '', 'abu', '', ''],
    'remove' => ['abu', '', 'uba', '', '', ''],
];
verify(isset($cases[$step]));
[$initial, $add, $remove, $live, $waiting, $reject] = $cases[$step];
$expect($before, $initial);
if ($initial === '') {
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $configure(match ($step) {
        'addresses' => ['Addresses'], 'ports' => ['Ports'], 'combined' => ['Combined']
    }, 4, 3);
} elseif ($step === 'mixed-denied') {
    $configure(['Addresses', 'Ports'], 4, 3);
}
if ($step === 'lost') {
    verify($cap()['compatibility'] === 'Unsupported' && !$cap()['profiles']);
    // Only the three verified test entries in the private guest anchor.
    $store->locked(static function ($lock) use ($before, $store) {
        $pf = StaticAnchor::read($before);
        verify($store->mappings()['records'] === $before && $pf['complete'] && $pf['hooks']
            && count($pf['live']) === 3 && !array_diff_key($before, $pf['live']));
        StaticAnchor::load([], $lock);
        return [];
    });
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)));
    $service->inspectCycle();
} else {
    verify($cap()['compatibility'] === 'Full');
    if ($step === 'recover') {
        $service->inspectCycle();
    }
}
if ($add !== '' || $remove !== '') {
    $base = $store->snapshot()['revision'];
    $raw = json_encode(['expectedRevision' => $base,
        'upsert' => array_map(static fn($id) => $ops[$id], str_split($add)),
        'delete' => array_map(static fn($id) => "m-$id", str_split($remove))], JSON_THROW_ON_ERROR);
    $start = hrtime(true);
    $service->dispatch('apply', $raw, static function ($reply) use ($base, $start, $store, $step, $add, $remove, $reject, $waiting, $before) {
        $items = array_column($reply['results'], null, 'mappingId');
        verify(!$reply['risks'] && count($items) === strlen($add . $remove) && count($items) === count($reply['results'])
            && validVersions($base, $reply['revision'], $reply['results']));
        foreach (str_split($add . $remove) as $id) {
            $item = $items["m-$id"];
            $outcome = $id === $reject ? 'Rejected' : (str_contains($remove, $id) ? 'Deleted' : 'Accepted');
            $reason = $id === $reject && $step !== 'combined' ? 'EntryConflict'
                : ($id === $waiting || $id === $reject ? 'CapacityExceeded' : null);
            echo $id, '=', $item['outcome'], '/', $item['reason'] ?? '-', ' ';
            verify($item['outcome'] === $outcome && $item['reason'] === $reason);
            if ($outcome === 'Rejected') {
                verify($item['mappingVersion'] === null);
            } elseif ($outcome === 'Deleted') {
                verify(in_array('WithdrawalVerified', $item['effects'], true));
            }
        }
        echo 'reply_ms=', intdiv(hrtime(true) - $start, 1000000), "\n";
        if ($step === 'promote') {
            verify($store->mappings()['records']['@m-d'] === $before['@m-d']);
        }
    });
    echo 'total_ms=', intdiv(hrtime(true) - $start, 1000000), "\n";
}
$view = $service->execute('observe', (object)[]);
verify($view['coverage']['declarations'] && $view['coverage']['runtime'] && $view['coverage']['risks']
    && $view['protection']['complete'] && !$view['risks'] && count($view['mappings']) === strlen($live . $waiting)
    + ($step === 'lost' ? 2 : 0));
$state = $store->mappings();
$rows = $state['records'];
$expect($rows, $step === 'lost' ? 'abu' : $live . $waiting);
$usage = Snapshot::local($store)['usage'];
verify($usage['mappings'] === count($rows) && $usage['endpoints'] === count($rows) - strlen($waiting));
$pf = StaticAnchor::read($rows);
verify($pf['complete'] && $pf['hooks'] && !$state['incidents'] && !$state['orphans']
    && count($pf['live']) === strlen($live) && !array_diff($keys($live), array_keys($pf['live'])));
$seen = [];
foreach ($view['mappings'] as $m) {
    $id = substr($m['mapping']['mappingId'], 2);
    $key = "@m-$id";
    $row = $rows[$key];
    verify(!isset($seen[$key]) && $row['phase'] === 'Active' && !$row['deviations']
        && $m['mapping'] === $row['entry'] && $m['mappingVersion'] === $row['mappingVersion']
        && ($m['endpoints'][0]['endpointVersion'] ?? null) === $row['endpointVersion']);
    $seen[$key] = true;
    if (isset($before[$key])) {
        verify($row['mappingVersion'] === $before[$key]['mappingVersion']);
        if ($step !== 'promote' || $id !== 'd') {
            verify($row['endpointVersion'] === $before[$key]['endpointVersion'] && $row['appliedAt'] === $before[$key]['appliedAt']);
        }
    }
    if ($id === $waiting) {
        verify(!$m['endpoints'] && $row['endpointVersion'] === null && $row['appliedAt'] === null
            && $m['waiting'] === [['address' => '10.40.0.3', 'reason' => 'CapacityExceeded']]);
    } elseif (!str_contains($live, $id)) {
        verify($view['changeToken'] === null && $m['reasons'] === ['EvidenceIncomplete']
            && $m['endpoints'][0]['runtime']['result'] === 'Missing');
    } else {
        verify($row['result'] === 'Succeeded' && $row['appliedAt'] !== null
            && $m['endpoints'][0]['runtime']['result'] === 'Match');
    }
    echo $id, ' version=', $row['mappingVersion'], ' endpoint=', $row['endpointVersion'] ?? '-', "\n";
}
echo "verified $step live=$live waiting=$waiting\n";
