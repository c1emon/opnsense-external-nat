<?php
// Read-only comparison in the disposable guest. Never print rule contents.
use Clemon\ExternalNat\PfObservation;
use Clemon\ExternalNat\RuntimeReader;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || $argc !== 2 || !in_array($argv[1], ['main', 'paths', 'pools', 'features', 'empty', 'owned', 'child'], true)) {
    exit(2);
}
require __DIR__ . '/lib/autoload.php';

function check(bool $ok, string $where): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL $where\n");
        exit(1);
    }
}

function probe(string $mode): object
{
    $p = proc_open(['/bin/timeout', '-k', '1', '5', '/tmp/pfread', $mode], [
        ['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1],
    ], $pipes);
    check(is_resource($p), 'start probe');
    $text = stream_get_contents($pipes[1], 8388609);
    fclose($pipes[1]);
    check(proc_close($p) === 0 && $text !== false && strlen($text) <= 8388608, 'probe read');
    $snapshot = json_decode($text);
    check(($snapshot->enabled ?? null) === true && is_array($snapshot->names ?? null)
        && is_array($snapshot->children ?? null) && is_array($snapshot->rules ?? null), 'probe snapshot');
    return $snapshot;
}

function compareOwned(object $rule, string $line, string $stage, string $where): void
{
    $rdr = $stage === 'rdr';
    $parsed = PfObservation::parse($line, $rdr ? 'Rdr' : 'Filter');
    check($parsed !== null, "$where unsupported text");
    $tcpFilter = !$rdr && $parsed['protocol'] === 'TCP';
    $ipv4 = $parsed['family'] === 'IPv4';
    $hostMask = $ipv4 ? '255.255.255.255' : 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff';
    // PF_OP_NONE=0, PF_OP_EQ=2. The TCP filter profile uses flags S/SA.
    $expected = [
        'action' => strtolower($parsed['action']), 'device' => $parsed['device'],
        'sourceType' => 0, 'destinationType' => 0, 'natPool' => [],
        'labels' => $parsed['label'] === null ? [] : [$parsed['label']],
        'family' => $parsed['family'], 'protocol' => $parsed['protocol'],
        'ifnot' => 0, 'tagNot' => 0, 'natpass' => 0, 'rt' => 0, 'routePool' => [],
        'log' => 0, 'logif' => 0,
        'source' => $parsed['source'], 'sourcePort' => 0, 'sourcePortOp' => 0, 'sourceNeg' => 0,
        'sourceMask' => $parsed['source'] === 'any' ? ($ipv4 ? '0.0.0.0' : '::') : $hostMask,
        'destination' => $parsed['destination'], 'destinationPort' => $parsed['destinationPort'],
        'destinationPortOp' => 2, 'destinationNeg' => 0, 'destinationMask' => $hostMask,
        'quick' => $parsed['quick'] ?? false, 'tag' => $parsed['tag'] ?? '',
        'tagged' => $parsed['tagged'] ?? '', 'label' => $parsed['label'] ?? '',
        'target' => $parsed['translation']['address'] ?? '', 'targetPort' => $parsed['translation']['port'] ?? 0,
    ];
    if ($rdr) {
        check(count($rule->rdrPool) === 1 && $rule->rdrPool[0]->type === 0
            && $rule->rdrPool[0]->mask === $hostMask, "$where RDR host pool");
    } else {
        $expected['rdrPool'] = [];
        $expected += ['direction' => 1, 'state' => 1, 'flags' => $tcpFilter ? 2 : 0, 'flagset' => $tcpFilter ? 18 : 0];
    }
    foreach ($expected as $field => $value) {
        check(($rule->$field ?? null) === $value, "$where $field");
    }
}

// pfctl flattens several stages into each listing and inlines anonymous filter calls.
function compareListing(array $lines, string $group, array &$rules): void
{
    $owned = $group === 'rdrRules' || $group === 'filterRules';
    $path = $owned ? 'external-nat' : '';
    $parents = $next = [];
    foreach ($lines as $i => $line) {
        $where = "$group line " . ($i + 1);
        $line = trim($line);
        if ($line === '}') {
            check((bool)$parents, "$where unexpected close");
            $path = array_pop($parents);
            continue;
        }
        if ($group === 'nat' || $group === 'rdrRules') {
            check(preg_match('/^(?:no )?(nat|rdr|binat)(?:-anchor)? /', $line, $m) === 1, "$where stage");
            $stage = $m[1];
        } else {
            $stage = preg_match('/^(?:no )?scrub(?:-anchor)? /', $line) ? 'scrub' : 'filter';
        }
        $nr = $next[$path][$stage] ?? 0;
        $next[$path][$stage] = $nr + 1;
        $rule = $rules[$path][$stage][$nr] ?? null;
        check($rule !== null && is_string($rule->call ?? null), "$where missing $stage #$nr");
        unset($rules[$path][$stage][$nr]);
        if ($owned) {
            check($rule->call === '' && $stage === ($group === 'rdrRules' ? 'rdr' : 'filter'), "$where stage");
            compareOwned($rule, $line, $stage, $where);
        } elseif (preg_match('/^(?:\w+-)?anchor "([^"]+)"/', $line, $m)) {
            check($rule->call === $m[1], "$where anchor");
            // The kernel flags are checked separately. A trailing '*' alone is ambiguous.
        } elseif (str_starts_with($line, 'anchor ') && str_ends_with($line, '{')) {
            check(preg_match('/^_\d+$/D', $rule->call) === 1, "$where anonymous anchor");
            $parents[] = $path;
            $path = $path === '' ? $rule->call : "$path/$rule->call";
        } else {
            check($rule->call === '', "$where unexpected anchor");
            $action = strtok(str_replace('no ', 'no', $line), ' ');
            check($rule->action === $action, "$where action");
            if (preg_match('/ -> \{ (.+) \} port (\d+) round-robin$/D', $line, $m)) {
                check($rule->roundRobin && $rule->targetPort === (int)$m[2]
                    && array_column($rule->rdrPool, 'address') === explode(', ', $m[1]), "$where pool");
            } elseif (str_starts_with($line, 'rdr ')) {
                check(preg_match('/ -> ([0-9a-fA-F:.]+)(?: port (\d+))?$/D', $line, $m) === 1,
                    "$where unsupported RDR");
                check(($rule->target ?? null) === $m[1] && ($rule->targetPort ?? null) === (int)($m[2] ?? 0),
                    "$where RDR translation");
            }
        }
    }
    check(!$parents, "$group incomplete block");
}

$case = $argv[1];
$mode = in_array($case, ['empty', 'owned', 'child'], true) ? 'full' : 'main';
try {
    $before = RuntimeReader::pf();
    $available = RuntimeReader::nameAvailable();
    $snapshot = probe($mode);
    check(json_encode($snapshot, JSON_THROW_ON_ERROR) === json_encode(probe($mode), JSON_THROW_ON_ERROR),
        'unstable structural reads');
    check($available === RuntimeReader::nameAvailable(), 'unstable anchor name');
    $after = RuntimeReader::pf();
} catch (Throwable) {
    check(false, 'PF read');
}
check($available === !in_array('external-nat', $snapshot->names, true), 'anchor name availability');

$rules = [];
foreach ($snapshot->rules as $i => $rule) {
    check(is_string($rule->path ?? null) && is_string($rule->stage ?? null) && is_int($rule->nr ?? null)
        && !isset($rules[$rule->path][$rule->stage][$rule->nr]), "probe rule #$i index");
    $rules[$rule->path][$rule->stage][$rule->nr] = $rule;
}
// Confirm fields that cannot be inferred just from a listing's line count or spelling.
if ($case === 'paths') {
    $calls = [];
    foreach ($snapshot->rules as $r) {
        if ($r->call !== '' && $r->call[0] !== '_') {
            $calls[] = [$r->path, $r->call, $r->relative, $r->wildcard];
        }
    }
    check($calls === [
        ['', '*', 1, false], ['', '/*', 0, false],
        ['_1', '../peer', 2, false], ['_1', '/peer', 0, false], ['_1', '../*', 2, false],
        ['_1/_2', '..//*', 2, true], ['_1/_2', '*', 1, true],
    ], 'anchor scope');
} elseif ($case === 'features') {
    $r = $rules['']['filter'][1];
    check($r->sourceType === 3 && $r->source === 'testnets' && $r->sourceNeg === 1
        && $r->destinationType === 2 && $r->destination === 'vtnet1'
        && $r->destinationPortOp === 9 && $r->destinationPort === 40000 && $r->destinationPortEnd === 40100
        && $r->rt === 2 && $r->routePool[0]->address === '10.40.0.1'
        && $r->routePool[0]->device === 'vtnet0', 'table, range and route-to');
} elseif ($case === 'pools') {
    $r = $rules['']['binat'][0];
    check($r->source === '2001:db8:2::' && $r->sourceMask === 'ffff:ffff:ffff:ffff::'
        && $r->target === '2001:db8:3::' && $r->rdrPool[0]->mask === $r->sourceMask
        && count($rules['']['rdr'][0]->rdrPool) === 2, 'BINAT prefix and RDR pool');
}
if ($mode === 'full') {
    $main = $rules[''];
    check($main['nat'][1]->target === '192.0.2.20' && $main['nat'][1]->sourceMask === '255.255.255.0'
        && $main['binat'][0]->target === '192.0.2.15', 'NAT and BINAT');
    foreach ([[0, 'IPv4', 'UDP', '192.0.2.10', 40123], [1, 'IPv6', 'TCP', '2001:db8::10', 40443]] as
        [$nr, $family, $protocol, $address, $port]) {
        $r = $main['rdr'][$nr];
        check($r->family === $family && $r->protocol === $protocol && $r->device === 'vtnet1'
            && $r->destination === $address && $r->destinationPortOp === 2
            && $r->destinationPort === $port, "direct RDR #$nr");
    }
    foreach (['rdr', 'filter'] as $stage) {
        $calls = array_slice($main[$stage], -3);
        check(array_column($calls, 'call') === ['ftp-proxy/*', 'external-nat', 'peer']
            && array_column($calls, 'wildcard') === [true, false, false], "$stage tail");
    }
    check($snapshot->children === ($case === 'child' ? ['sub'] : []), 'expected children');
    $owned = $rules['external-nat'] ?? [];
    check(count($owned['rdr'] ?? []) === ($case === 'empty' ? 0 : 2)
        && count($owned['filter'] ?? []) === ($case === 'empty' ? 0 : 3), 'expected owned counts');
    $samples = [$before, $after];
    $sets = PfObservation::sample(static function () use (&$samples) {
        return array_shift($samples);
    });
    check($sets['stable'] ?? false, 'unstable or incomplete snapshot');
    check($sets['hooks'], 'invalid hooks');
    // pfctl recursively lists paths. The probe enumerates immediate child names.
    $children = [];
    foreach ($sets['children'] as $line) {
        check(preg_match('~^external-nat/([^/]+)(/.*)?$~D', trim($line), $m) === 1, 'child path');
        if (!isset($m[2])) {
            $children[] = $m[1];
        }
    }
    sort($children);
    sort($snapshot->children);
    check($children === $snapshot->children, 'child anchors');
    compareListing($sets['rdrRules'], 'rdrRules', $rules);
    compareListing($sets['filterRules'], 'filterRules', $rules);
}
// The native main ruleset may lack external-nat, making scoped pfctl reads fail.
foreach (['nat', 'filter'] as $group) {
    $lines = PfObservation::lines($before[$group]);
    check($lines !== null && $lines === PfObservation::lines($after[$group]), "$group unstable or incomplete");
    compareListing($lines, $group, $rules);
}
foreach ($rules as $stages) {
    foreach ($stages as $rows) {
        check(!$rows, 'extra probe rule');
    }
}
printf("OK %s rules=%d calls=%d children=%d\n", $case, count($snapshot->rules),
    count(array_filter($snapshot->rules, static fn($r) => $r->call !== '')), count($snapshot->children));
