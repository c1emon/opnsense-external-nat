<?php
namespace Clemon\ExternalNat;

// Test-only stdio peer for the Controller's local PHP tests. No guest, HTTP
// server, configd or real PF. Each process owns an ephemeral SQLite database.
if (PHP_SAPI !== 'cli' || is_dir('/usr/local/opnsense') || getenv('ENAT_DISPOSABLE_LAB')) {
    exit(2);
}
$multiple = ($argv[1] ?? '') === 'multiple';
$dynamic = in_array($argv[1] ?? '', ['dynamic4', 'dynamic6'], true);
if ($dynamic) {
    // Give commit evidence the same clock as the scripted address events. Two
    // simulated minutes can pass within a single second on the test host.
    function gmdate(string $format, ?int $timestamp = null): string
    {
        return \gmdate($format, $timestamp ?? (1767225600 + intdiv(InterfaceFacts::$monotonic, 1000)));
    }
}
// Simulate only the product files. The candidate supplies its own qualification matrix.
function file_get_contents(string $file, ...$args): string|false
{
    if (!in_array($file, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
        return \file_get_contents($file, ...$args);
    }
    $core = basename($file) === 'core';
    return json_encode(['product_version' => $core ? '26.7' : '1.0.2',
        'product_id' => $core ? 'opnsense' : 'os-external-nat', 'product_arch' => 'amd64'], JSON_THROW_ON_ERROR);
}
require __DIR__ . '/simulation.php';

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
if ($dynamic) {
    $six = $argv[1] === 'dynamic6';
    InterfaceFacts::$addresses = $six ? [] : ['10.40.0.2'];
    InterfaceFacts::$addresses6 = [];
    $rule = ['addressTypes' => ['Dynamic'], 'protocols' => ['TCP']] + $ports + ($six
        ? ['families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
            'externalCIDRs' => ['2600:1234::/64'], 'targetCIDRs' => ['fd92::40/128']]
        : ['targetCIDRs' => ['10.92.0.40/32']]) + rule();
    $profiles = array_values(array_filter(VerifiedBuild::PROFILES, static fn($p) =>
        $p['addressType'] === 'Dynamic' && $p['family'] === 'IPv6' && $p['protocol'] === 'TCP'));
    verify(!$six || count($profiles) === 1);
    configure($store, $service, ['maxMappings' => 1, 'maxEndpoints' => 1, 'rules' => [$rule],
        'sharing' => $six ? $profiles : []]);
    if (!$six) {
        // IPv4 starts with trusted discovery before admission. IPv6 starts empty.
        $service->inspectCycle();
        InterfaceFacts::$monotonic += 60000;
    }
} elseif ($multiple) {
    InterfaceFacts::$addresses[] = '10.40.0.3';
    $rule = ['externalPorts' => ['56301-56302'], 'targetPorts' => ['56301'], 'targetCIDRs' => ['10.92.0.40/32']] + rule();
    configure($store, $service, ['maxMappings' => 3, 'maxEndpoints' => 2, 'rules' => [$rule],
        'sharing' => [VerifiedBuild::PROFILES[0]]]);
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
        $capabilities = Snapshot::capabilities($data);
        verify($capabilities['compatibility'] === 'Full' && $capabilities['profiles']);
        return $header + ['permissions' => ['Read', 'Write']] + $capabilities;
    }
    if ($action === 'interfaces') {
        $snapshot = InterfaceQuery::snapshot($store);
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

$lastEvent = null;
while (($line = fgets(STDIN)) !== false) {
    [$action, $raw, $fixture] = json_decode($line, true, 4, JSON_THROW_ON_ERROR) + [2 => null];
    // Only the direct stdio regression supplies a third field. HTTP never controls the fixture.
    if ($dynamic && $fixture !== null) {
        // Each named worker event runs once, independently of management retries.
        if ($fixture !== $lastEvent) {
            $lastEvent = $fixture;
            if ($six) {
                $a = '2600:1234::2';
                $b = '2600:1234::3';
                [$elapsed, InterfaceFacts::$addresses6] = match ($fixture) {
                    'first' => [1000, [$a]], 'stable' => [60000, [$a]],
                    'second' => [1000, [$a, $b]], 'limited' => [60000, [$a, $b]],
                    'expand' => [1000, [$a, $b]], 'exit' => [1000, [$b]],
                    'return', 'narrow' => [1000, [$a, $b]], 'reopen' => [60000, [$a, $b]],
                };
                if ($fixture === 'expand') {
                    configure($store, $service, ['maxEndpoints' => 2]);
                } elseif ($fixture === 'narrow') {
                    // Both addresses remain present, only B retains local eligibility.
                    configure($store, $service, ['rules' => [['externalCIDRs' => ["$b/128"]] + $rule]]);
                }
            } else {
                $a = '10.40.0.2';
                [$elapsed, InterfaceFacts::$addresses] = match ($fixture) {
                    'ambiguous' => [1000, [$a, '10.40.0.3']],
                    'unique', 'return' => [1000, [$a]], 'early' => [59999, [$a]],
                    'reopen' => [1, [$a]], 'exit' => [1000, []], 'late' => [60000, [$a]],
                };
            }
            InterfaceFacts::$monotonic += $elapsed;
            $service->inspectCycle();
        }
    } elseif ($fixture === 'portViolation') {
        verify($action === 'observe' && isset(StaticAnchor::$live['@m4']));
        StaticAnchor::$modified['@m4'] = [['protocol' => 'TCP', 'kind' => 'Rdr', 'destination' => '10.40.0.2',
            'destinationPort' => 56302, 'device' => 'vtnet2', 'translation' => ['address' => '10.92.0.40', 'port' => 56301]]];
    } elseif ($fixture !== null) {
        verify(in_array($fixture, ['no4', 'unknown6', 'up', 'failAfterReply', 'direct6'], true));
        InterfaceFacts::$addresses = $fixture === 'no4' ? [] : ['10.40.0.2'];
        InterfaceFacts::$addresses6 = in_array($fixture, ['unknown6', 'direct6'], true) ? null : ['fd40::2'];
        if ($fixture === 'direct6' && $action === 'interfaces') {
            verify(!str_contains($raw, 'IPv6'), 'Direct must not query WAN IPv6 ownership');
        }
    }
    if (!in_array($action, ['check', 'apply', 'observe', 'resume'], true)) {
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
