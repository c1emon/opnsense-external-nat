<?php

namespace Clemon\ExternalNat;

/** Single static or direct candidate. Comparison never establishes ownership on its own. */
final class PfObservation
{
    private const RDR = 'rdr-anchor "external-nat" all';
    private const FILTER = 'anchor "external-nat" all';

    public static function sample(callable $read): ?array
    {
        try {
            $first = $read();
            $last = $read();
        } catch (PfUnavailable $error) {
            throw $error;
        } catch (\Throwable $error) {
            return null;
        }
        if (!is_array($first) || !is_array($last)) {
            return null;
        }
        $sets = ['stable' => true];
        foreach (['nat', 'filter', 'children', 'rdrRules', 'filterRules'] as $key) {
            $a = self::lines($first[$key] ?? null);
            $b = self::lines($last[$key] ?? null);
            if ($a === null || $b === null || $a !== $b) {
                // Only shared positive observations survive an unstable read. No absence proof.
                $sets['stable'] = false;
                $remaining = array_count_values($a ?? []);
                $sets[$key] = [];
                foreach ($b ?? [] as $line) {
                    if (($remaining[$line] ?? 0) > 0) {
                        $sets[$key][] = $line;
                        --$remaining[$line];
                    }
                }
            } else {
                $sets[$key] = $b;
            }
        }
        $sets['hooks'] = $sets['stable'] && self::validCalls($sets['nat'], self::RDR)
            && self::validCalls($sets['filter'], self::FILTER);
        return $sets;
    }

    public static function lines(mixed $text): ?array
    {
        if (!is_string($text) || ($text !== '' && !str_ends_with($text, "\n"))) {
            return null;
        }
        return $text === '' ? [] : explode("\n", substr($text, 0, -1));
    }

    /** Reject partial registrations, misplaced references and ambiguous main-rule output. */
    public static function bothHooksAbsent(array $sets): bool
    {
        return $sets['stable'] && self::validCalls($sets['nat'], self::RDR, absent: true)
            && self::validCalls($sets['filter'], self::FILTER, absent: true);
    }

    /** Explicit empty-anchor check for the console. */
    public static function emptyAnchor(callable $read): bool
    {
        $sets = self::sample($read);
        return $sets !== null && $sets['hooks'] && !$sets['children'] && !$sets['rdrRules'] && !$sets['filterRules'];
    }

    public static function inspect(
        callable $read,
        string $device,
        string $address,
        int $port,
        string $target,
        int $targetPort,
        string $tag,
        string $protocol = 'TCP',
        bool $direct = false
    ): array {
        $sets = self::sample($read);
        if ($sets === null) {
            return self::report('Unknown', [], false, false, 'Unknown');
        }
        return self::compare($sets, $device, $address, $port, $target, $targetPort, $tag, $protocol, $direct);
    }

    public static function compare(
        array $sets,
        string $device,
        string $address,
        int $port,
        string $target,
        int $targetPort,
        string $tag,
        string $protocol,
        bool $direct = false
    ): array {
        $family = IpAddress::family($address);
        if ($family === null || IpAddress::family($target) !== $family) {
            return self::report('Unknown', [], false, false, 'Unknown');
        }
        $address = IpAddress::canonical($address);
        $target = IpAddress::canonical($target);
        if ($direct && ($family !== 'IPv6' || IpAddress::category($target) !== 'GlobalUnicast'
            || $address !== $target || $port !== $targetPort || !preg_match('/^enat_fw_[a-f0-9]{16}$/D', $tag))) {
            return self::report('Unknown', [], false, false, 'Unknown');
        }
        $hooks = $sets['hooks'];
        $nat = $hooks ? array_diff($sets['nat'], [self::RDR]) : $sets['nat'];
        $conflict = DnatConflict::inspect($nat, $device, $address, $port, $protocol, $direct);
        if (!$hooks && $conflict !== 'AdminConflict') {
            $conflict = 'Unknown';
        }
        $complete = $hooks && !$sets['children'];
        $owned = $complete;
        $different = false;
        $rules = [];
        foreach (['rdrRules' => 'Rdr', 'filterRules' => 'Filter'] as $key => $kind) {
            if (count($sets[$key]) > 1) {
                $owned = false;
                $different = true;
            }
            foreach ($sets[$key] as $line) {
                $rule = self::parse($line, $kind);
                if ($rule === null) {
                    $complete = $owned = false;
                    continue;
                }
                $rules[] = $rule;
                $rdr = $kind === 'Rdr';
                if ($rdr ? ($direct || $rule['tag'] !== $tag)
                    : ($rule['tagged'] !== ($direct ? null : $tag) || $rule['label'] !== $tag)) {
                    $owned = false;
                }
                if (
                    $rule['device'] !== $device || $rule['family'] !== $family
                    || $rule['protocol'] !== $protocol || $rule['source'] !== 'any'
                    || $rule['destination'] !== ($rdr ? $address : $target)
                    || $rule['destinationPort'] !== ($rdr ? $port : $targetPort)
                    || ($rdr && $rule['translation'] !== ['address' => $target, 'port' => $targetPort])
                    || (!$rdr && (!$rule['quick'] || $rule['action'] !== 'Pass'))
                ) {
                    $different = true;
                }
            }
        }
        $result = match (true) {
            !$complete => 'Unknown',
            !$owned || $different => 'Different',
            count($rules) !== ($direct ? 1 : 2) => 'Missing',
            default => 'Match',
        };
        return self::report($result, $rules, $complete, $owned, $conflict, $hooks);
    }

    /** Only canonical, unconditional, top-level calls into a separate namespace. */
    public static function independentCall(string $line): ?string
    {
        if (!preg_match('~^((?:nat-|rdr-|binat-)?anchor) "([A-Za-z0-9][A-Za-z0-9_.-]*)(?:/\*)?" all$~D', $line, $m)
            || $m[2] === 'external-nat') {
            return null;
        }
        return $m[1];
    }

    private static function unsafeReference(string $line): bool
    {
        // Inspect visible nested calls too. A root wildcard can include our reserved name.
        return trim($line) === ''
            || preg_match('~^\h*(?:no\h+)?(?:\w+-)?anchor\h+"?(?:/|\.\.?/)*(?:external-nat|\*)(?:/|"|\h|$)~', $line) !== 0;
    }

    /** Verify a unique tail hook or prove absence using the same inline scope. */
    private static function validCalls(array $lines, string $hook, bool $absent = false): bool
    {
        $found = false;
        $binat = false;
        $depth = 0;
        $kind = $hook === self::RDR ? 'rdr-anchor' : 'anchor';
        foreach ($lines as $line) {
            if (!$absent && !$found && $depth === 0 && $line === $hook) {
                $found = true;
                continue;
            }
            // Non-verbose pfctl -Psr indents anonymous filter blocks by two
            // spaces per level. Only a bare "*" inside one selects local children.
            if ($hook === self::FILTER && !$found) {
                $indent = strspn($line, ' ');
                $rule = substr($line, $indent);
                if ($rule === '}') {
                    if (!$depth || $indent !== 2 * ($depth - 1)) {
                        return false;
                    }
                    --$depth;
                    continue;
                }
                if ($indent !== 2 * $depth) {
                    return false;
                }
                if (preg_match('/^anchor (?!")\S.* \{$/D', $rule)) {
                    ++$depth;
                } elseif ($depth > 0 && $rule === 'anchor "*" all') {
                    continue;
                }
            }
            if (self::unsafeReference($line)
                || ($absent && str_contains($line, 'external-nat') && self::independentCall($line) === null)) {
                return false;
            }
            if ($absent) {
                continue;
            }
            // pfctl -Psn lists BINAT after the whole RDR stage.
            if ($hook === self::RDR && preg_match('/^(?:no )?binat(?:-anchor)? /', $line)) {
                if (!$found) {
                    return false;
                }
                $binat = true;
                continue;
            }
            if ($found && ($binat || self::independentCall($line) !== $kind)) {
                return false;
            }
        }
        return $depth === 0 && ($absent || $found);
    }

    private static function report(
        string $result,
        array $rules,
        bool $complete,
        bool $owned,
        string $conflict,
        bool $hooks = false
    ): array {
        return [
            'runtime' => ['result' => $result, 'checkedAt' => gmdate('c'), 'rules' => $rules],
            'coverage' => ['runtime' => $complete, 'conflicts' => $hooks && $conflict !== 'Unknown'],
            'conflict' => $conflict,
            'anchorRisk' => !$owned,
            // A partial pair also requires reconciliation. No positive authorization here.
            'blocked' => !$owned || $conflict !== 'Clear' || $result === 'Different'
                || ($result === 'Missing' && $rules !== []),
            'reasons' => array_values(array_filter([
                !$complete || !$owned || $conflict === 'Unknown' ? 'EvidenceIncomplete' : null,
                $conflict === 'AdminConflict' ? 'AdminConflict' : null,
            ])),
        ];
    }

    public static function ordinaryMissing(array $report): bool
    {
        $rules = $report['runtime']['rules'];
        // PfObservation reports Missing only after exact comparison and ownership checks.
        return $report['runtime']['result'] === 'Missing' && ($report['anchorRisk'] ?? true) === false
            && (!$rules || (count($rules) === 1 && $rules[0]['kind'] === 'Rdr'));
    }

    public static function parse(string $line, string $kind): ?array
    {
        $rdr = $kind === 'Rdr';
        $common = ' on (?<device>[\w.-]+) (?<family>inet6?) proto (?<protocol>tcp|udp)'
            . ' from (?<source>any|[0-9a-fA-F:.]+)'
            . ' to (?<destination>[0-9a-fA-F:.]+) port = (?<port>\d+)';
        $pattern = $rdr
            ? 'rdr' . $common . ' tag (?<tag>[\w.-]+) -> (?<target>[0-9a-fA-F:.]+) port (?<targetPort>\d+)'
            : 'pass in(?<quick> quick)?' . $common
                . '(?<flags> flags S/SA)? keep state(?: label "(?<label>[\w.-]+)")?(?: tagged (?<tagged>[\w.-]+))?';
        if (!preg_match('~^' . $pattern . '$~D', $line, $m)
            || (!$rdr && ($m['protocol'] === 'tcp') !== (($m['flags'] ?? '') !== ''))) {
            return null;
        }
        $family = $m['family'] === 'inet6' ? 'IPv6' : 'IPv4';
        foreach (['source', 'destination', 'target'] as $field) {
            if (isset($m[$field]) && $m[$field] !== 'any') {
                if (IpAddress::family($m[$field]) !== $family) {
                    return null;
                }
                $m[$field] = IpAddress::canonical($m[$field]);
            }
        }
        foreach (['port', 'targetPort'] as $field) {
            if (isset($m[$field]) && ((int)$m[$field] < 1 || (int)$m[$field] > 65535)) {
                return null;
            }
        }
        return [
            'kind' => $kind, 'anchor' => 'external-nat', 'device' => $m['device'], 'family' => $family,
            'direction' => 'In', 'protocol' => strtoupper($m['protocol']), 'source' => $m['source'], 'sourcePort' => 'any',
            'destination' => $m['destination'], 'destinationPort' => (int)$m['port'],
            'action' => $rdr ? 'Rdr' : 'Pass',
            'translation' => $rdr ? ['address' => $m['target'], 'port' => (int)$m['targetPort']] : null,
            'tag' => $m['tag'] ?? null, 'tagged' => $m['tagged'] ?? null,
            'quick' => $rdr ? null : $m['quick'] !== '', 'state' => $rdr ? null : 'keep state',
            'replyTo' => null, 'label' => $m['label'] ?? null,
        ];
    }
}
