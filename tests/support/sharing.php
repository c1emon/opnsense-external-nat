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

final class SimulatedBuild
{
    public static string $platform = '26.7';
    public static string $plugin = VerifiedBuild::FULL_VERSION;
    public static string $architecture = 'amd64';
    public static bool $readable = true;
    public static int $samples = 0;
    public static int $readableThrough = PHP_INT_MAX;
}

function file_get_contents(string $filename, ...$args): string|false
{
    if (!in_array($filename, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
        return \file_get_contents($filename, ...$args);
    }
    $core = basename($filename) === 'core';
    if ($core && ++SimulatedBuild::$samples > SimulatedBuild::$readableThrough) {
        return false;
    }
    return !SimulatedBuild::$readable ? false : json_encode([
        'product_version' => $core ? SimulatedBuild::$platform : SimulatedBuild::$plugin,
        'product_id' => $core ? 'opnsense' : 'os-external-nat', 'product_arch' => SimulatedBuild::$architecture,
    ], JSON_THROW_ON_ERROR);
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
