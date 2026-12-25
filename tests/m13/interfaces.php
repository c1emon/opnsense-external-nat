<?php

use Clemon\ExternalNat\InterfaceFacts;
use Clemon\ExternalNat\InterfaceQuery;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1') {
    exit(2);
}
$lib = '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/';
require_once $lib . 'InterfaceFacts.php';
require_once $lib . 'InterfaceQuery.php';
require_once $lib . 'StateStore.php';

function check(bool $ok, string $name): void
{
    if (!$ok) {
        throw new LogicException($name);
    }
}

function reject(callable $action): void
{
    try {
        $action();
    } catch (RuntimeException | InvalidArgumentException | JsonException $error) {
        return;
    }
    throw new LogicException('Unexpected success');
}

$q = '{"interface":"wan","family":"IPv4"}';
$v6 = str_replace('IPv4', 'IPv6', $q);
check(InterfaceQuery::families('{"queries":[' . $v6 . ',' . $q . ']}') === ['IPv6', 'IPv4'], 'order');
foreach ([
    '{}', '{"queries":[]}', '{"queries":{"0":' . $q . '}}', '{"queries":[' . $q . ',' . $q . ']}',
    '{"queries":[{"interface":"lan","interface":"wan","family":"IPv4"}]}',
    '{"queries":[{"interface":"wan","family":"IPv6","fa\u006dily":"IPv4"}]}',
    '{"queries":[],"queries":[' . $q . ']}', '{"queries":[' . $q . '],"extra":1}',
    '{"queries":[{"interface":"wan","family":false}]}',
] as $bad) {
    reject(fn() => InterfaceQuery::families($bad));
}
echo "Interface queries, types, duplicates: OK\n";

umask(0077);
$root = sys_get_temp_dir() . '/facts-' . bin2hex(random_bytes(6));
check(mkdir($root, 0700), 'fixture');
$store = new StateStore($root . '/db', $root . '/lock');
$store->initialize();
$store->enableAnchors('0');
$fail = fn() => throw new LogicException('read before grant');
check(InterfaceFacts::collect($store->snapshot(...), $fail, $fail)['error'] === 'LocalDenied', 'default');
reject(fn() => $store->allowWanRead('0', true));
$grant = $store->allowWanRead('1', true);
check($grant['readWan'] && $grant['revision'] === '2' && $grant['registerAnchors'], 'migrate');
check($store->allowWanRead('2', true) === $grant, 'idempotent');
$path = "$root/config.xml";
file_put_contents($path, '<opnsense><interfaces><wan><enable/><if>vtnet0</if><ipaddr>10.40.0.2</ipaddr>'
    . '<ipaddrv6>2001:db8::1</ipaddrv6></wan></interfaces></opnsense>');
$pending = "$root/assignments";
$binding = fn() => InterfaceFacts::binding($path, $pending);
$flags = array_fill_keys(['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'], false);
$static = [
    'address' => '2001:db8::1', 'prefixLength' => 64, 'flags' => $flags,
    'preferredUntil' => -1, 'validUntil' => -1,
];
$sample = [
    'index' => 2, 'link' => 'Up', 'ipv6Enabled' => true, 'now' => 100, 'observed' => 1800000000,
    'IPv4' => [['address' => '10.40.0.2', 'prefixLength' => 24]],
    'IPv6' => [
        $static,
        ['address' => '2001:db8::2', 'flags' => ['temporary' => true] + $flags,
            'preferredUntil' => 95, 'validUntil' => 160] + $static,
        ['address' => '2001:db8::3', 'preferredUntil' => 150] + $static,
    ],
];
$collect = fn(callable $read) => InterfaceFacts::collect($store->snapshot(...), $binding, $read);
$pair = function (array $first, array $last) use ($collect) {
    $queue = [$first, $last];
    return $collect(function ($device) use (&$queue) {
        check($device === 'vtnet0', 'device binding');
        return json_encode(array_shift($queue), JSON_THROW_ON_ERROR);
    });
};
$next = ['now' => 101, 'observed' => 1800000001, 'IPv6' => array_reverse($sample['IPv6'])] + $sample;
$normal = $pair($sample, $next);
check($normal['IPv6']['observedAt'] === gmdate('c', $next['observed']), 'time of second probe');
$wrong = ['IPv4' => [['address' => '192.0.2.1', 'prefixLength' => 24]]] + $sample;
check($pair($wrong, $wrong)['IPv4']['addresses'] === [], 'unconfirmed address identity');
reject(fn() => $pair($sample, ['observed' => null] + $next));
foreach (['{', '{"wan":{"pending_action":"delete"}}',
    '{"lan":{"pending_action":"relink","pending_if":"vtnet0"}}'] as $todo) {
    file_put_contents($pending, $todo);
    reject(fn() => $collect($fail));
}
file_put_contents($pending, '{"lan":{"pending_action":"relink","pending_if":"vtnet2"}}');
check($pair($sample, $next) === $normal, 'unrelated assignment');
reject(fn() => $collect(function () use ($pending, $sample) {
    file_put_contents($pending, '{"wan":{"pending_action":"relink","pending_if":"vtnet1"}}');
    return json_encode($sample);
}));
unlink($pending);
$xml = file_get_contents($path);
$mode = fn($name) => file_put_contents($path, str_replace('2001:db8::1', $name, $xml));
$mode('6rd');
$tunnel = $pair($sample, $next);
check($tunnel['IPv4']['complete'] && !$tunnel['IPv6']['complete'] && $tunnel['IPv6']['addresses'] === []
    && $tunnel['IPv6']['device'] === null && $tunnel['IPv6']['readiness'] === 'Unknown', 'split device');
reject(fn() => $collect(function () use ($mode, $sample) {
    $mode('6to4');
    return json_encode($sample);
}));
file_put_contents($path, $xml);
$decode = fn($data) => InterfaceQuery::response(json_encode($data, JSON_THROW_ON_ERROR), ['IPv6', 'IPv4']);
check($decode($normal)['interfaces'][0]->family === 'IPv6' && $decode($tunnel)['interfaces'][0]->device === null,
    'validated response order');
check($decode(['revision' => '2', 'error' => 'LocalDenied'])['error']['code'] === 'LocalDenied', 'local denial');
foreach (['LocalDenied', 'Unexpected', null] as $error) {
    reject(fn() => $decode(['error' => $error] + $normal));
}
foreach (['link', 'observedAt', 'readiness', 'reasons', 'device'] as $missing) {
    $broken = $normal;
    unset($broken['IPv4'][$missing]);
    reject(fn() => $decode($broken));
}
$broken = $normal;
$broken['IPv4']['observedAt'] = 'invalid';
reject(fn() => $decode($broken));
$broken = $normal;
$broken['IPv4']['addresses'] = new stdClass();
reject(fn() => $decode($broken));
$broken['IPv4']['addresses'] = [];
reject(fn() => $decode($broken));
$broken = $normal;
$broken['IPv6']['addresses'][0]['validLifetime']['seconds'] = 0;
reject(fn() => $decode($broken));
$broken = $normal;
$broken['IPv6']['addresses'][0]['flags']['anycast'] = null;
reject(fn() => $decode($broken));
echo "Pending assignment, family binding, observedAt and configd response: OK\n";
check($normal['IPv4']['complete'] && $normal['IPv4']['addresses'][0]['prefixLength'] === 24, 'v4');
check($normal['IPv6']['complete'] && $normal['IPv6']['readiness'] === 'Ready', 'countdown and order');
$items = $normal['IPv6']['addresses'];
check($items[0]['validLifetime'] === ['kind' => 'Infinite', 'seconds' => null], 'infinite');
check($items[0]['flags']['temporary'] === false, 'confirmed zero flags');
check($items[1]['flags']['temporary'] && $items[1]['preferredLifetime']['kind'] === 'Expired'
    && $items[1]['validLifetime']['seconds'] === 59, 'expired and finite');
check($items[2]['preferredLifetime']['seconds'] === 49 && $items[2]['validLifetime']['kind'] === 'Infinite'
    && !isset($items[2]['validUntil']), 'mixed lifetimes');
foreach (['Down', 'Unknown'] as $link) {
    $bad = ['link' => $link] + $sample;
    $down = $pair($bad, $bad);
    check(!$down['IPv4']['complete'] && !$down['IPv6']['complete'], 'link unstable');
}
foreach ([false, null] as $enabled) {
    $bad = ['ipv6Enabled' => $enabled] + $sample;
    $partial = $pair($bad, $bad);
    check(!$partial['IPv6']['complete'] && $partial['IPv4']['complete'], 'IPv6 enabled state');
}
foreach ([
    ['address' => '10.40.0.2', 'prefixLength' => 33],
    ['address' => '10.40.0.3', 'prefixLength' => 24],
    $sample['IPv4'][0],
] as $extra) {
    $bad = $sample;
    $bad['IPv4'][] = $extra;
    check(!$pair($sample, $bad)['IPv4']['complete'], 'invalid or changed IPv4');
}
foreach ([
    ['preferredUntil' => -2], ['validUntil' => 12], ['flags' => []],
    ['flags' => ['temporary' => 0] + $flags], ['flags' => ['tentative' => true] + $flags],
    ['address' => '2001:db8::4'], ['prefixLength' => 129],
] as $change) {
    $bad = ['IPv6' => [$change + $static]] + $sample;
    $partial = $pair($bad, $bad);
    check(!$partial['IPv6']['complete'] && $partial['IPv4']['complete'], 'unsafe IPv6');
}
$changed = $sample;
$changed['IPv6'][1]['flags'] = null;
$partial = $pair($changed, $changed);
check(!$partial['IPv6']['complete'] && $partial['IPv4']['complete']
    && $partial['IPv6']['addresses'][1]['flags']['temporary'] === null
    && $partial['IPv6']['addresses'][1]['preferredLifetime']['kind'] === 'Unknown', 'per-address ioctl failure');
$changed = $sample;
$changed['IPv6'][1]['validUntil']++;
check(!$pair($sample, $changed)['IPv6']['complete'], 'changed deadline');
reject(fn() => $pair($sample, ['index' => 3] + $sample));
reject(fn() => $pair($sample, ['now' => 99] + $sample));
reject(fn() => $collect(fn() => ''));
reject(fn() => $collect(fn() => '{}'));
reject(fn() => $collect(function () use ($store, $sample) {
    if ($store->snapshot()['readWan']) {
        $store->allowWanRead('2', false);
    }
    return json_encode($sample, JSON_THROW_ON_ERROR);
}));
check($store->snapshot()['revision'] === '3' && !$store->snapshot()['readWan'], 'revoke');
check(unlink("$root/db/state.sqlite") && rmdir("$root/db") && unlink("$root/lock")
    && unlink($path) && rmdir($root), 'cleanup');
echo "Dual-stack JSON, deadlines, device changes, per-family failures and authorization: OK\n";
