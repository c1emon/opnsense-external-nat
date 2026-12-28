<?php
namespace Clemon\ExternalNat;

// Test-only stdio peer for the Controller's TestDualStackPHP. No guest, HTTP
// server, configd or real PF. Each process owns an ephemeral SQLite database.
if (PHP_SAPI !== 'cli' || is_dir('/usr/local/opnsense') || getenv('ENAT_DISPOSABLE_LAB')) {
    exit(2);
}
require __DIR__ . '/simulation.php';

// Allow Snapshot::local to read simulated package metadata without installing it.
function file_get_contents(string $filename, ...$args): string|false
{
    if (in_array($filename, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
        return '{"product_version":"simulation"}';
    }
    return \file_get_contents($filename, ...$args);
}

InterfaceFacts::$addresses = ['10.40.0.2'];
InterfaceFacts::$addresses6 = ['fd40::2'];
$ports = ['externalPorts' => ['56301'], 'targetPorts' => ['56301'], 'protocols' => ['TCP', 'UDP']];
configure($store, $service, ['maxMappings' => 4, 'maxEndpoints' => 4, 'rules' => [
    ['name' => 'lab4', 'externalCIDRs' => ['10.40.0.2/32'], 'targetCIDRs' => ['10.92.0.40/32']] + $ports + rule(),
    ['name' => 'lab6', 'families' => ['IPv6'], 'addressCategories' => ['ULA'],
        'externalCIDRs' => ['fd40::2/128'], 'targetCIDRs' => ['fd92::40/128']] + $ports + rule(),
]]);
$service->inspectCycle();

function dispatch(StateStore $store, string $action, string $raw): array
{
    if ($action === 'capabilities' || $action === 'status') {
        $data = Snapshot::local($store);
        $header = ['apiVersion' => 'v1', 'revision' => $data['revision'], 'limits' => Snapshot::limits($data)];
        if ($action === 'status') {
            return $header + Snapshot::status($data);
        }
        // Only this fixture assumes a qualified build. The package gate stays closed.
        verify($data['registerAnchors'] && $data['authorized'] && !$data['verifiedBuild']);
        return $header + ['platformVersion' => 'simulation', 'pluginVersion' => 'simulation',
            'permissions' => ['Read', 'Write'], 'compatibility' => 'Full',
            'profiles' => StaticProfile::profiles($data['combinations'], StaticProfile::COMBINATIONS)];
    }
    if ($action === 'interfaces') {
        $snapshot = InterfaceQuery::discover($store->mappings(), InterfaceFacts::current(...));
        return ['apiVersion' => 'v1'] + InterfaceQuery::response(
            json_encode($snapshot, JSON_THROW_ON_ERROR), InterfaceQuery::queries($raw)
        );
    }
    verify(in_array($action, ['check', 'apply', 'observe'], true));
    $body = MappingRequest::parse($action, $raw === '' ? '{}' : $raw);
    return (new MappingService($store))->execute($action, $body);
}

while (($line = fgets(STDIN)) !== false) {
    [$action, $raw] = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
    $body = dispatch($store, $action, $raw);
    $status = match ($body['error']['code'] ?? null) {
        null => 200, 'RevisionConflict' => 409, 'LocalDenied' => 403,
    };
    echo json_encode(compact('status', 'body'), JSON_THROW_ON_ERROR), "\n";
}
verify(!$store->mappings()['records'] && !StaticAnchor::$live, 'unreleased mappings');
