<?php
require_once __DIR__ . '/probe.php';

$pf = [
    'nat' => "no nat proto carp all\nno rdr proto carp all\nrdr-anchor \"external-nat\" all\n",
    'filter' => "block all\nanchor \"external-nat\" all\n",
    'children' => '',
    'rdrRules' => "rdr on vtnet0 inet proto tcp from any to 10.40.0.2 port = 8443 tag enat_0123456789abcdef -> 10.50.0.10 port 443\n",
    'filterRules' => "pass in quick on vtnet0 inet proto tcp from any to 10.50.0.10 port = 443 flags S/SA keep state label \"enat_0123456789abcdef\" tagged enat_0123456789abcdef\n",
];

function expect(array $report, string $result, bool $blocked, string $conflict = 'Clear'): void
{
    if ($report['runtime']['result'] !== $result || $report['blocked'] !== $blocked || $report['conflict'] !== $conflict) {
        throw new LogicException("Expected $result/$conflict, got " . json_encode($report));
    }
}
$check = fn(array $changes) => inspect(fn() => $changes + $pf);
expect($check([]), 'Match', false);
if (Clemon\ExternalNat\PfObservation::emptyAnchor(fn() => $pf)
    || !Clemon\ExternalNat\PfObservation::emptyAnchor(fn() => ['rdrRules' => '', 'filterRules' => ''] + $pf)) {
    throw new LogicException('Expected empty reserved anchor only');
}
expect($check(['filterRules' => '']), 'Missing', true);
expect($check(['filterRules' => '', 'rdrRules' => '']), 'Missing', false);
$drift = $check(['rdrRules' => str_replace('10.50.0.10', '10.50.0.11', $pf['rdrRules'])]);
expect($drift, 'Different', true);
if ($drift['runtime']['rules'][0]['translation']['address'] !== '10.50.0.11') {
    throw new LogicException('Wrong target');
}
expect($check(['filterRules' => str_replace(' quick', '', $pf['filterRules'])]), 'Different', true);
expect($check(['filterRules' => str_replace('from any', 'from ! 10.0.0.1', $pf['filterRules'])]), 'Unknown', true);
expect($check(['children' => "other\n"]), 'Unknown', true);
expect($check(['rdrRules' => str_repeat($pf['rdrRules'], 2)]), 'Different', true);
expect($check(['filterRules' => "pass all\n"]), 'Unknown', true);
expect($check(['filter' => $pf['filter'] . "pass all\n"]), 'Unknown', true, 'Unknown');
expect($check(['filter' => '']), 'Unknown', true, 'Unknown');
expect($check(['nat' => str_repeat($pf['nat'], 2)]), 'Unknown', true, 'Unknown');
expect(inspect(fn() => throw new RuntimeException()), 'Unknown', true, 'Unknown');
$samples = [$pf, ['rdrRules' => ''] + $pf];
expect(inspect(function () use (&$samples) {
    return array_shift($samples);
}), 'Unknown', true, 'Unknown');
$admin = "rdr on vtnet0 inet proto tcp from any to 10.40.0.2 port = 8443 -> 10.50.0.11 port 443\n";
expect($check(['nat' => $admin . $pf['nat']]), 'Match', true, 'AdminConflict');
$alias = str_replace('10.40.0.2', '<address>', $admin);
expect($check(['nat' => $alias . $pf['nat']]), 'Match', true, 'Unknown');
foreach (['8443' => '8444', 'vtnet0' => 'vtnet1', '10.40.0.2' => '10.40.0.3', 'tcp' => 'udp'] as $from => $to) {
    expect($check(['nat' => str_replace($from, $to, $admin) . $pf['nat']]), 'Match', false);
}
expect($check(['nat' => str_replace('8443', '8444', $alias) . $pf['nat']]), 'Match', false);
foreach (['rdr pass', 'rdr log', 'rdr pass log', 'rdr log (all)'] as $action) {
    $rule = str_replace('rdr on', "$action on", $admin);
    expect($check(['nat' => $rule . $pf['nat']]), 'Match', true, 'AdminConflict');
    expect($check(['nat' => str_replace('8443', '8444', $rule) . $pf['nat']]), 'Match', false);
}
$group = str_replace('vtnet0', 'uplinks', $admin);
$npt = "binat on vtnet0 inet6 from 2001:db8::/64 to any -> 2001:db8:1::/64\n";
expect($check(['nat' => $pf['nat'] . $npt]), 'Match', false);
expect($check(['nat' => $admin . $pf['nat'] . $npt]), 'Match', true, 'AdminConflict');
expect($check(['nat' => $pf['nat'] . "binat on vtnet0 inet from 10.0.0.1 to any -> 10.40.0.2\n"]),
    'Match', true, 'Unknown');
expect($check(['nat' => $pf['nat'] . "binat-anchor \"external-nat\" all\n"]), 'Unknown', true, 'Unknown');
expect($check(['filter' => "anchor {\n  anchor \"../external-nat\" all\n}\n" . $pf['filter']]),
    'Unknown', true, 'Unknown');
expect($check(['nat' => $group . $pf['nat']]), 'Match', true, 'Unknown');
expect($check(['nat' => str_replace('8443', '8444', $group) . $pf['nat']]), 'Match', false);
foreach (['filter' => "\tanchor \"/external-nat\" all\n", 'nat' => "  rdr-anchor \"external-nat\" all\n"] as $k => $line) {
    $duplicate = [$k => $line . $pf[$k]];
    expect($check($duplicate), 'Unknown', true, 'Unknown');
    $empty = $duplicate + ['rdrRules' => '', 'filterRules' => ''] + $pf;
    if (Clemon\ExternalNat\PfObservation::emptyAnchor(fn() => $empty)) {
        throw new LogicException('Unexpected inline hook accepted');
    }
}
$bad = ['nat' => $admin . $pf['nat'], 'rdrRules' => str_replace('.10 port', '.11 port', $pf['rdrRules'])] + $pf;
foreach (['filter' => "pass all\n" . $pf['filter'], 'filterRules' => null, 'children' => null] as $key => $value) {
    $samples = [$bad, [$key => $value] + $bad];
    $partial = inspect(function () use (&$samples) {
        return array_shift($samples);
    });
    expect($partial, 'Unknown', true, 'AdminConflict');
    if ($partial['runtime']['rules'][0]['translation']['address'] !== '10.50.0.11'
        || $partial['coverage']['runtime'] || $partial['coverage']['conflicts']) {
        throw new LogicException('Unexpected partial evidence');
    }
}
$duplicate = ['rdrRules' => str_repeat($bad['rdrRules'], 2)] + $bad;
$samples = [$duplicate, ['rdrRules' => $duplicate['rdrRules'] . $pf['rdrRules']] + $bad];
$partial = inspect(function () use (&$samples) {
    return array_shift($samples);
});
expect($partial, 'Unknown', true, 'AdminConflict');
if (array_column(array_column($partial['runtime']['rules'], 'translation'), 'address') !== ['10.50.0.11', '10.50.0.11']) {
    throw new LogicException('Lost verified duplicates');
}
echo "Interface groups, pass/log, stage order, inline hooks and independent evidence: OK\n";
echo "PF pair, drift, duplicates, hook order, failures and conflict scope: OK\n";
