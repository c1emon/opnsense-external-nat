<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';

require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

function check(bool $ok): void
{
    if (!$ok) {
        throw new \RuntimeException('Test failed');
    }
}

function reject(callable $op): void
{
    try {
        $op();
    } catch (\LogicException | \RuntimeException | \JsonException) {
        return;
    }
    throw new \RuntimeException('Expected rejection');
}

$dir = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$store = simulatedStore($dir);
$service = new MappingService($store);
$store->initialize();
$initial = StateStore::configuration($store->mappings());
check($initial === ['revision' => '0', 'interface' => 'wan', 'maxMappings' => 0, 'maxEndpoints' => 0,
    'stabilitySeconds' => 60, 'inspectionMinutes' => 1, 'rules' => [], 'sharing' => []]);
$doc = $initial;
$rule = ['name' => 'web', 'families' => ['IPv4'], 'protocols' => ['TCP'], 'modes' => ['DNAT'],
    'addressTypes' => ['Static'], 'externalPorts' => ['80', '8000-8999']];
$doc['rules'] = [$rule];
$parse = fn($data) => StaticPolicy::parse(json_encode($data, JSON_THROW_ON_ERROR));
$config = $parse($doc);
$examples = getenv('ENAT_EXAMPLES') ?: __DIR__ . '/../../../external-nat-controller/contracts/gateway/v1/examples';
$item = json_decode(file_get_contents("$examples/create-delete.json"), false, 32, JSON_THROW_ON_ERROR)->steps[0]->request->body->candidates[0];
check(StaticPolicy::denial($item, $config) === 'LocalDenied');
$public = clone $item;
$public->externalAddress = '8.8.8.8';
foreach ([80, 8000, 8999, 9000] as $port) {
    $public->externalPort = $port;
    check((StaticPolicy::denial($public, $config) === null) === ($port !== 9000));
}
foreach (['0.0.0.0', '127.1.1.1', '192.0.2.1', '224.1.1.1', '255.255.255.255', '169.254.3.4'] as $ip) {
    check(StaticPolicy::category($ip) === null);
}
check(StaticPolicy::category('100.127.255.255') === 'Shared' && StaticPolicy::category('100.128.0.0') === 'GlobalUnicast');
foreach (['interface' => '', 'maxEndpoints' => -1, 'maxMappings' => '3', 'rules' => (object)[], 'revision' => 0, 'extra' => 1] as $k => $v) {
    reject(fn() => $parse(array_replace($doc, [$k => $v])));
}
foreach ([['enabled' => false, 'protocols' => ['TCP', 'SCTP']], ['externalPorts' => ['*', '80']],
    ['externalPorts' => ['0']], ['externalPorts' => [80]], ['externalPorts' => ['81-80']],
    ['targetPorts' => ['65536']], ['targetCIDRs' => []], ['externalCIDRs' => ['::/0']],
    ['addressCategories' => null], ['enabled' => 0], ['extra' => ['x']]] as $change) {
    reject(fn() => $parse(array_replace($doc, ['rules' => [array_replace($rule, $change)]])));
}
reject(fn() => StaticPolicy::parse(str_replace('"name":', '"n\u0061me":"x","name":', json_encode($doc))));
$a = $rule + ['addressCategories' => ['Private'], 'externalCIDRs' => ['10.40.0.0/24'],
    'targetCIDRs' => ['10.50.0.10/32'], 'targetPorts' => ['443']];
$b = array_replace($a, ['name' => 'alt', 'externalPorts' => ['9443'], 'targetPorts' => ['444']]);
$doc['rules'] = [$a, $b];
check(StaticPolicy::denial($item, $parse($doc)) === null);
$wide = $doc;
$wide['rules'][0]['externalPorts'] = ['*'];
$bad = clone $item;
$bad->externalPort = 65535;
check(StaticPolicy::denial($bad, $parse($wide)) === null);
$bad->externalAddress = '10.40.1.2';
check(StaticPolicy::denial($bad, $parse($wide)) === 'LocalDenied');
$bad->targetAddress = $bad->externalAddress;
check(StaticPolicy::invalid($bad) === 'InvalidEntry');
$bad = clone $item;
$bad->targetPort = 444;
check(StaticPolicy::denial($bad, $parse($doc)) === 'LocalDenied');
$doc['maxMappings'] = 1;
$store->locked(function () use ($service, $parse, $doc) {
    reject(fn() => $service->configure($parse($doc), false));
    return [];
});
$service->configure($parse($doc), true);
check($initial === StateStore::configuration($store->mappings()));
$service->configure($parse($doc), false);
reject(fn() => $service->configure($parse($doc), false));
$state = $store->mappings();
$state['records']['@m-a'] = [
    'entry' => (array)$item, 'baseRevision' => '1', 'mappingVersion' => '2',
    'phase' => 'Active', 'reason' => 'CapacityExceeded', 'withdraw' => false, 'deviations' => [],
    'confirming' => false, 'endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null,
];
$state = $store->locked(fn() => $store->saveMappings($state));
$config = StateStore::configuration($state);
reject(fn() => $service->configure(array_replace($config, ['interface' => 'opt1']), false));
$config['maxMappings'] = 0;
$config['rules'] = [];
check($service->configure($config, true)['affected'] === ['m-a'] && $store->mappings() === $state);
// Abort the declaration write after settings and rules have been written.
$db = new \SQLite3($dir . '/state.sqlite');
$db->exec("CREATE TRIGGER abort_stop BEFORE UPDATE ON declarations
    BEGIN SELECT RAISE(ABORT, 'injected stop failure'); END");
try {
    $service->configure($config, false);
    throw new \RuntimeException('Missing transaction failure');
} catch (\Exception $error) {
    check(str_contains($error->getMessage(), 'injected stop failure'));
}
$db->exec('DROP TRIGGER abort_stop');
$db->close();
check($store->mappings() === $state);
check(!$service->configure($config, false)['risks']);
$doc['revision'] = '3';
$service->configure($parse($doc), false);
$row = $store->mappings()['records']['@m-a'];
check($row['phase'] === 'Stopped' && $row['reason'] === 'LocalDenied' && !$row['withdraw']);
check($service->retryWithdrawals() === ['revision' => '4', 'risks' => []]);
$db = new \SQLite3($dir . '/state.sqlite');
check($db->querySingle('SELECT count(*) FROM attempts') === 0);
$db->exec("UPDATE declarations SET payload=json_set(payload, '$.deviations', json('[1]'))");
reject($store->mappings(...));
$db->exec('PRAGMA user_version=4');
$db->close();
reject($store->mappings(...));
unlink($dir . '/state.sqlite');
rmdir($dir);
unlink($dir . '.lock');
echo "Policy, preview, storage and zero-attempt revocation passed\n";
