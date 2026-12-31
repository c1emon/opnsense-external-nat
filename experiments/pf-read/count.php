<?php
// Dedicated count runs only. RuntimeReader and bench.php replace their child
// environments, so replay their exact read commands, one target at a time.
if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1' || $argc !== 2
    || !in_array($argv[1], ['A', 'B', 'C', 'D', 'E'], true)) {
    exit(2);
}

function checkCount(bool $ok): void
{
    if (!$ok) {
        fwrite(STDERR, "Incomplete netlink count\n");
        exit(1);
    }
}

$pf = ['/sbin/pfctl'];
$own = [...$pf, '-a', 'external-nat'];
$pass = [[...$pf, '-si'], [...$pf, '-Psn'], [...$pf, '-Psr'], [...$own, '-s', 'Anchors'],
    [...$own, '-Psn'], [...$own, '-Psr']];
$method = $argv[1];
$commands = match ($method) {
    'A' => [...$pass, ...$pass],
    'B', 'C' => [['/tmp/pfread', 'pair', $method === 'B' ? 'opt' : 'parallel']],
    'D', 'E' => [['/tmp/cached', 'pair', $method === 'D' ? 'opt' : 'parallel']],
};
$calls = $messages = 0;
$byCmd = $perProcess = [];
foreach ($commands as $command) {
    $file = tmpfile();
    checkCount(is_resource($file));
    $process = proc_open(['/bin/timeout', '-k', '1', '10', '/usr/bin/env',
        'LD_PRELOAD=' . __DIR__ . '/netcount.so', ...$command],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w'], $file],
        $pipes, null, ['LC_ALL' => 'C', 'ENAT_DISPOSABLE_LAB' => '1']);
    checkCount(is_resource($process));
    $error = stream_get_contents($pipes[2], 1024);
    fclose($pipes[2]);
    checkCount(proc_close($process) === 0 && $error === '' && rewind($file));
    $bytes = stream_get_contents($file, 4194305);
    fclose($file);
    checkCount(is_string($bytes) && strlen($bytes) % 4 === 0
        && str_starts_with($bytes, "B\0\0\0") && str_ends_with($bytes, "E\0\0\0"));
    $start = $calls;
    $initialMessages = $messages;
    for ($i = 4; $i < strlen($bytes) - 4; $i += 4) {
        if ($bytes[$i] === 'S') {
            $calls++;
            continue;
        }
        checkCount($bytes[$i] === 'M' && $calls > $start);
        $family = ord($bytes[$i + 2]) + 256 * ord($bytes[$i + 3]);
        $key = $family . '/' . ord($bytes[$i + 1]);
        $byCmd[$key] = ($byCmd[$key] ?? 0) + 1;
        $messages++;
    }
    checkCount($calls > $start && $messages - $initialMessages >= $calls - $start);
    $perProcess[] = $calls - $start;
}
ksort($byCmd, SORT_NATURAL);
echo json_encode(['method' => $method, 'calls' => $calls, 'messages' => $messages,
    'by_cmd' => $byCmd, 'per_process' => $perProcess], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
