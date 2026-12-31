<?php
// Outside the timer. Compare the complete projections and account for every omitted query.
if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
    || $argc !== 2 || !in_array($argv[1], ['main', 'full', 'translations'], true)) {
    exit(2);
}

function readProbe(string $mode, string ...$flags): array
{
    $p = proc_open(['/bin/timeout', '-k', '1', '5', '/tmp/pfread', $mode, ...$flags],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        throw new RuntimeException('spawn');
    }
    $raw = stream_get_contents($pipes[1], 8388609);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2], 1024);
    fclose($pipes[2]);
    if (proc_close($p) !== 0 || $err !== '' || !$raw || strlen($raw) > 8388608) {
        throw new RuntimeException('probe failed');
    }
    return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
}

$mode = $argv[1] === 'full' ? 'full' : 'main';
$base = readProbe($mode);
$selected = readProbe($mode, 'select');
$compact = readProbe($mode, 'opt');
if ($base !== readProbe($mode)) {
    throw new RuntimeException('unstable full reads');
}
$columns = $compact['columns'];
unset($compact['columns']);
foreach ($compact['rules'] as $i => $row) {
    if (!array_is_list($row) || $columns !== array_keys($base['rules'][$i])) {
        throw new RuntimeException('column mismatch');
    }
    $compact['rules'][$i] = array_combine($columns, $row);
}
if ($compact !== $selected) {
    throw new RuntimeException('compact output changed a field');
}

$skipped = 0;
foreach ($base['rules'] as $i => $rule) {
    foreach (['routePool', 'natPool'] as $key) {
        if ($selected['rules'][$i][$key] !== null) {
            continue;
        }
        $classic = in_array($rule['action'], ['nat', 'rdr', 'binat'], true)
            && $rule['stage'] === $rule['action'];
        if ($rule[$key] !== [] || ($key === 'routePool' ? $rule['rt'] !== 0 : !$classic)) {
            throw new RuntimeException("unexpected omission $i $key");
        }
        $selected['rules'][$i][$key] = [];
        $skipped++;
    }
}
if ($base !== $selected) {
    throw new RuntimeException('selected output changed a field');
}
if ($argv[1] === 'translations' && (count($base['rules']) !== 3
    || ($base['rules'][1]['natPool'][0]['address'] ?? null) !== '192.0.2.29'
    || ($base['rules'][2]['rdrPool'][0]['address'] ?? null) !== '10.40.0.8')) {
    throw new RuntimeException('missing filter translation');
}
printf("OK %s rules=%d skipped=%d/%d\n", $argv[1], count($base['rules']), $skipped, 3 * count($base['rules']));
