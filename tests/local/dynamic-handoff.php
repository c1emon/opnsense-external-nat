<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

function unlink(string $path): bool
{
    return $path !== ($GLOBALS['refuseUnlink'] ?? null) && \unlink($path);
}

function rename(string $from, string $to): bool
{
    return $from !== ($GLOBALS['refuseRename'] ?? null) && \rename($from, $to);
}

function fopen(string $path, string $mode, ...$args)
{
    if ($mode === 'xe' && $path === ($GLOBALS['refuseCreate'] ?? null)) {
        return false;
    }
    return \fopen($path, $mode, ...$args);
}

$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
$key = '@m-a/10.40.0.2';
InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$version = applyBatch($store, $service, [$op])['results'][0]['mappingVersion'];
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
verify(isset(StaticAnchor::$live[$key]));

// Unknown interrupts continuity but cannot by itself disprove the running pair.
$before = $store->mappings();
$refuseRename = $refuseUnlink = "$dir.lock.stability";
InterfaceFacts::$link = 'Unknown';
verify(InterfaceQuery::snapshot($store)['interfaces'][0]['state'] === 'Unknown');
unset($refuseUnlink, $refuseRename);
InterfaceFacts::$link = 'Up';
$store = new StateStore($dir, "$dir.lock");
$service = new MappingService($store);
verify(InterfaceQuery::snapshot($store)['interfaces'][0]['state'] === 'NotReady');
verify($store->mappings() === $before);
$service->inspectCycle();
verify(StaticAnchor::$live[$key]['endpointVersion'] === $before['records'][$key]['endpointVersion']
    && !$store->mappings()['records'][$key]['withdraw']);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();

foreach (['pf', 'interfaces', 'duplicate', 'cache-unlink', 'cache-create', 'rollback-boot', 'rollback-ambiguous'] as $source) {
    $old = StaticAnchor::$live[$key]['endpointVersion'];
    $writes = StaticAnchor::$writes;
    if ($source === 'pf') {
        InterfaceFacts::$addresses = [];
        StaticAnchor::$disabledOnce = true;
        rejects(fn() => $service->inspectCycle());
    } elseif ($source === 'interfaces' || $source === 'cache-unlink') {
        InterfaceFacts::$addresses = [];
        if ($source === 'cache-unlink') {
            $refuseUnlink = "$dir.lock.stability";
        }
        $data = InterfaceQuery::snapshot($store);
        unset($refuseUnlink);
        verify($data['interfaces'][0]['state'] === ($source === 'interfaces' ? 'NotReady' : 'Unknown')
            && $data['revision'] === $store->mappings()['revision']);
    } elseif ($source === 'duplicate' || $source === 'cache-create') {
        InterfaceFacts::$addresses[] = '10.40.0.3';
        if ($source === 'cache-create') {
            $refuseCreate = "$dir.lock.stability";
        }
        $same = applyBatch($store, $service, [$op]);
        unset($refuseCreate);
        verify($same['results'][0]['outcome'] === 'Unchanged' && $store->mappings()['records']['@m-a']['reset'] === true);
    } else {
        $state = $store->mappings();
        $id = $state['rollbackId'] = bin2hex(random_bytes(16));
        $state['audit'] = str_repeat('1', 64);
        $state = $store->locked(fn() => $store->saveMappings($state));
        if ($source === 'rollback-boot') {
            InterfaceFacts::$boot = 'boot2';
        } else {
            InterfaceFacts::$addresses[] = '10.40.0.3';
        }
        rejects(fn() => $service->acknowledgeRollback($state['revision'], $id));
        verify($store->mappings()['rollbackId'] === $id);
    }
    verify(StaticAnchor::$writes === $writes && $store->mappings()['records'][$key]['exiting'] === true, $source);
    // Restore A before any PF worker gets the lock. Restarts cannot erase the exit.
    InterfaceFacts::$addresses = ['10.40.0.2'];
    InterfaceFacts::$boot = 'boot1';
    InterfaceFacts::$monotonic += 1000;
    $store = new StateStore($dir, "$dir.lock");
    $service = new MappingService($store);
    if ($source === 'cache-unlink' || $source === 'cache-create') {
        verify(InterfaceQuery::snapshot($store)['interfaces'][0]['state'] === 'NotReady');
    }
    $console = $service->execute('mappings', (object)[]);
    verify($console['mappings'][0]['endpoints'][0]['runtime']['result'] === 'Mismatch');
    verify(StaticAnchor::$writes === $writes);
    $service->inspectCycle();
    if (in_array($source, ['pf', 'interfaces'], true)) {
        // A trusted same-address poll can reopen immediately, but must first
        // withdraw the latched pair and commit a distinct endpoint version.
        verify(StaticAnchor::$writes === $writes + 2 && StaticAnchor::$live[$key]['endpointVersion'] > $old
            && $store->mappings()['records'][$key]['mappingVersion'] === $version, $source);
        continue;
    }
    verify(!StaticAnchor::$live && !isset($store->mappings()['records'][$key]));
    $state = $store->mappings();
    if ($state['rollbackId']) {
        verify($service->acknowledgeRollback($state['revision'], $id)['acknowledged'] === $id);
    }
    InterfaceFacts::$monotonic += 59999;
    $service->inspectCycle();
    verify(!StaticAnchor::$live);
    InterfaceFacts::$monotonic++;
    $service->inspectCycle();
    verify(StaticAnchor::$live[$key]['endpointVersion'] > $old
        && $store->mappings()['records'][$key]['mappingVersion'] === $version, $source);
}

// Without current Dynamic qualification, even a matching pair cannot release rollback.
$state = $store->mappings();
$id = $state['rollbackId'] = bin2hex(random_bytes(16));
$state = $store->locked(fn() => $store->saveMappings($state));
$writes = StaticAnchor::$writes;
SimulatedBuild::$readable = false;
rejects(fn() => $service->acknowledgeRollback($state['revision'], $id));
SimulatedBuild::$readable = true;
verify($store->mappings() === $state);
InterfaceFacts::$instance = 'same-address-session';
verify($service->acknowledgeRollback($state['revision'], $id)['acknowledged'] === $id);
verify(StaticAnchor::$writes === $writes);

// If a read cannot persist the exit, hand it to the worker without writing PF.
$db = new \SQLite3("$dir/state.sqlite");
$db->enableExceptions(true);
$db->exec("CREATE TRIGGER outage BEFORE UPDATE ON gateway BEGIN SELECT RAISE(ABORT, 'outage'); END");
InterfaceFacts::$addresses = [];
rejects(fn() => InterfaceQuery::snapshot($store));
verify(StaticAnchor::$writes === $writes);
$db->exec('DROP TRIGGER outage');
$db->close();
InterfaceFacts::$addresses = ['10.40.0.2'];
$service->inspectCycle();
verify(!StaticAnchor::$live && $store->mappings()['records']['@m-a']['phase'] === 'Stopped');
