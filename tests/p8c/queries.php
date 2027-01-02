<?php
// Installed paths in the disposable P8C container only. No product files or PF are available.
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || !is_file('/.dockerenv') || __DIR__ !== '/work') {
    exit(2);
}
umask(0077);
function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Unexpected console result at line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

function query(string $action, string $expected, bool $partial = false, bool $inject = false): void
{
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1',
        '-d', 'auto_prepend_file=' . ($inject ? '/work/query-fault.php' : 'none'),
        '/usr/local/opnsense/scripts/external-nat/admin.php', $action], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w'],
    ], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $log = stream_get_contents($pipes[3]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    fclose($pipes[3]);
    check(proc_close($proc) === 1 && str_contains($err, $expected));
    check(!preg_match('~[/]|Stack trace|SQL|Warning|Deprecated|private-fixture~', $err . $out));
    if ($inject) {
        $warning = $action === 'mappings' ? "External NAT worker runtime warning\n" : '';
        check($log === $warning . "External NAT CLI $action unconfirmed (EvidenceIncomplete)\n");
    }
    if ($partial) {
        $status = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
        check($status['revision'] === '0' && $status['compatibility'] === null);
    } else {
        check($out === '');
    }
}

function worker(string $scenario, int $expected): string
{
    $proc = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=/work/query-fault.php',
        '/usr/local/opnsense/scripts/external-nat/inspect.php', 'tick'], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w'],
        4 => ['pipe', 'w'],
    ], $pipes, null, ['PROMPT_FAULT' => $scenario]);
    check(stream_get_contents($pipes[1]) === '' && stream_get_contents($pipes[2]) === '');
    $log = stream_get_contents($pipes[3]);
    check(stream_get_contents($pipes[4]) === '12');
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    check(proc_close($proc) === $expected);
    clearstatcache();
    check(file_exists('/var/run/external-nat.pending') === ($expected !== 0));
    $stamp = file_get_contents('/var/run/external-nat.worker');
    check($expected === 0 ? ctype_digit($stamp) : $stamp === '');
    return $log;
}

$path = '/var/run/external-nat.lock';
$state = fopen($path, 'r+e');
$filter = fopen('/tmp/rules.debug', 'x+e');
check(flock($state, LOCK_EX | LOCK_NB));
query('status', 'Another operation is in progress');
query('mappings', 'Another operation is in progress');
// A real worker subprocess must fail closed after both rounds and retain the prompt.
$log = worker('busy', 1);
check(preg_match('/^External NAT inspection deferred \(StateBusy\)\. round=1 stage=storage reason=StateBusy lockSleeps=[1-9]\d*'
    . ' \| round=2 stage=storage reason=StateBusy lockSleeps=[1-9]\d*\n$/D', $log) === 1);
check(flock($filter, LOCK_EX | LOCK_NB));
fclose($state);
query('mappings', 'Firewall operation in progress');
query('status', 'Product metadata unavailable', true);
fclose($filter);
check(worker('coalesce', 1) === "External NAT inspection unconfirmed (EvidenceIncomplete). "
    . "round=2 stage=prompt reason=EvidenceIncomplete lockSleeps=0\n");
check(worker('recover', 0) === '');
query('status', 'Check device logs', inject: true);
query('mappings', 'Check device logs', inject: true);

$db = new SQLite3('/usr/local/var/external-nat/state.sqlite', SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->exec('BEGIN EXCLUSIVE');
query('status', 'database is busy');
check(touch('/var/run/external-nat.pending'));
check(worker('sqlite', 1) === "External NAT inspection unconfirmed (StorageBusy). "
    . "round=1 stage=storage reason=StorageBusy lockSleeps=0 | round=2 stage=storage reason=StorageBusy lockSleeps=0\n");
$db->exec('ROLLBACK');
$db->close();
check(rename($path, "$path.saved") && mkdir($path));
query('status', 'storage unavailable');
check(rmdir($path) && rename("$path.saved", $path));
check(file_put_contents($path, '{') === 1);
query('status', 'Invalid External NAT state');
check(file_put_contents($path, '') === 0);
query('status', 'Product metadata unavailable', true);
echo "P8C query diagnostics passed\n";
