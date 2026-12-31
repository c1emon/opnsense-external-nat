<?php
// Fixed fixture and read benchmark for the isolated two-NIC Nano guest only.
// The fixture action prints PF source. No action in this file installs rules.
use Clemon\ExternalNat\PfObservation;
use Clemon\ExternalNat\RuntimeReader;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1' || $argc !== 3
    || !in_array($argv[1], ['fixture', 'smoke', 'measure', 'opt-smoke', 'opt-measure'], true)
    || !in_array($argv[2], ['0', '10', '100', '500'], true)) {
    exit(2);
}
require __DIR__ . '/lib/autoload.php';

function ensure(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function fixture(int $count, bool $print): array
{
    $expected = ['rdr' => [], 'filter' => []];
    $filters = [];
    for ($i = 0; $i < $count; ++$i) {
        $port = 45000 + $i;
        $target = 8000 + $i;
        $tag = sprintf('enat_%016x', $i + 1);
        $expected['rdr'][] = ['192.0.2.20', $port, '10.40.0.3', $target, $tag];
        $expected['filter'][] = ['10.40.0.3', $target, $tag, $tag, true];
        if ($print) {
            echo "rdr on vtnet1 inet proto tcp from any to 192.0.2.20 port $port tag $tag -> 10.40.0.3 port $target\n";
            $filters[] = "pass in quick on vtnet1 inet proto tcp from any to 10.40.0.3 port $target"
                . " flags S/SA keep state label \"$tag\" tagged $tag\n";
        }
    }
    if ($print) {
        echo implode('', $filters);
    }
    return $expected;
}

function cpu(int $who): int
{
    $r = getrusage($who);
    ensure(isset($r['ru_utime.tv_usec'], $r['ru_stime.tv_usec']), 'rusage');
    return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000000
        + $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
}

function capture(array $args, int $timeout): string
{
    $p = proc_open(['/bin/timeout', '-k', '1', (string)$timeout, ...$args],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes,
        null, ['LC_ALL' => 'C', 'ENAT_DISPOSABLE_LAB' => '1']);
    ensure(is_resource($p), 'spawn');
    $raw = stream_get_contents($pipes[1], 8388609);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2], 1024);
    fclose($pipes[2]);
    ensure(proc_close($p) === 0 && $err === '' && $raw !== false
        && strlen($raw) <= 8388608 && str_ends_with($raw, "\n"), 'probe failed');
    return $raw;
}

function textRows(array $sets): array
{
    $rows = ['rdr' => [], 'filter' => []];
    foreach ($sets['rdrRules'] as $line) {
        $r = PfObservation::parse($line, 'Rdr');
        ensure($r !== null, 'parse rdr');
        $rows['rdr'][] = [$r['destination'], $r['destinationPort'],
            $r['translation']['address'], $r['translation']['port'], $r['tag']];
    }
    foreach ($sets['filterRules'] as $line) {
        $r = PfObservation::parse($line, 'Filter');
        ensure($r !== null, 'parse filter');
        $rows['filter'][] = [$r['destination'], $r['destinationPort'], $r['label'], $r['tagged'], $r['quick']];
    }
    return $rows;
}

// Check only the known benchmark fixture, not a production hook or ownership policy.
function structured(array $parts, bool $compact): array
{
    $a = json_decode($parts[0], true, 16, JSON_THROW_ON_ERROR);
    $b = json_decode($parts[1], true, 16, JSON_THROW_ON_ERROR);
    ensure($a === $b && $a['enabled'] === true && $a['children'] === []
        && in_array('external-nat', $a['names'], true), 'unstable JSON');
    if ($compact) {
        $columns = $a['columns'] ?? [];
        ensure(array_is_list($columns) && $columns !== [], 'missing columns');
        foreach ($columns as $name) {
            ensure(is_string($name) && $name !== '', 'invalid column');
        }
        ensure(count(array_unique($columns)) === count($columns), 'duplicate columns');
    }
    $sets = ['rdr' => [], 'filter' => []];
    $hooks = [];
    foreach ($a['rules'] as $r) {
        if ($compact) {
            ensure(array_is_list($r) && count($r) === count($columns), 'invalid compact rule');
            $r = array_combine($columns, $r);
        }
        if ($r['path'] === 'external-nat') {
            ensure(isset($sets[$r['stage']]) && $r['nr'] === count($sets[$r['stage']])
                && $r['call'] === '', 'unexpected owned rule');
            $sets[$r['stage']][] = $r;
        } elseif ($r['path'] === '' && $r['call'] === 'external-nat') {
            $hooks[] = $r['stage'];
        }
    }
    ensure($hooks === ['rdr', 'filter'], 'unexpected hooks');
    return $sets;
}

function nativeRows(array $sets): array
{
    $rows = ['rdr' => [], 'filter' => []];
    foreach ($sets['rdr'] as $r) {
        $rows['rdr'][] = [$r['destination'], $r['destinationPort'], $r['target'], $r['targetPort'], $r['tag']];
    }
    foreach ($sets['filter'] as $r) {
        $rows['filter'][] = [$r['destination'], $r['destinationPort'], $r['label'], $r['tagged'], $r['quick']];
    }
    return $rows;
}

function measure(string $method, array $expected): array
{
    $php = cpu(0);
    $child = cpu(1);
    $start = hrtime(true);
    if ($method === 'A') {
        $bytes = 0;
        $sets = PfObservation::sample(static function () use (&$bytes) {
            $part = RuntimeReader::pf();
            foreach ($part as $value) {
                ensure(is_string($value), 'incomplete text');
                $bytes += strlen($value);
            }
            return $part;
        });
        ensure($sets['stable'] && $sets['hooks'] && !$sets['children'], 'unstable text');
    } else {
        $args = match ($method) {
            'B' => ['/tmp/pfread', 'full'],
            'C' => ['/tmp/pfread', 'pair'],
            'D' => ['/tmp/pfread', 'pair', 'select'],
            'E' => ['/tmp/pfread', 'full', 'opt'],
            'F' => ['/tmp/pfread', 'pair', 'opt'],
        };
        $pair = $args[1] === 'pair';
        $parts = $pair ? [capture($args, 4)] : [capture($args, 2), capture($args, 2)];
        $bytes = strlen($parts[0]) + strlen($parts[1] ?? '');
        if ($pair) {
            $parts = explode("\n", $parts[0], 2);
        }
        $sets = structured($parts, $method === 'E' || $method === 'F');
        unset($parts);
    }
    $ready = hrtime(true);
    $rows = $method === 'A' ? textRows($sets) : nativeRows($sets);
    $end = hrtime(true);
    $child = cpu(1) - $child;
    $php = cpu(0) - $php;
    ensure($rows === $expected, 'mapping mismatch');
    return [$ready - $start, $end - $start, $php, $child, $bytes];
}

$count = (int)$argv[2];
$expected = fixture($count, $argv[1] === 'fixture');
if ($argv[1] === 'fixture') {
    exit;
}
// Confirm RUSAGE_CHILDREN includes work below the same timeout wrapper.
$before = cpu(1);
capture([PHP_BINARY, '-n', '-r', '$t=hrtime(true); while (hrtime(true)-$t<100000000) {} echo "ok\n";'], 2);
ensure(cpu(1) - $before > 30000, 'child CPU unavailable');
// Six-arm Williams design: each position and each ordered adjacent pair occurs once per cycle.
$orders = str_starts_with($argv[1], 'opt-')
    ? ['ABFCED', 'BCADFE', 'CDBEAF', 'DECFBA', 'EFDACB', 'FAEBDC']
    : ['ABC', 'BCA', 'CAB', 'ACB', 'CBA', 'BAC'];
$rounds = in_array($argv[1], ['smoke', 'opt-smoke'], true) ? 1 : 60;
for ($round = $rounds === 1 ? 0 : -6; $round < $rounds; $round++) {
    foreach (str_split($orders[($round + 6) % 6]) as $method) {
        try {
            $timing = measure($method, $expected);
        } catch (Throwable $e) {
            fwrite(STDERR, "FAIL $count $round $method " . $e->getMessage() . "\n");
            exit(1);
        }
        if ($round >= 0) {
            echo implode(',', [$count, $round + 1, $method, ...$timing]), "\n";
        }
    }
}
