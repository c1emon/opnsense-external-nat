<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** PF device I/O under the operation lock. */
final class StaticAnchor
{
    use StaticAnchorRules;

    public static function read(array $records, bool $cleanup = false): array
    {
        $sets = PfObservation::sample(RuntimeReader::pf(...));
        if ($sets && $sets['stable'] && !$sets['hooks'] && !$cleanup) {
            throw new PfUnavailable('Unverified hooks');
        }
        if (!$sets || (!$sets['hooks'] && !$cleanup)) {
            throw new RuntimeException('Unverified hooks');
        }
        // Compare the child rules independently for shrink-only operations.
        // A missing parent never proves absence and never qualifies an opening.
        $hooks = $sets['hooks'];
        if (!$hooks) {
            syslog(LOG_ERR, 'External NAT call points unavailable. Verify registration and coordinate firewall reload.');
            $sets['hooks'] = true;
        }
        $pf = self::reconcile($records, $sets);
        $pf['removable'] = $hooks && $pf['removable'];
        // Management verification uses the shrink-safe read. Count calls in that
        // same verified snapshot without exposing names or reading other anchors.
        if ($cleanup && $hooks) {
            $pf['independentCalls'] = [
                'rdr' => count(array_filter($sets['nat'], static fn($line) => PfObservation::independentCall($line) === 'rdr-anchor')),
                'filter' => count(array_filter($sets['filter'], static fn($line) => PfObservation::independentCall($line) === 'anchor')),
            ];
        }
        return $pf + [
            'hooks' => $hooks,
            'detached' => !$hooks && PfObservation::bothHooksAbsent($sets),
            'nat' => array_diff($sets['nat'], ['rdr-anchor "external-nat" all']),
        ];
    }

    public static function load(array $records, $lock, ?bool &$executed = null, ?callable $stop = null, $filterLock = null): void
    {
        $executed = false;
        $filterLock ??= FilterLock::acquire();
        $input = tmpfile();
        $text = self::render($records);
        if (!$input || fwrite($input, $text) !== strlen($text)) {
            throw new RuntimeException('Cannot prepare anchor');
        }
        foreach (['-nf', '-f'] as $mode) {
            if (!rewind($input)) {
                throw new RuntimeException('Cannot rewind anchor');
            }
            if ($mode === '-f' && $stop && $stop()) {
                throw new RuntimeException('Disable pending');
            }
            // Both locks must survive PHP until the last possible pfctl write.
            $descriptors = [0 => $input, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => $lock];
            $descriptors[4] = $filterLock;
            $proc = proc_open(
                ['/sbin/pfctl', '-a', 'external-nat', $mode, '-'],
                $descriptors,
                $pipes, null, ['LC_ALL' => 'C']
            );
            $executed = $mode === '-f' && is_resource($proc);
            if (!$proc || proc_close($proc) !== 0) {
                throw new RuntimeException('Cannot load anchor');
            }
        }
    }
}
