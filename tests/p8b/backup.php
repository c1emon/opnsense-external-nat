<?php
namespace Clemon\ExternalNat;

use SQLite3;

function onlineCopy(string $source, string $directory): array
{
    foreach ([dirname($source) => 0040700, $source => 0100600] as $path => $mode) {
        verify(!is_link($path) && fileowner($path) === 0 && fileperms($path) === $mode);
    }
    $db = new SQLite3($source, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    verify($db->busyTimeout(500) && $db->exec('PRAGMA query_only = ON'));
    // Exclusive directory creation also excludes existing journals and symlinks.
    verify(mkdir($directory, 0700));
    $file = "$directory/state.sqlite";
    $dest = new SQLite3($file, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
    $dest->enableExceptions(true);
    $started = (int)(microtime(true) * 1000000);
    $start = hrtime(true);
    verify($db->backup($dest));
    $elapsed = hrtime(true) - $start;
    verify($db->close() && $dest->close());

    $copy = new SQLite3($file, SQLITE3_OPEN_READONLY);
    $copy->enableExceptions(true);
    $check = hrtime(true);
    verify($copy->querySingle('PRAGMA integrity_check') === 'ok'
        && $copy->querySingle('PRAGMA foreign_key_check') === null
        && $copy->querySingle('PRAGMA user_version') === 11
        && $copy->querySingle('SELECT count(*) FROM gateway WHERE id=1') === 1);
    $checked = hrtime(true) - $check;
    verify($copy->close() && fileperms($file) === 0100600 && filesize($file) > 0);
    return ['started_us' => $started, 'backup_us' => intdiv($elapsed, 1000),
        'check_us' => intdiv($checked, 1000), 'bytes' => filesize($file), 'ok' => true];
}

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(2);
}
umask(0077);
require __DIR__ . '/../support/common.php';
set_error_handler(static function (): never {
    throw new \RuntimeException();
});
try {
    if (__DIR__ === '/work/tests/p8b' && is_file('/.dockerenv') && PHP_OS_FAMILY === 'Linux'
        && getenv('ENAT_DISPOSABLE_LAB') === false && !is_dir('/usr/local/opnsense')) {
        // No guest paths or existing input databases in the offline test.
        classes('/work/net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');
        $store = simulatedStore('/tmp/source');
        $store->initialize();
        $source = '/tmp/source/state.sqlite';
        $before = hash_file('sha256', $source);
        $result = onlineCopy($source, '/tmp/backup');
        rejects(fn() => onlineCopy($source, '/tmp/backup'));
        verify($before === hash_file('sha256', $source) && $result['ok']);
        echo "P8B offline backup and overwrite guard OK\n";
        exit;
    }
    verify(PHP_OS_FAMILY === 'BSD' && getenv('ENAT_DISPOSABLE_LAB') === '1'
        && preg_match('~^/tmp/p8b\.[a-zA-Z0-9]{8}/tests/p8b$~D', __DIR__)
        && trim(shell_exec('hostname')) === 'OPNsense.internal'
        && trim(shell_exec('pkg query %v opnsense')) === '26.7'
        && trim(shell_exec('pkg query %v os-external-nat')) === '0.10.0'
        && trim(shell_exec('uname -m')) === 'amd64');
    foreach ([0, 1, 2] as $i) {
        verify(str_contains(shell_exec("ifconfig vtnet$i"), "ether 52:54:00:00:77:0$i"));
    }
    classes('/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat');
    verify(DeviceCapabilities::full(DeviceCapabilities::build()) && count(VerifiedBuild::COMBINATIONS) === 10);
    $root = dirname(__DIR__, 2);
    verify(fileowner($root) === 0 && fileperms($root) === 0040700);
    $result = onlineCopy('/usr/local/var/external-nat/state.sqlite', "$root/backup");
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
} catch (\Throwable) {
    fwrite(STDERR, "P8B backup failed. Check lab and preserve any partial copy.\n");
    exit(1);
}
