<?php
namespace Clemon\ExternalNat;

if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !is_file('/.dockerenv')
    || getenv('ENAT_DISPOSABLE_LAB') !== false || is_dir('/usr/local/opnsense')) {
    throw new \RuntimeException('Offline Docker simulation only');
}
// MappingRequest::parse caps one apply request at eight operations.
$scenario = $argv[3] ?? 'static';
if ($argc < 3 || $argc > 4 || !in_array($scenario, ['static', 'dynamic', 'mixed'], true)
    || !preg_match('/^(0|[1-9][0-9]{0,2})$/D', $argv[1]) || (int)$argv[1] > 500
    || !preg_match('/^[1-8]$/D', $argv[2])) {
    throw new \InvalidArgumentException('Expected inventory 0..500 and batch 1..8 [static|dynamic|mixed]');
}
if (!function_exists(__NAMESPACE__ . '\\measure')) {
    function measure(string $name, callable $fn): mixed
    {
        return $fn();
    }
}

// dispatch reports post-reply failures via syslog without changing the reply.
function syslog(int $priority, string $message): bool
{
    throw new \RuntimeException('Unexpected service diagnostic during benchmark');
}

require __DIR__ . '/../support/sharing.php';

$inventory = (int)$argv[1];
$batch = (int)$argv[2];
$total = $inventory + $batch;
$types = match ($scenario) {
    'static' => ['Static'],
    'dynamic' => ['Dynamic'],
    'mixed' => ['Dynamic', 'Static'],
};
configure($store, $service, [
    'maxMappings' => $total, 'maxEndpoints' => $total,
    'rules' => [['addressTypes' => $types, 'externalPorts' => ['20000-20999']] + rule()],
]);
$template = example('create-delete')[1]->request->body->upsert[0]->mapping;
if ($scenario !== 'static') {
    InterfaceFacts::$addresses = [$template->externalAddress];
    $service->inspectCycle();
    InterfaceFacts::$monotonic += 60000;
    $service->inspectCycle();
}
$create = [];
$expectedMappings = [];
for ($i = 0; $i < $total; ++$i) {
    $mapping = clone $template;
    $mapping->mappingId = "m-$i";
    $mapping->externalPort = 20000 + $i;
    $mapping->targetPort = 30000 + $i;
    $mapping->addressType = $types[$i % count($types)];
    if ($mapping->addressType === 'Dynamic') {
        unset($mapping->externalAddress);
    }
    $expectedMappings[$mapping->mappingId] = (array)$mapping;
    $create[] = ['intent' => 'Create', 'mapping' => $mapping];
}

// Include parsing and any synchronous post-reply rebind. Exclude request construction and assertions.
$dispatch = static function (string $action, string $raw) use ($service): array {
    $service->dispatch($action, $raw, static function (array $result) use (&$reply): void {
        if (class_exists(Profile::class, false)) {
            Profile::reply();
        }
        $reply = $result;
    });
    return $reply;
};
$apply = static function (?string $name, string $outcome, array $upsert, array $delete = []) use ($store, $dispatch): void {
    $expectedRevision = $store->snapshot()['revision'];
    $raw = json_encode(compact('expectedRevision', 'upsert', 'delete'), JSON_THROW_ON_ERROR);
    $run = static fn() => $dispatch('apply', $raw);
    $reply = $name === null ? $run() : measure($name, $run);
    $results = $reply['results'];
    $ids = $delete ?: array_column(array_column($upsert, 'mapping'), 'mappingId');
    verify(!$reply['risks'] && validVersions($expectedRevision, $reply['revision'], $results));
    verify(count($results) === count($ids) && !array_diff($ids, array_column($results, 'mappingId')));
    foreach ($results as $item) {
        verify($item['outcome'] === $outcome && $item['reason'] === null, $outcome);
    }
};
$checkCount = static function (int $expected) use ($store): void {
    verify(StaticAllocation::usage($store->mappings()["records"]) === ["mappings" => $expected, "endpoints" => $expected]);
    verify(count(StaticAnchor::$live) === $expected);
};
foreach (array_chunk(array_splice($create, 0, $inventory), 8) as $seed) {
    $apply(null, 'Accepted', $seed);
}
$checkCount($inventory);

$seedRecords = $store->mappings()['records'];
$seedRules = StaticAnchor::$live;

$raw = json_encode(['expectedRevision' => $store->snapshot()['revision'],
    'candidates' => array_column($create, 'mapping')], JSON_THROW_ON_ERROR);
$check = measure('check', static fn() => $dispatch('check', $raw));
verify(array_column($check['results'], 'decision') === array_fill(0, $batch, 'Allow'));
$apply('create', 'Accepted', $create);
$checkCount($total);

$update = [];
$ids = [];
foreach ($create as $op) {
    $mapping = clone $op['mapping'];
    $mapping->metadata = ['description' => 'updated'];
    $expectedMappings[$mapping->mappingId] = (array)$mapping;
    $ids[] = $mapping->mappingId;
    $update[] = ['intent' => 'Update', 'mapping' => $mapping];
}
$writes = StaticAnchor::$writes;
$apply('update', 'Updated', $update);
$checkCount($total);

$capabilities = measure('capabilities', static fn() => Snapshot::capabilities(Snapshot::local($store)));
verify($capabilities['compatibility'] === 'Full' && count($capabilities['profiles']) === count($types));
$status = measure('status', static fn() => Snapshot::status(Snapshot::local($store)));
verify($status['usage'] === ['mappings' => $total, 'endpoints' => $total] && $status['health'] !== 'Degraded');
$interfaces = measure('interfaces', static fn() => InterfaceQuery::snapshot($store));
verify(count($interfaces['interfaces']) === 1 && $interfaces['interfaces'][0]['state'] === 'Ready');
$view = measure('observe', static fn() => $dispatch('observe', '{}'));
verify(!$view['risks'] && $view['coverage']['runtime'] && $view['coverage']['declarations']);
verify(count($view['mappings']) === $total);
foreach ($view['mappings'] as $item) {
    $id = $item['mapping']['mappingId'];
    verify(isset($expectedMappings[$id]) && $item['mapping'] == $expectedMappings[$id], $id);
    unset($expectedMappings[$id]);
    verify($item['phase'] === 'Active' && count($item['endpoints']) === 1 && empty($item['waiting']), $id);
    $endpoint = $item['endpoints'][0];
    verify($endpoint['address'] === $template->externalAddress && $endpoint['commit']['result'] === 'Succeeded'
        && $endpoint['runtime']['result'] === 'Match', $id);
}
verify(!$expectedMappings);

$before = $store->mappings();
measure('inspect', static fn() => $service->inspectCycle());
verify($store->mappings() === $before && StaticAnchor::$writes === $writes);
if (getenv('P8A1_REPAIR') === '1') {
    // Remove one complete simulated pair, never a product or device rule.
    $live = StaticAnchor::$live;
    unset(StaticAnchor::$live[array_key_last($live)]);
    $reply = measure('repair', static fn() => $service->execute('rebind', (object)[]));
    verify(!$reply['risks'] && StaticAnchor::$writes === $writes + 1 && StaticAnchor::$live == $live);
    verify($store->mappings() === $before);
}
$apply('delete', 'Deleted', [], $ids);
$checkCount($inventory);
verify($store->mappings()['records'] == $seedRecords && StaticAnchor::$live == $seedRules);
