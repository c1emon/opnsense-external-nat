<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$empty = ['stable' => true, 'nat' => [], 'filter' => []];
verify(PfObservation::bothHooksAbsent($empty));
verify(!PfObservation::bothHooksAbsent(['stable' => false] + $empty));
verify(!PfObservation::bothHooksAbsent(['filter' => ['anchor "external-nat" all', 'block in all']] + $empty));
verify(!PfObservation::bothHooksAbsent(['nat' => ['rdr-anchor "/external-nat/child" all']] + $empty));

InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
$key = '@m-a/10.40.0.2';
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);

// Read 1 follows load, 2 confirms the saved success, 3 confirms release of its guard.
$interrupt = static function (int $read, ?callable $fault = null) use ($store, $service, $op): void {
    if ($store->mappings()['records']) {
        verify(applyBatch($store, $service, [], ['m-a'])['results'][0]['outcome'] === 'Deleted');
    }
    verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
    InterfaceFacts::$monotonic += 60000;
    StaticAnchor::$afterLoad = static function () use ($read, $fault): void {
        StaticAnchor::$onRead = static function () use (&$read, $fault): void {
            if (--$read === 0) {
                StaticAnchor::$onRead = null;
                StaticAnchor::$missingHooksAt = 1;
                if ($fault) {
                    $fault();
                }
            }
        };
    };
    rejects(fn() => $service->inspectCycle());
    verify(!StaticAnchor::$afterLoad && !StaticAnchor::$onRead && !$store->hint->get()['token']);
};

foreach ([1, 2, 3] as $read) {
    $interrupt($read);
    $row = $store->mappings()['records'][$key];
    verify(!StaticAnchor::$live && $row['phase'] === 'Active' && !$row['confirming'] && !$row['withdraw']);
    verify($row['result'] === ($read === 1 ? 'Failed' : 'Succeeded') && $row['retry']['failures'] === 1);
    $service->inspectCycle();
    verify(!StaticAnchor::$live);
    $db->exec("UPDATE attempts SET payload=json_set(payload,'$.retry.due',1)");
    $service->inspectCycle();
    $back = $store->mappings()['records'][$key];
    verify(isset(StaticAnchor::$live[$key]) && $back['result'] === 'Succeeded' && !isset($back['retry']));
    verify($read === 1 ? $back['endpointVersion'] > $row['endpointVersion']
        : $back === array_diff_key($row, ['retry' => null]));
}

// No absence proof during withdrawal. Keep the duty across restart and defer backoff.
$interrupt(2, static function (): void {
    StaticAnchor::$onRead = static function (): void {
        StaticAnchor::$onRead = null;
        StaticAnchor::$readable = false;
    };
});
$row = $store->mappings()['records'][$key];
verify(isset(StaticAnchor::$live[$key]) && $row['withdraw'] && !$row['confirming'] && !isset($row['retry']));
StaticAnchor::$readable = true;
(new MappingService(simulatedStore($dir)))->execute('recover', (object)[]);
$row = $store->mappings()['records'][$key];
verify(!StaticAnchor::$live && !$row['withdraw'] && $row['retry']['failures'] === 1);

// A single hook, disabled PF, unknown conflict or unparsed child bars automatic recovery.
foreach ([
    static function (): void {
        StaticAnchor::$nat = ['rdr-anchor "external-nat" all'];
    },
    static function (): void {
        StaticAnchor::$missingHooksAt = 0;
        StaticAnchor::$disabledOnce = true;
    },
    static function (): void {
        StaticAnchor::$nat = ['unclassified'];
    },
    static function () use ($key): void {
        $pair = StaticAnchor::$live[$key];
        StaticAnchor::$live[$key]['filterRules'] = ['unclassified'];
        StaticAnchor::$onRead = static function () use ($key, $pair): void {
            StaticAnchor::$onRead = null;
            StaticAnchor::$live[$key] = $pair;
        };
    },
] as $fault) {
    $interrupt(2, $fault);
    StaticAnchor::$nat = [];
    $owner = $store->mappings()['records']['@m-a'];
    verify(!StaticAnchor::$live && $owner['phase'] === 'Stopped' && $owner['reason'] === 'RecoveryBlocked');
}

// A simultaneous target change is a real incident. The next sample must not erase it.
$interrupt(2, static function () use ($key): void {
    $rule = &StaticAnchor::$live[$key]['rdrRules'][0];
    $rule = str_replace('10.50.0.10', '10.50.0.99', $rule);
});
$records = $store->mappings()['records'];
verify($records['@m-a']['phase'] === 'Stopped' && !StaticAnchor::$live
    && $records[$key]['deviations'][0]['targetAddress'] === '10.50.0.99'
    && $records[$key]['deviations'][0]['withdrawal'] === 'Verified');
$db->close();
