<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

$list = static fn($query = []) => ManagementRequest::execute($store, 'mappings', json_encode((object)$query));
$detail = static fn($mappingId, $revision) => ManagementRequest::execute($store, 'detail', json_encode(compact('mappingId', 'revision')));
verify($list()['rows'] === []);
foreach (['[]', '{"size":0}', '{"size":101}', '{"page":"2"}', '{"search":[]}', '{"phase":null}',
    '{"phase":"active"}', '{"risk":false}', '{"sort":"device"}', '{"order":"ASC"}', '{"repair":true}',
    '{"family":"IPv4","family":"IPv6"}'] as $raw) {
    verify(ManagementRequest::execute($store, 'mappings', $raw)['error']['status'] === 400);
}
verify($detail('invalid/id', '0')['error']['status'] === 400 && $detail('multi', 0)['error']['status'] === 400);
verify($store->locked(fn() => $list())['error'] === ['status' => 503, 'code' => 'StateBusy']);

InterfaceFacts::$addresses6 = ['2606:4700::2', '2606:4700::10'];
$rule = ['name' => 'six', 'addressTypes' => ['Dynamic'], 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
    'externalCIDRs' => ['2606:4700::/64']] + rule();
$profile = ['family' => 'IPv6', 'mode' => 'DNAT', 'addressType' => 'Dynamic', 'protocol' => 'TCP',
    'multipleExternalEntries' => ['Addresses']];
configure($store, $service, ['rules' => [rule(), $rule], 'sharing' => [$profile], 'maxEndpoints' => 2]);
$dynamic = ['mappingId' => 'multi', 'interface' => 'wan', 'family' => 'IPv6', 'mode' => 'DNAT',
    'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443, 'metadata' => ['owner' => 'Ops', 'description' => 'omit-me']];
$static = example('create-delete')[1]->request->body->upsert[0];
$reply = applyBatch($store, $service, [['intent' => 'Create', 'mapping' => $dynamic], $static]);
verify(array_column($reply['results'], 'outcome') === ['Accepted', 'Accepted']);
InterfaceFacts::$monotonic += 60000;
$service->inspectCycle();
$service->execute('observe', (object)[]);
$waiting = $list(['search' => '2606:4700::10', 'risk' => 'Waiting']);
verify($waiting['total'] === 1 && $detail('multi', $waiting['revision'])['row']['waiting'][0]['reason'] === 'CapacityExceeded');
configure($store, $service, ['maxEndpoints' => 3]);
$service->inspectCycle();
$service->execute('observe', (object)[]);
$before = $store->mappings();
$writes = StaticAnchor::$writes;
$reads = 0;
StaticAnchor::$onRead = static function () use (&$reads) { ++$reads; };
$all = $list();
$status = ManagementStatus::read($store);
verify($status['usage'] === ['mappings' => 2, 'endpoints' => 3] && $status['maxMappings'] === 4
    && $status['maxEndpoints'] === 3 && $status['runtime']['Match'] === 3);
verify($all['total'] === 2 && $all['fresh'] && is_int($all['checkedAt']));
verify($all['rows'][0]['mapping']['mappingId'] === 'm-a');
$page = $list(['page' => 2, 'size' => 1, 'sort' => 'interface', 'order' => 'desc']);
verify($page['total'] === 2 && $page['page'] === 2 && $page['rows'] === [$all['rows'][1]]);
verify($list(['search' => 'wan'])['total'] === 2 && $list(['protocol' => 'UDP'])['total'] === 0);
foreach (['2606:4700::10', 'fd92::40', $static->mapping->externalAddress] as $term) {
    verify($list(['search' => $term])['total'] === 1);
}
verify($list(['search' => '443', 'family' => 'IPv6'])['total'] === 1);
$found = $list(['phase' => 'Active', 'family' => 'IPv6', 'mode' => 'DNAT', 'addressType' => 'Dynamic',
    'search' => 'oPs', 'risk' => 'None']);
verify($found['total'] === 1 && $found['rows'] === $page['rows']);
$detailRow = $detail('multi', $all['revision'])['row'];
verify($page['rows'][0]['endpointCount'] === 2 && !isset($page['rows'][0]['endpoints']) && !isset($detailRow['mapping']['externalAddress']));
verify(array_column($detailRow['endpoints'], 'address') === InterfaceFacts::$addresses6);
foreach ($detailRow['endpoints'] as $endpoint) {
    verify($endpoint['runtime']['result'] === 'Match' && $endpoint['commit']['result'] === 'Succeeded');
}
verify(!preg_match('/omit-me|vtnet2|binding|instance1|changeToken|rules/', json_encode($all)));
verify($detail('absent', $all['revision'])['error']['code'] === 'MappingNotFound');
verify(!$reads && $writes === StaticAnchor::$writes && $before === $store->mappings());
StaticAnchor::$onRead = null;

// A pending stop supersedes a previously complete sample even before SQLite advances.
$store->locked(static function ($lock) {
    fwrite($lock, "\0");
    return [];
});
$blocked = $list();
verify(!$blocked['fresh'] && in_array('RecoveryBlocked', $blocked['rows'][0]['restrictions'], true));
$store->locked(static function ($lock) {
    ftruncate($lock, 0);
    return [];
});
$sample = json_decode(file_get_contents($store->evidenceFile), true, 12, JSON_THROW_ON_ERROR);
foreach (['mappingVersion' => '0', 'reasons' => ['omit-me'], 'waiting' => [['address' => 'omit-me']]] as $key => $bad) {
    $corrupt = $sample;
    $corrupt['mappings']['@multi'][$key] = $bad;
    file_put_contents($store->evidenceFile, json_encode($corrupt));
    $invalid = $list();
    verify(!$invalid['fresh'] && !str_contains(json_encode($invalid), 'omit-me'));
}
$sample['mappings']['@multi']['endpoints'][0]['runtime']['rules'] = ['omit-me'];
file_put_contents($store->evidenceFile, json_encode($sample));
verify(!$list()['fresh'] && $list(['risk' => 'Unknown'])['total'] === 2);

StaticAnchor::$readable = false;
$config = ['rules' => []] + StateStore::configuration($before);
verify($service->configure($config, false)['risks'] !== []);
verify($detail('multi', $all['revision'])['error']['code'] === 'StaleRevision');
$stopped = $list(['risk' => 'Withdraw', 'phase' => 'Stopped']);
verify(!$stopped['fresh'] && $stopped['total'] === 2);
verify($list(['risk' => 'Unknown'])['total'] === 2 && $list(['risk' => 'Restricted'])['total'] === 2);
foreach ($detail('multi', $stopped['revision'])['row']['endpoints'] as $endpoint) {
    verify($endpoint['withdraw'] && $endpoint['runtime'] === ['result' => 'Unknown', 'checkedAt' => null]);
}
