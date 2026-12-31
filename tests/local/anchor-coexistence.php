<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$rdr = "rdr-anchor \"external-nat\" all\n";
$fw = "anchor \"external-nat\" all\n";
$head = "nat-anchor \"miniupnpd\" all\nno rdr proto carp all\n";
$upnpRdr = "rdr-anchor \"miniupnpd\" all\n";
$upnpFw = "anchor \"miniupnpd\" all\n";
$binat = "binat on vtnet0 inet6 from 2001:db8::/64 to any -> 2001:db8:1::/64\n";
$mounted = [
    'nat' => $head . $rdr . $upnpRdr,
    'filter' => "block all\n" . $fw . $upnpFw,
    'children' => '', 'rdrRules' => '', 'filterRules' => '',
];

$check = static function (string $case, array $snapshot, bool $hooks, bool $absent = false): void {
    $read = static fn() => $snapshot;
    $sets = PfObservation::sample($read);
    verify($sets !== null && $sets['stable'] && $sets['hooks'] === $hooks, "$case hooks");
    verify(PfObservation::bothHooksAbsent($sets) === $absent, "$case absence");
    verify(PfObservation::emptyAnchor($read) === $hooks, "$case empty");
};

$check('miniupnpd last', $mounted, true);
$check('miniupnpd first', [
    'nat' => $head . $upnpRdr . $rdr, 'filter' => "block all\n" . $upnpFw . $fw,
] + $mounted, true);
$check('independent neighbors', [
    'nat' => $head . $upnpRdr . $rdr . "rdr-anchor \"other/*\" all\n" . $binat,
    'filter' => "anchor \"third\" all\n" . $fw . $upnpFw . "anchor \"external-nat-other/*\" all\n",
] + $mounted, true);
$check('RDR neighbor only', ['filter' => $fw] + $mounted, true);
$check('filter neighbor only', ['nat' => $rdr] + $mounted, true);
$check('similar name only', [
    'nat' => $head . "rdr-anchor \"external-nat-other\" all\n",
    'filter' => "anchor \"external-nat-other\" all\n",
] + $mounted, false, true);
$check('missing filter hook', ['filter' => $upnpFw] + $mounted, false);
$check('missing RDR hook', ['nat' => $head . $upnpRdr] + $mounted, false);

// A bare wildcard inside an inline anchor selects its children, not the root.
$inline = "anchor all {\n  anchor \"*\" all\n}\n";
foreach ([
    'inline wildcard' => $inline,
    'conditional parent' => "anchor in quick on vtnet0 all {\n  anchor \"*\" all\n}\n",
    'nested wildcard' => "anchor all {\n  anchor all {\n    anchor \"*\" all\n  }\n}\n",
] as $case => $block) {
    $check($case, ['filter' => $block . $fw . $upnpFw] + $mounted, true);
    $check("$case without hooks", ['nat' => $head, 'filter' => $block] + $mounted, false, true);
}

foreach ([
    'ordinary RDR' => ['nat' => $rdr . "no rdr proto carp all\n" . $upnpRdr],
    'ordinary filter' => ['filter' => $fw . "pass all\n" . $upnpFw],
    'unknown rule' => ['filter' => $fw . "unrecognized\n"],
    'nested neighbor' => ['filter' => $fw . "anchor \"other/child\" all\n"],
    'conditional neighbor' => ['nat' => $rdr . "rdr-anchor \"other\" on vtnet0 all\n"],
    'quick neighbor' => ['filter' => $fw . "anchor \"other\" quick all\n"],
    'trailing inline block' => ['filter' => $fw . $inline],
    'conditional own hook' => ['nat' => "rdr-anchor \"external-nat\" on vtnet0 all\n" . $upnpRdr],
    'quick own hook' => ['filter' => "anchor \"external-nat\" quick all\n" . $upnpFw],
    'wrong stage' => ['nat' => $rdr . "nat-anchor \"other\" all\n"],
    'RDR after BINAT' => ['nat' => $rdr . $binat . $upnpRdr],
    'own RDR after BINAT' => ['nat' => $binat . $rdr],
    'duplicate RDR' => ['nat' => $mounted['nat'] . $rdr],
    'duplicate filter' => ['filter' => $mounted['filter'] . $fw],
] as $case => $changes) {
    $check($case, $changes + $mounted, false);
}

// Ambiguous references must also prevent a claim that both hooks are absent.
foreach ([
    ['nat', "rdr-anchor \"external-nat/*\" all\n"],
    ['nat', "nat-anchor \"external-nat\" all\n"],
    ['filter', "anchor \"/external-nat/child\" all\n"],
    ['filter', "anchor {\n  anchor \"../external-nat\" all\n}\n"],
    ['filter', "anchor \"*\" all\n"],
    ['filter', "  anchor \"*\" all\n"],
    ['filter', "anchor all {\n  anchor \"/*\" all\n}\n"],
    ['filter', "anchor all {\n  anchor \"../*\" all\n}\n"],
    ['filter', "anchor all {\n  anchor \"/external-nat\" all\n}\n"],
    ['filter', "anchor all {\n  anchor \"*\" all\n"],
    ['filter', "anchor all {\n    anchor \"*\" all\n}\n"],
    ['filter', "anchor all {\n  anchor \"*\" all\n  }\n"],
    ['filter', "anchor all {\n  anchor \"*\" \n}\n"],
    ['filter', "anchor all {\n  anchor \"*\" all\n  anchor \"../external-nat\" all\n}\n"],
    ['filter', $inline . "}\n"],
    ['filter', $inline . "anchor \"*\" all\n"],
    ['nat', "rdr-anchor \"/*\" all\n"],
] as [$group, $line]) {
    $check($line, [$group => $line . $mounted[$group]] + $mounted, false);
    $check($line, [$group => $line] + ['nat' => '', 'filter' => ''] + $mounted, false);
}

foreach (['children' => "child\n", 'rdrRules' => "no rdr all\n", 'filterRules' => "pass all\n"] as $key => $text) {
    $read = static fn() => [$key => $text] + $mounted;
    verify(PfObservation::sample($read)['hooks'] && !PfObservation::emptyAnchor($read), $key);
}

// A neighbor changes between reads while our own pair remains present.
$changed = ['filter' => "block all\n" . $fw] + $mounted;
$reads = [$mounted, $changed, $mounted, $changed];
$read = static function () use (&$reads) {
    return array_shift($reads);
};
$sets = PfObservation::sample($read);
verify($sets !== null && !$sets['stable'] && !$sets['hooks'] && !PfObservation::bothHooksAbsent($sets));
verify(!PfObservation::emptyAnchor($read));
