<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$entry = ['mappingId' => 'follow', 'interface' => 'wan', 'family' => 'IPv6', 'mode' => 'DNAT',
    'protocol' => 'TCP', 'addressType' => 'Dynamic', 'externalAddress' => '', 'externalPort' => 8443,
    'targetAddress' => 'fd92::40', 'targetPort' => 443];
$declaration = ['entry' => $entry, 'baseRevision' => '1', 'mappingVersion' => '2',
    'phase' => 'Active', 'reason' => null, 'attempts' => []];
$attempt = ['endpointVersion' => '3', 'device' => 'vtnet2', 'result' => 'Succeeded',
    'appliedAt' => '2026-01-01T00:00:00Z', 'withdraw' => false, 'confirming' => false, 'deviations' => []];
$binding = ['binding' => '["boot","vtnet2","instance"]'];
$a = ['address' => '2606:4700::1'] + $binding + $attempt;
$b = ['address' => '2606:4700::2'] + $binding + $attempt;
$state = static fn(array $attempts) => ['@follow' => ['attempts' => $attempts] + $declaration];
$rows = static fn(array $attempts) => DynamicRows::expand($state($attempts));
$usage = static fn(array $attempts) => StaticAllocation::usage($rows($attempts));
verify($usage([]) === ['mappings' => 1, 'endpoints' => 0] && array_keys($rows([])) === ['@follow']);
verify($usage([$a, $b]) === ['mappings' => 1, 'endpoints' => 2]);
$failed = ['result' => 'Failed', 'appliedAt' => null] + $a;
verify($usage([$failed, $b])['endpoints'] === 1);
verify($usage([['withdraw' => true] + $failed, $b])['endpoints'] === 2);
verify($usage([['result' => 'Pending'] + $failed, $b])['endpoints'] === 2);
$stopped = $state([['withdraw' => true] + $a, $b]);
$stopped['@follow']['phase'] = 'Stopped';
$stopped['@follow']['reason'] = 'AdminConflict';
verify(StaticAllocation::usage(DynamicRows::expand($stopped)) === ['mappings' => 1, 'endpoints' => 1]);
$gateway = ['revision' => '4', 'interface' => 'wan'];
MappingDeclaration::validate('@follow', $state([$a, $b])['@follow'], $gateway);
rejects(fn() => MappingDeclaration::validate('@follow', $state([$a, ['endpointVersion' => '4'] + $a])['@follow'], $gateway));
rejects(fn() => MappingDeclaration::validate('@follow', $state([array_diff_key($a, $binding)])['@follow'], $gateway));

// Independent pfctl output. The address is part of the legacy tag even when
// multiple endpoints were committed in the same revision.
$sample = static function (array $attempts, string $id = 'follow'): array {
    $rdrRules = $filterRules = [];
    foreach ($attempts as $item) {
        $ip = $item['address'];
        $tag = 'enat_' . substr(hash('sha256', "$id:$ip:" . $item['endpointVersion']), 0, 16);
        $rdrRules[] = "rdr on vtnet2 inet6 proto tcp from any to $ip port = 8443 tag $tag -> fd92::40 port 443";
        $filterRules[] = "pass in quick on vtnet2 inet6 proto tcp from any to fd92::40 port = 443"
            . " flags S/SA keep state label \"$tag\" tagged $tag";
    }
    return compact('rdrRules', 'filterRules') + ['stable' => true, 'hooks' => true, 'children' => [], 'nat' => []];
};
$both = $rows([$a, $b]);
$children = DynamicRows::children($both, '@follow');
verify(array_keys($children) === ['@follow/2606:4700::1', '@follow/2606:4700::2']);
[$first, $second] = array_keys($children);
verify($both['@follow']['entry'] === $entry && $both[$first]['entry'] === array_replace($entry, ['externalAddress' => $a['address']]));
verify(StaticPolicy::invalid((object)$entry) === 'UnsupportedProfile');
rejects(fn() => StaticAnchor::render($both));
$pf = StaticAnchor::reconcile($both, $sample([$b, $a]));
verify($pf['complete'] && $pf['live'] === $children && count($pf['reports']) === 2);

$left = DynamicRows::children($rows([$b]), '@follow');
verify($usage([$b]) === ['mappings' => 1, 'endpoints' => 1] && $left === [$second => $both[$second]]);
$pf = StaticAnchor::reconcile($both, $sample([$b]));
verify($pf['complete'] && $pf['live'] === $left && $pf['reports'][$first]['runtime']['result'] === 'Missing');
$new = ['endpointVersion' => '4', 'appliedAt' => '2026-01-01T00:01:00Z'] + $a;
$back = $rows([$new, $b]);
verify($back[$first]['endpointVersion'] === '4' && $back[$second] === $both[$second]);
$pf = StaticAnchor::reconcile($back, $sample([$a, $b]));
verify(!$pf['complete'] && count($pf['foreign']) === 2 && $pf['live'] === $left);
verify(StaticAnchor::reconcile($back, $sample([$new, $b]))['live'] === DynamicRows::children($back, '@follow'));

// A legacy static row retains both its key and tag through the projection.
$fixed = ['mappingId' => 'fixed', 'addressType' => 'Static', 'externalAddress' => $a['address']] + $entry;
$static = ['@fixed' => ['entry' => $fixed, 'attempts' => [array_diff_key($a, $binding)]] + $declaration];
$flat = DynamicRows::expand($static);
verify(array_keys($flat) === ['@fixed'] && StaticAllocation::usage($flat) === ['mappings' => 1, 'endpoints' => 1]);
verify(StaticAnchor::render($flat) === StaticAnchor::render([['entry' => $fixed] + $attempt]));
verify(StaticAnchor::reconcile($flat, $sample([$a], 'fixed'))['live'] === $flat);

// A single version can require both confirmation and several withdrawals.
// Use the same validated evidence for dynamic usage and legacy static allocation.
$drift = ['address' => $a['address'], 'externalPort' => 8443, 'protocol' => 'TCP',
    'targetAddress' => 'fd92::99', 'targetPort' => 443, 'endpointVersion' => '3'];
$verified = ['withdrawal' => 'Verified'] + $drift;
$pending = ['withdrawal' => 'Pending', 'targetPort' => 444] + $drift;
$unknown = ['withdrawal' => 'Unknown', 'targetPort' => 445] + $drift;
foreach ([
    [['confirming' => true] + $a, 1],
    [['deviations' => [$verified]] + $failed, 0],
    [['deviations' => [$verified, $pending]] + $failed, 1],
    [['deviations' => [$unknown]] + $failed, 1],
    [['confirming' => true, 'withdraw' => true, 'deviations' => [$pending, $unknown]] + $a, 1],
] as [$evidence, $count]) {
    $record = ['phase' => 'Stopped', 'reason' => 'AdminConflict', 'attempts' => [$evidence]] + $declaration;
    MappingDeclaration::validate('@follow', $record, $gateway);
    $expected = ['mappings' => 1, 'endpoints' => $count];
    verify(StaticAllocation::usage(DynamicRows::expand(['@follow' => $record])) === $expected);
    $flat = MappingDeclaration::toStatic(['entry' => $fixed, 'attempts' => [array_diff_key($evidence, $binding)]] + $record);
    verify(StaticAllocation::usage(['@fixed' => $flat]) === $expected);
}
verify(StaticAllocation::usage([['phase' => 'Stopped', 'endpointVersion' => null, 'withdraw' => true]])['endpoints'] === 0);
