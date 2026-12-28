<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$check = static function (string $expected, ?array $sample, StateStore $source, ?callable $duringRead = null): void {
    $fw = new class {
        public array $calls = [];

        public function registerAnchor(...$args): void
        {
            $this->calls[] = $args;
        }
    };
    $reads = 0;
    $result = FirewallRegistration::register($fw, $source, static function () use (&$reads, $sample, $duringRead): array {
        ++$reads;
        if ($duringRead) {
            $duringRead();
        }
        return $sample ?? throw new \RuntimeException('PF unavailable');
    });
    verify($result === $expected, "Expected $expected, got $result");
    verify($reads === (in_array($expected, ['Disabled', 'StorageUnavailable'], true) ? 0 : 1));
    verify($fw->calls === ($expected === 'Registered' ? [
        ['external-nat', 'rdr', 0, 'tail'], ['external-nat', 'fw', 0, 'tail'],
    ] : []));
};

$empty = ['children' => '', 'rdrRules' => '', 'filterRules' => ''];
$check('StorageUnavailable', $empty, new StateStore("$dir/missing", "$dir/missing.lock"));
$check('ProbeUnavailable', null, $store);
$check('UnexpectedChildren', ['children' => "nested\n"] + $empty, $store);
$check('Registered', $empty, $store);

// Dynamic DNAT needs a pair. Direct legitimately owns a single filter.
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
$direct = example('ipv6-firewall')[3]->request->body->upsert[0];
$vip = $direct->mapping->targetAddress;
$firewall = ['name' => 'vip', 'enabled' => true, 'families' => ['IPv6'], 'modes' => ['Firewall'],
    'protocols' => ['TCP'], 'addressTypes' => ['Direct'], 'targetCIDRs' => ["$vip/128"],
    'externalPorts' => ['443'], 'targetPorts' => ['443']];
InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule(), $firewall]]);
verify(array_column(applyBatch($store, $service, [$op, $direct])['results'], 'outcome') === ['Accepted', 'Accepted']);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
$key = '@m-a/10.40.0.2';
$pair = StaticAnchor::$live[$key];
$rdr = $pair['rdrRules'][0] . "\n";
$filter = $pair['filterRules'][0] . "\n";
$pass = StaticAnchor::$live['@direct-tcp']['filterRules'][0] . "\n";
$owned = ['rdrRules' => $rdr, 'filterRules' => $filter] + $empty;
$stable = $store->mappings();
$writes = StaticAnchor::$writes;
$check('Registered', $owned, $store);
$check('Registered', ['filterRules' => $pass] + $empty, $store);
$check('Registered', ['filterRules' => $filter . $pass] + $owned, $store);
$check('Registered', $empty, $store);
$check('ProbeUnavailable', ['filterRules' => rtrim($filter)] + $owned, $store);
foreach ([
    ['rdrRules' => ''], ['filterRules' => ''], ['filterRules' => $pass],
    ['rdrRules' => str_replace('port = 8443', 'port = 9443', $rdr)],
    ['filterRules' => str_replace('tagged enat_', 'tagged other_', $filter)],
    ['rdrRules' => $rdr . str_replace('tag enat_', 'tag other_', $rdr)],
    ['filterRules' => $filter . "unparsed\n"],
] as $change) {
    $check('UnownedRules', $change + $owned, $store);
}
verify($store->mappings() === $stable && StaticAnchor::$writes === $writes);

// Disable can be published while PF is being sampled, before a worker can take the filter lock.
$check('DisablePending', $owned, $store, $store->requestDisable(...));
$check('Registered', $empty, $store);
verify($store->disabling());
$store->consumeDisable();

// A snapshot holding the empty operation lock must not detach either hook.
$store->locked(static function () use ($check, $owned, $store): array {
    $check('Registered', $owned, $store);
    return [];
});
$boot = new StateStore($dir, "$dir/boot.lock");
$check('Registered', $owned, $boot);
verify(!file_exists("$dir/boot.lock"));
$check('ProtectionPending', $owned, new StateStore($dir, "$dir/unavailable/boot.lock"));
$marker = [$key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + MappingRecovery::restriction($stable['records'][$key])];
foreach ([json_encode($marker, JSON_THROW_ON_ERROR), "\0"] as $pending) {
    $store->locked(static function ($lock) use ($pending): array {
        verify(fwrite($lock, $pending) === strlen($pending) && ftruncate($lock, strlen($pending)));
        return [];
    });
    $check('ProtectionPending', $owned, $store);
    $check('Registered', $empty, $store);
    verify(file_get_contents("$dir.lock") === $pending);
}
$store->locked(static function ($lock): array {
    verify(ftruncate($lock, 0));
    return [];
});
$check('Registered', $owned, $store);
verify($store->mappings() === $stable && StaticAnchor::$writes === $writes);

// A complete pair may be visible before confirmation or while being withdrawn.
foreach ([
    ['result' => 'Pending', 'appliedAt' => null], ['confirming' => true], ['withdraw' => true],
    ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'],
] as $change) {
    $state = $store->mappings();
    $state['records'][$key] = $change + $stable['records'][$key];
    $store->locked(fn() => $store->saveMappings($state));
    $check('UnsettledRules', ['filterRules' => $filter . $pass] + $owned, $store);
    $check('Registered', ['filterRules' => $pass] + $empty, $store);
}
// A forced stop can commit without a volatile marker during the PF probe.
$beforeStop = $store->mappings();
$check('StateChanged', ['filterRules' => $pass] + $empty, $store,
    static fn() => MappingRecovery::deferDisable($store, true));
verify(!$store->disabling() && $store->mappings()['emergencyDisabled']);
foreach (['emergencyDisabled', 'retiring'] as $flag) {
    $state = $store->mappings();
    // Isolate the gateway flag from any per-record stop.
    $state['records'] = $beforeStop['records'];
    $state['emergencyDisabled'] = $flag === 'emergencyDisabled';
    $state['retiring'] = $flag === 'retiring';
    $store->locked(fn() => $store->saveMappings($state));
    $check('GatewayStopped', ['filterRules' => $pass] + $empty, $store);
    $check('Registered', $empty, $store);
}
$state = $store->mappings();
$state['registerAnchors'] = false;
$store->locked(fn() => $store->saveMappings($state));
$check('Disabled', $empty, $store);
