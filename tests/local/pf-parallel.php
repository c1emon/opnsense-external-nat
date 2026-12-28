<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

// Keep real pipes and exit statuses. No command supplied by the reader is executed.
function proc_open($command, $descriptors, &$pipes, $cwd, $env)
{
    global $dir, $mode, $round, $calls;
    verify(array_slice($command, 0, 5) === ['/bin/timeout', '-k', '1', '2', '/sbin/pfctl']);
    verify($cwd === null && $env === ['LC_ALL' => 'C']);
    $key = match (array_slice($command, 5)) {
        ['-si'] => 'status',
        ['-Psn'] => 'nat',
        ['-Psr'] => 'filter',
        ['-a', 'external-nat', '-s', 'Anchors'] => 'children',
        ['-a', 'external-nat', '-Psn'] => 'rdrRules',
        ['-a', 'external-nat', '-Psr'] => 'filterRules',
    };
    if ($key === 'status') {
        if ($mode === 'stable' && $round) {
            verify(count(glob("$dir/$round.done.*")) === 5);
        }
        ++$round;
    } else {
        verify(is_file("$dir/$round.enabled"));
    }
    $calls[] = $key;
    if ($mode === 'partial' && $key === 'children') {
        return false;
    }
    $script = <<<'PHP'
    [, $mode, $round, $key] = $argv;
    if ($key === 'status') {
        if ($mode === 'disabled') {
            exit("Status: Disabled\n");
        }
        if ($mode === 'warning') {
            fwrite(STDERR, '!');
        }
        touch("$round.enabled");
        exit("Status: Enabled for test\n");
    }
    if ($mode === 'stable') {
        // The deadline only bounds a broken implementation. All five must coexist.
        touch("$round.ready.$key");
        $deadline = hrtime(true) + 3000000000;
        while (count(glob("$round.ready.*")) < 5) {
            if (hrtime(true) >= $deadline) {
                exit(1);
            }
            usleep(1000);
        }
        touch("$round.done.$key");
    }
    if ($mode === 'errors') {
        if ($key === 'nat') {
            echo "partial\n";
            exit(1);
        }
        if ($key === 'filter') {
            fwrite(STDERR, str_repeat('!', 131072));
        }
        if ($key === 'rdrRules') {
            exit(str_repeat('x', 1048576) . "\n");
        }
        if ($key === 'filterRules') {
            exit(str_repeat('y', 1048575) . "\n");
        }
    }
    echo $key === 'children' ? '' : "$key\n";
    PHP;
    return \proc_open([PHP_BINARY, '-n', '-r', $script, $mode, (string)$round, $key], $descriptors, $pipes, $dir, $env);
}

$dir = sys_get_temp_dir() . '/pf-parallel-' . bin2hex(random_bytes(8));
verify(mkdir($dir, 0700));
try {
    $round = 0;
    $calls = [];
    $mode = 'stable';
    $sets = PfObservation::sample(RuntimeReader::pf(...));
    verify($round === 2 && count($calls) === 12 && $sets['stable'] && $sets['children'] === []);
    foreach (['nat', 'filter', 'rdrRules', 'filterRules'] as $key) {
        verify($sets[$key] === [$key]);
    }

    $mode = 'errors';
    verify(RuntimeReader::pf() === ['nat' => null, 'filter' => null, 'children' => '',
        'rdrRules' => null, 'filterRules' => str_repeat('y', 1048575) . "\n"]);

    $mode = 'partial';
    $sets = PfObservation::sample(RuntimeReader::pf(...));
    verify($sets && !$sets['stable'] && !$sets['hooks'] && $sets['nat'] === ['nat']
        && $sets['filterRules'] === ['filterRules']);

    $mode = 'warning';
    $calls = [];
    verify(PfObservation::sample(RuntimeReader::pf(...)) === null && $calls === ['status']);

    $mode = 'disabled';
    $calls = [];
    try {
        PfObservation::sample(RuntimeReader::pf(...));
        verify(false, 'Expected PF disabled');
    } catch (PfUnavailable $error) {
        verify($calls === ['status']);
    }
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
