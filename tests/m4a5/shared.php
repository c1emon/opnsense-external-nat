<?php
namespace Clemon\ExternalNat;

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
