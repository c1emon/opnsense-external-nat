<?php
// One kdump -T stream per PHP CLI request (ktrace -it acn). Never emit paths or argv.
// Default: aggregate Profile::run windows. --whole also counts fixture setup and verification.
if (PHP_SAPI !== 'cli' || !in_array(array_slice($argv, 1), [[], ['--whole']], true)) {
    exit(2);
}

function programGroup(array $argv): string
{
    $name = basename(array_shift($argv));
    return match ($name) {
        'pfctl' => match ($argv) {
            ['-a', 'external-nat', '-nf', '-'] => 'pfctl.preflight',
            ['-a', 'external-nat', '-f', '-'] => 'pfctl.load',
            ['-si'], ['-Psn'], ['-Psr'], ['-s', 'Anchors'],
            ['-a', 'external-nat', '-s', 'Anchors'],
            ['-a', 'external-nat', '-Psn'], ['-a', 'external-nat', '-Psr'] => 'pfctl.read',
            default => 'pfctl.other',
        },
        'external-nat-ifprobe' => match (true) {
            $argv === ['--local'] => 'ifprobe.local',
            count($argv) === 2 && $argv[0] === '--pair' => 'ifprobe.pair',
            default => 'ifprobe.interface',
        },
        'timeout', 'php' => $name,
        default => 'other',
    };
}

function syncGroup(string $path): string
{
    return match (rtrim($path, '/')) {
        '/usr/local/var/external-nat/state.sqlite' => 'database',
        '/usr/local/var/external-nat/state.sqlite-journal' => 'journal',
        '/usr/local/var/external-nat/state.sqlite-wal' => 'wal',
        '/usr/local/var/external-nat' => 'directory',
        '' => 'unknown',
        default => 'other',
    };
}

function countTime(array &$groups, string $key, int $ns): void
{
    if ($ns < 0) {
        throw new RuntimeException('Trace clock moved backwards');
    }
    $groups[$key] ??= ['calls' => 0, 'totalUs' => 0];
    ++$groups[$key]['calls'];
    $groups[$key]['totalUs'] += $ns / 1000;
}

$whole = $argc === 2;
$active = $whole;
$windows = 0;
$main = $pending = null;
$finished = false;
$running = $fds = $programs = $sync = [];
$syncErrors = 0;
while (($line = fgets(STDIN)) !== false) {
    if (!preg_match('/^\s*(\d+)\s+\S+\s+(\d+)\.(\d{6}(?:\d{3})?)\s+(ARGS|CALL|RET|NAMI)\s+(.*)$/', $line, $m)) {
        continue;
    }
    [, $pid, $sec, $frac, $type, $data] = $m;
    $now = $sec * 1000000000 + (int)str_pad($frac, 9, '0');
    if ($type === 'ARGS') {
        if (!preg_match_all('/"([^"]*)"/', $data, $matches)) {
            throw new RuntimeException('Unsupported ARGS record');
        }
        $group = programGroup($matches[1]);
        if ($group === 'php') {
            $main ??= $pid;
        }
        // exec replaces the current image. Only count images observed through _exit.
        if ($active) {
            $running[$pid] = [$group, $now];
        }
    } elseif ($type === 'CALL' && str_starts_with($data, '_exit(')) {
        if ($pid === $main) {
            $finished = true;
        }
        if (isset($running[$pid])) {
            [$group, $start] = $running[$pid];
            countTime($programs, $group, $now - $start);
            unset($running[$pid]);
        }
    } elseif ($pid === $main) {
        // The fixture is a single-threaded PHP process. Never carry a NAMEI to the next syscall.
        if ($type === 'CALL') {
            if ($pending !== null) {
                throw new RuntimeException('Missing syscall return');
            }
            if (preg_match('/^(openat|open|close|dup2?|fsync|fdatasync)\(([^,)]*)/', $data, $call)) {
                $pending = [$call[1], intval($call[2], 0), $now, 'unknown'];
            }
        } elseif ($type === 'NAMI') {
            $path = trim($data, '" ');
            if (!$whole && preg_match('~(?:^|/)p8a1\.(begin|end)$~D', $path, $marker)) {
                $begin = $marker[1] === 'begin';
                if ($active === $begin || $running) {
                    throw new RuntimeException('Unbalanced measurement window');
                }
                $active = $begin;
                $windows += (int)$begin;
            }
            if ($pending !== null) {
                $pending[3] = syncGroup($path);
            }
        } elseif ($type === 'RET' && $pending !== null) {
            [$op, $fd, $start, $path] = $pending;
            $pending = null;
            if (!preg_match('/^(\w+)\s+(-?\d+)/', $data, $ret) || $ret[1] !== $op) {
                throw new RuntimeException('Unpaired syscall');
            }
            $result = (int)$ret[2];
            if ($op === 'fsync' || $op === 'fdatasync') {
                if ($active) {
                    countTime($sync, $fds[$fd] ?? 'unknown', $now - $start);
                    $syncErrors += (int)($result !== 0);
                }
            } elseif ($result >= 0) {
                if ($op === 'close') {
                    unset($fds[$fd]);
                } else {
                    $fds[$result] = str_starts_with($op, 'dup') ? ($fds[$fd] ?? 'unknown') : $path;
                }
            }
        }
    }
}
if (!$finished || $running || $pending !== null || (!$whole && (!$windows || $active))) {
    throw new RuntimeException('Missing PHP, missing markers or incomplete trace');
}
echo json_encode(['windows' => $windows, 'programs' => (object)$programs, 'sync' => (object)$sync,
    'syncErrors' => $syncErrors], JSON_THROW_ON_ERROR), "\n";
