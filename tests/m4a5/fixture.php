<?php
namespace Clemon\ExternalNat;

// Fixed inventory only. No general-purpose guest policy or CLI network parameters.
const WAN4 = ['10.40.0.2', '10.40.0.3'];
const WAN6 = ['3ffe:6e61:7404::2', '3ffe:6e61:7404::3'];
const BACK4 = '10.92.0.40';
const BACK6 = '3ffe:6e61:7403::40';

function entries(): array
{
    $entries = [];
    foreach (['a', 'b', 'c', 'd', 'e', 's'] as $id) {
        $v6 = in_array($id, ['c', 'd'], true);
        $entries[$id] = ['mappingId' => "m-$id", 'interface' => 'wan', 'mode' => 'DNAT',
            'family' => $v6 ? 'IPv6' : 'IPv4', 'protocol' => in_array($id, ['b', 'd'], true) ? 'UDP' : 'TCP',
            'addressType' => $id === 's' ? 'Static' : 'Dynamic',
            'externalPort' => match ($id) { 'e' => 56302, 's' => 56303, default => 56301 },
            'targetAddress' => $v6 ? BACK6 : BACK4, 'targetPort' => 56301];
    }
    $entries['s']['externalAddress'] = WAN4[0];
    return $entries;
}

function labPolicy(string $mode): array
{
    verify(in_array($mode, ['full', 'single', 'narrow', 'mixed', 'clear'], true));
    if ($mode === 'clear') {
        return ['rules' => [], 'sharing' => [], 'maxMappings' => 0, 'maxEndpoints' => 0];
    }
    $v4 = ['addressTypes' => ['Dynamic'], 'protocols' => ['TCP', 'UDP'], 'targetPorts' => ['56301'],
        'externalPorts' => ['56301'], 'targetCIDRs' => [BACK4 . '/32'],
        'externalCIDRs' => [WAN4[0] . '/32', WAN4[1] . '/32']] + rule();
    $rules = [$v4, ['name' => 'fixed-scope', 'protocols' => ['TCP'], 'externalPorts' => ['56302'],
        'externalCIDRs' => [WAN4[0] . '/32']] + $v4,
        ['name' => 'dual', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
            'targetCIDRs' => [BACK6 . '/128'], 'externalCIDRs' => $mode === 'narrow'
                ? [WAN6[1] . '/128'] : [WAN6[0] . '/128', WAN6[1] . '/128']] + $v4];
    if ($mode === 'mixed') {
        $rules[] = ['name' => 'static', 'addressTypes' => ['Static'], 'protocols' => ['TCP'],
            'externalCIDRs' => [WAN4[0] . '/32'], 'externalPorts' => ['56303']] + $v4;
    }
    return ['rules' => $rules, 'sharing' => $mode === 'single' ? [] : VerifiedBuild::PROFILES,
        'maxMappings' => $mode === 'mixed' ? 2 : 5, 'maxEndpoints' => $mode === 'mixed' ? 1 : 7];
}

function inventory(array $state): void
{
    verify($state['registerAnchors'] && $state['interface'] === 'wan'
        && !$state['incidents'] && !$state['orphans'] && empty($state['policyUnreadable']));
    $entries = entries();
    foreach ($state['records'] as $key => $row) {
        $id = substr($row['entry']['mappingId'], 2);
        verify(isset($entries[$id]));
        $entry = $entries[$id] + ['externalAddress' => ''];
        if (isset($row['parent'])) {
            $ip = $row['entry']['externalAddress'];
            verify($row['parent'] === "@m-$id" && $key === "@m-$id/$ip"
                && in_array($ip, $entry['family'] === 'IPv4' ? WAN4 : WAN6, true));
            $entry['externalAddress'] = $ip;
        } else {
            verify($key === "@m-$id");
        }
        verify(MappingIdentity::sameNetwork($entry, $row['entry']));
    }
}

function writeBatch(StateStore $store, MappingService $service, string $action, string $ids): array
{
    $entries = entries();
    $list = str_split($ids);
    verify($list && count(array_unique($list)) === count($list) && !array_diff($list, array_keys($entries)));
    $state = $store->mappings();
    inventory($state);
    $body = ['expectedRevision' => $state['revision'], 'upsert' => [], 'delete' => []];
    foreach ($list as $id) {
        if ($action === 'delete') {
            verify(isset($state['records']["@m-$id"]));
            $body['delete'][] = "m-$id";
        } else {
            verify(!isset($state['records']["@m-$id"]));
            $body['upsert'][] = ['intent' => 'Create', 'mapping' => $entries[$id]];
        }
    }
    $result = [];
    $service->dispatch('apply', json_encode($body, JSON_THROW_ON_ERROR),
        static function ($reply) use (&$result, $state, $action, $store, $ids, $list, $service) {
            verify(count($reply['results']) === count($list)
                && validVersions($state['revision'], $reply['revision'], $reply['results']));
            $result = ['revision' => $reply['revision'], 'risks' => count($reply['risks'])];
            foreach ($reply['results'] as $item) {
                $result['results'][$item['mappingId']] = array_intersect_key($item,
                    array_flip(['outcome', 'reason', 'mappingVersion', 'effects']));
            }
            if ($action === 'race') {
                verify($service->needsRebind());
                // A real second service deletes after the create reply but before the old rebind.
                verify(!$reply['risks'] && array_column($reply['results'], 'outcome') === array_fill(0, count($list), 'Accepted'));
                $result['delete'] = writeBatch($store, new MappingService($store), 'delete', $ids);
            }
        });
    if ($action === 'delete' || $action === 'race') {
        $after = $store->mappings();
        $deleted = $action === 'delete' ? $result : $result['delete'];
        verify($deleted['risks'] === 0);
        foreach ($list as $id) {
            $version = $action === 'delete' ? $state['records']["@m-$id"]['mappingVersion']
                : $result['results']["m-$id"]['mappingVersion'];
            $item = $deleted['results']["m-$id"];
            verify($item['outcome'] === 'Deleted' && $item['mappingVersion'] === $version
                && !isset($after['records']["@m-$id"]));
        }
    }
    return $result;
}

function observation(MappingService $service): array
{
    $view = $service->execute('observe', (object)[]);
    $data = ['revision' => $view['revision'], 'coverage' => $view['coverage'],
        'protected' => $view['protection']['complete'], 'risks' => count($view['risks']), 'mappings' => []];
    foreach ($view['mappings'] as $m) {
        $item = array_intersect_key($m, array_flip(['phase', 'reasons', 'mappingVersion', 'baseRevision', 'waiting', 'endpoints']));
        $data['mappings'][$m['mapping']['mappingId']] = $item;
    }
    return $data;
}
