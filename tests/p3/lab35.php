<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
[$store, $service] = guest();
$mode = $argv[1] ?? '';
$op = example('create-delete')[1]->request->body->upsert[0];

// Pause only in this test's worker. The actual PF process has exited successfully.
function proc_open($command, $spec, &$pipes, $cwd, $env)
{
    global $load, $mode;
    $p = \proc_open($command, $spec, $pipes, $cwd, $env);
    if ($mode === 'loaded' && $command === ['/sbin/pfctl', '-a', 'external-nat', '-f', '-']) {
        $load = $p;
    }
    return $p;
}

function proc_close($proc)
{
    global $load;
    $isLoad = $proc === $load;
    $code = \proc_close($proc);
    if ($isLoad && $code === 0) {
        pauseWorker();
    }
    return $code;
}

function pauseWorker(): void
{
    echo "paused\n";
    fflush(STDOUT);
    sleep(45);
    exit(3);
}

function fileperms($path)
{
    global $mode;
    if (in_array($mode, ['guarded', 'released'], true) && str_ends_with($path, '/state.sqlite')) {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $format = $db->querySingle('PRAGMA user_version');
        $line = $db->querySingle("SELECT d.payload AS declaration, a.payload AS attempt
            FROM declarations d JOIN attempts a USING(mapping_id, mapping_version) WHERE d.mapping_id='m-a'", true);
        $db->close();
        if ($line && json_decode($line['attempt'])->result === 'Succeeded'
            && json_decode($line[$format === 10 ? 'attempt' : 'declaration'])->confirming === ($mode === 'guarded')) {
            pauseWorker();
        }
    }
    return \fileperms($path);
}

if ($mode) {
    applyBatch($store, $service, [$op]);
    exit(4);
}
configure($store, $service, ['rules' => [rule()], 'maxMappings' => 1, 'maxEndpoints' => 1]);
foreach (['loaded', 'guarded', 'released'] as $point) {
    $child = \proc_open([PHP_BINARY, __FILE__, $point], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    stream_set_timeout($pipes[1], 40);
    verify(fgets($pipes[1]) === "paused\n");
    $before = $store->mappings()['records'];
    verify(StaticAnchor::read($before)['live'] === $before);
    verify(proc_terminate($child, 9));
    fclose($pipes[1]);
    \proc_close($child);
    $service->execute('inspect', (object)[]);
    $row = $store->mappings()['records']['@m-a'];
    $old = $before['@m-a'];
    verify($old['endpointVersion'] === $row['endpointVersion'] && $old['appliedAt'] === $row['appliedAt']);
    if ($point === 'loaded') {
        verify($row['result'] === 'Failed' && $row['retry']['failures'] === 1);
    } elseif ($point === 'guarded') {
        verify($row['phase'] === 'Stopped' && $row['result'] === 'Succeeded');
    } else {
        verify($row === $old && $row['phase'] === 'Active' && $row['result'] === 'Succeeded');
    }
    verify(PfObservation::emptyAnchor(RuntimeReader::pf(...)) === ($point !== 'released'));
    applyBatch($store, $service, [], ['m-a']);
    echo "Interrupted at $point, recovery verified\n";
}
clearLab($store, $service);
