<?php
namespace Clemon\ExternalNat;

// Simulate qualification only. Production policy validation, intersection, allocation,
// SQLite, PF text parsing and all recovery decisions remain in the execution path.
final class VerifiedBuild
{
    public const FULL_VERSION = 'simulation';
    public const COMBINATIONS = StaticProfile::COMBINATIONS;
    private const COMBINED = ['mode' => 'DNAT', 'addressType' => 'Static', 'multipleExternalEntries' => ['Combined']];
    public const PROFILES = [
        ['family' => 'IPv4', 'protocol' => 'TCP'] + self::COMBINED,
        ['family' => 'IPv4', 'protocol' => 'UDP'] + self::COMBINED,
        ['family' => 'IPv6', 'protocol' => 'TCP'] + self::COMBINED,
        ['family' => 'IPv6', 'protocol' => 'UDP'] + self::COMBINED,
        ['family' => 'IPv6', 'protocol' => 'TCP', 'addressType' => 'Dynamic'] + self::COMBINED,
        ['family' => 'IPv4', 'protocol' => 'TCP', 'addressType' => 'Dynamic'] + self::COMBINED,
    ];
}

require __DIR__ . '/simulation.php';

function sharedConfig(StateStore $store, MappingService $service, object $cap): void
{
    InterfaceFacts::$addresses6 = ['fd40::2', 'fd40::3'];
    $ports = ['protocols' => ['TCP', 'UDP'], 'externalPorts' => ['56301-56303'], 'targetPorts' => ['56301']];
    $v4 = ['targetCIDRs' => ['10.92.0.0/24']] + $ports + rule();
    $v6 = ['name' => 'lab6', 'families' => ['IPv6'], 'addressCategories' => ['ULA'],
        'externalCIDRs' => ['fd40::/64'], 'targetCIDRs' => ['fd92::/64']] + $ports + rule();
    $profiles = array_map(static fn($p) => (array)$p, $cap->profiles);
    $rules = count($profiles) === 1 ? [['protocols' => ['TCP']] + $v4] : [$v4, $v6];
    configure($store, $service, ['sharing' => $profiles, 'rules' => $rules,
        'maxMappings' => $cap->limits->maxMappings, 'maxEndpoints' => $cap->limits->maxEndpoints]);
    $actual = Snapshot::capabilities(Snapshot::local($store));
    verify($actual['compatibility'] === 'Full' && $actual['profiles'] === $profiles);
}
