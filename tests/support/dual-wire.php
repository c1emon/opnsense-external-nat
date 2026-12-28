<?php
namespace Clemon\ExternalNat;

// Test-only stdio peer for the Controller's local PHP tests. No guest, HTTP
// server, configd or real PF. Each process owns an ephemeral SQLite database.
if (PHP_SAPI !== 'cli' || is_dir('/usr/local/opnsense') || getenv('ENAT_DISPOSABLE_LAB')) {
    exit(2);
}
$multiple = ($argv[1] ?? '') === 'multiple';
require __DIR__ . ($multiple ? '/sharing.php' : '/simulation.php');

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
$rules = [
    ['name' => 'lab4', 'externalCIDRs' => ['10.40.0.2/32'], 'targetCIDRs' => ['10.92.0.40/32']] + $ports + rule(),
    ['name' => 'lab6', 'families' => ['IPv6'], 'addressCategories' => ['ULA'],
        'externalCIDRs' => ['fd40::2/128'], 'targetCIDRs' => ['fd92::40/128']] + $ports + rule(),
];
if (($argv[1] ?? '') === 'firewall') {
    $vip = ['2606:4700:1::40/128'];
    $rules[1]['targetCIDRs'] = $vip;
    $rules[] = ['name' => 'direct6', 'families' => ['IPv6'], 'modes' => ['Firewall'], 'addressTypes' => ['Direct'],
        'addressCategories' => ['GlobalUnicast'], 'externalCIDRs' => $vip, 'targetCIDRs' => $vip] + $ports + rule();
}
if ($multiple) {
    InterfaceFacts::$addresses[] = '10.40.0.3';
    $rule = ['externalPorts' => ['56301-56302'], 'targetPorts' => ['56301'], 'targetCIDRs' => ['10.92.0.40/32']] + rule();
    configure($store, $service, ['maxMappings' => 3, 'maxEndpoints' => 2, 'rules' => [$rule],
        'sharing' => [VerifiedSharing::PROFILES[0]]]);
} else {
    configure($store, $service, ['maxMappings' => 4, 'maxEndpoints' => 4, 'rules' => $rules]);
}
$service->inspectCycle();

function query(StateStore $store, string $action, string $raw): array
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
            'profiles' => StaticProfile::profiles($data['combinations'], StaticProfile::COMBINATIONS,
                $data['sharing'], VerifiedSharing::PROFILES)];
    }
    if ($action === 'interfaces') {
        $snapshot = InterfaceQuery::discover($store->mappings(), InterfaceFacts::current(...));
        return ['apiVersion' => 'v1'] + InterfaceQuery::response(
            json_encode($snapshot, JSON_THROW_ON_ERROR), InterfaceQuery::queries($raw)
        );
    }
    throw new \InvalidArgumentException('Unknown test query');
}

function reply(array $body): void
{
    $status = match ($body['error']['code'] ?? null) {
        null => 200, 'RevisionConflict' => 409, 'LocalDenied' => 403,
    };
    $line = json_encode(compact('status', 'body'), JSON_THROW_ON_ERROR) . "\n";
    verify(fwrite(STDOUT, $line) === strlen($line) && fflush(STDOUT));
}

while (($line = fgets(STDIN)) !== false) {
    [$action, $raw, $fixture] = json_decode($line, true, 4, JSON_THROW_ON_ERROR) + [2 => null];
    // Only the direct stdio regression supplies a third field. HTTP never controls the fixture.
    if ($fixture !== null) {
        verify(in_array($fixture, ['no4', 'unknown6', 'up', 'failAfterReply', 'direct6'], true));
        InterfaceFacts::$addresses = $fixture === 'no4' ? [] : ['10.40.0.2'];
        InterfaceFacts::$addresses6 = in_array($fixture, ['unknown6', 'direct6'], true) ? null : ['fd40::2'];
        if ($fixture === 'direct6' && $action === 'interfaces') {
            verify(!str_contains($raw, 'IPv6'), 'Direct must not query WAN IPv6 ownership');
        }
    }
    if (!in_array($action, ['check', 'apply', 'observe'], true)) {
        reply(query($store, $action, $raw));
        continue;
    }
    $send = static function (array $body) use ($store, $fixture, $multiple) {
        if ($fixture !== null) {
            // The request lock has been released. The reply still describes the current revision.
            verify($store->locked($store->snapshot(...))['revision'] === $body['revision']);
        }
        if ($multiple && isset($body['results'])) {
            // Exercise mappingId correlation independently of the request order.
            $body['results'] = array_reverse($body['results']);
        }
        reply($body);
        if ($fixture === 'failAfterReply') {
            StaticAnchor::$disabledOnce = true;
        }
    };
    (new MappingService($store))->dispatch($action, $raw === '' ? '{}' : $raw, $send);
    verify(!StaticAnchor::$disabledOnce, 'post-reply PF read skipped');
}
verify(!$store->mappings()['records'] && !StaticAnchor::$live, 'unreleased mappings');
