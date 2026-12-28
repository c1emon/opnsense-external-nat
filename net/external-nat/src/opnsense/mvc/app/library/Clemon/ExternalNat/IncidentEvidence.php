<?php

namespace Clemon\ExternalNat;

/** Classify one PF sample without issuing commands or recording events. */
final class IncidentEvidence
{
    public static function validEndpoint(mixed $ip, mixed $port): bool
    {
        // A forbidden address may still be observed and must survive recovery.
        return is_string($ip) && IpAddress::canonical($ip) === $ip
            && is_int($port) && $port > 0 && $port <= 65535;
    }

    /** Tagged filters alone have no known ingress tuple. Only orphans lack versions. */
    public static function validDeviation(mixed $item, ?string $version): bool
    {
        return is_array($item) && count($item) === 7 && array_key_exists('address', $item)
            && array_key_exists('externalPort', $item) && array_key_exists('endpointVersion', $item)
            && $item['endpointVersion'] === $version && in_array($item['protocol'] ?? null, MappingEntry::PROTOCOLS, true)
            && in_array($item['withdrawal'] ?? null, $version === null ? ['Unknown'] : ['Pending', 'Verified', 'Unknown'], true)
            && self::validEndpoint($item['targetAddress'] ?? null, $item['targetPort'] ?? null)
            && (($item['address'] === null && $item['externalPort'] === null)
                || (self::validEndpoint($item['address'], $item['externalPort'])
                    && IpAddress::family($item['address']) === IpAddress::family($item['targetAddress'])));
    }

    /** An observed untagged pass exposes its own destination, even after loss
     * of a DNAT tag. Incomplete historical evidence cannot establish this. */
    public static function standalone(array $rule): bool
    {
        return ($rule['kind'] ?? null) === 'Filter' && ($rule['action'] ?? null) === 'Pass'
            && ($rule['direction'] ?? null) === 'In' && array_key_exists('tagged', $rule) && $rule['tagged'] === null;
    }

    public static function validOrphanRule(array $item): bool
    {
        $rule = $item['observed'] ?? null;
        if (!is_array($rule)) {
            return false;
        }
        if (self::standalone($rule)) {
            return ($rule['quick'] ?? false) === true && ($rule['state'] ?? null) === 'keep state'
                && isset($rule['protocol']) && !isset($rule['translation'])
                && !isset($rule['tag']) && !isset($item['pass']);
        }
        return ($rule['kind'] ?? null) === 'Rdr' && isset($rule['tag']) && ($item['pass']['tagged'] ?? null) === $rule['tag'];
    }

    public static function foreign(array $pf, array $state, ?string $device, bool $classify): array
    {
        $orphans = $state['orphans'];
        $findings = [];
        foreach ($pf['foreign'] ?? [] as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            $standalone = self::standalone($rule);
            if ($classify && ($rdr || ($standalone && $rule['quick'])) && $state['registerAnchors'] && $pf['hooks']) {
                $requested = array_filter($state['records'], static fn($row) =>
                    ($row['entry']['mode'] === 'Firewall') === $standalone && $row['entry']['protocol'] === $rule['protocol']
                    && $row['entry']['externalPort'] === $rule['destinationPort']
                    && $row['entry']['externalAddress'] === $rule['destination']);
                foreach ($standalone ? [null] : self::matchingPasses($rule, $pf['foreign']) as $pass) {
                    $pair = ['mappingId' => null, 'mappingVersion' => null, 'endpointVersion' => null,
                        'observed' => $rule];
                    if ($pass !== null) {
                        $pair['pass'] = $pass;
                    }
                    $pair['verified'] = false;
                    if (!$requested) {
                        $findings[] = ['PortViolation', $pair + ['expected' => ['requested' => false]]];
                    }
                    if ($device !== null && $rule['device'] !== $device) {
                        $findings[] = ['IsolationViolation', $pair + ['expected' => ['device' => $device]]];
                    }
                }
            }
            $item = self::deviation($rule, null);
            if (!in_array($item, $orphans, true)) {
                $orphans[] = $item;
            }
        }
        return compact('orphans', 'findings');
    }

    private static function matchingPasses(array $rdr, array $rules): iterable
    {
        foreach ($rules as $pass) {
            if ($pass['kind'] === 'Filter' && isset($rdr['tag']) && $rdr['tag'] === $pass['tagged']
                && $pass['protocol'] === $rdr['protocol'] && $pass['device'] === $rdr['device'] && $pass['quick']
                && ($pass['source'] === $rdr['source'] || $pass['source'] === 'any' || $rdr['source'] === 'any')
                && $pass['destination'] === $rdr['translation']['address']
                && $pass['destinationPort'] === $rdr['translation']['port']) {
                yield $pass;
            }
        }
    }

    public static function associated(array $row, array $rules): array
    {
        $findings = [];
        $item = $row['entry'];
        $reason = null;
        foreach ($rules as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            $types = [];
            $standalone = self::standalone($rule);
            if (($rdr || $standalone) && $rule['destinationPort'] !== $item['externalPort']) {
                $types[] = 'PortViolation';
            }
            // A DNAT protocol mismatch needs a matching pass to prove an
            // extra opening. A standalone pass is evidence on its own.
            $wrongPasses = $rdr && $rule['protocol'] !== $item['protocol']
                ? iterator_to_array(self::matchingPasses($rule, $rules)) : [];
            if ($wrongPasses || ($rdr && $rule['destination'] !== $item['externalAddress'])
                || ($standalone && ($item['mode'] !== 'Firewall' || $rule['protocol'] !== $item['protocol']
                    || $rule['destination'] !== $item['externalAddress']))
                || (isset($rule['device']) && $rule['device'] !== $row['device'])) {
                $types[] = 'IsolationViolation';
            }
            if (!$rdr && isset($rule['destination']) && ($rule['destination'] !== $item['targetAddress']
                || $rule['destinationPort'] !== $item['targetPort'])) {
                $reason ??= 'TargetMismatch';
            }
            if ($rdr && ($rule['translation']['address'] !== $item['targetAddress']
                || $rule['translation']['port'] !== $item['targetPort'])) {
                $reason ??= 'TargetMismatch';
            }
            foreach ($types as $type) {
                if ($reason !== 'PortViolation') {
                    $reason = $type;
                }
                $evidence = [
                    'mappingId' => $item['mappingId'], 'mappingVersion' => $row['mappingVersion'],
                    'endpointVersion' => $row['endpointVersion'], 'expected' => ['device' => $row['device'],
                        'address' => $item['externalAddress'], 'port' => $item['externalPort'], 'protocol' => $item['protocol'],
                        'target' => $item['targetAddress'], 'targetPort' => $item['targetPort']],
                    'observed' => $rule, 'verified' => false,
                ];
                if ($type === 'IsolationViolation' && $wrongPasses) {
                    foreach ($wrongPasses as $pass) {
                        $findings[] = [$type, $evidence + ['pass' => $pass]];
                    }
                } else {
                    $findings[] = [$type, $evidence];
                }
            }
        }
        return compact('reason', 'findings');
    }

    private static function deviation(array $rule, ?string $version): array
    {
        $rdr = $rule['kind'] === 'Rdr';
        $ingress = $rdr || self::standalone($rule);
        return [
            'address' => $ingress ? $rule['destination'] : null, 'endpointVersion' => $version,
            'protocol' => $rule['protocol'], 'externalPort' => $ingress ? $rule['destinationPort'] : null,
            'targetAddress' => $rdr ? $rule['translation']['address'] : $rule['destination'],
            'targetPort' => $rdr ? $rule['translation']['port'] : $rule['destinationPort'],
            'withdrawal' => $version === null ? 'Unknown' : 'Pending',
        ];
    }

    public static function deviations(array $row, array $rules): array
    {
        foreach ($rules as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            $standalone = self::standalone($rule);
            if (!$rdr && !$standalone && (!isset($rule['destination']) || array_filter($rules, static fn($other) =>
                $other['kind'] === 'Rdr' && $other['protocol'] === $rule['protocol']
                && $other['translation']['address'] === $rule['destination']
                && $other['translation']['port'] === $rule['destinationPort']))) {
                continue;
            }
            $deviation = self::deviation($rule, $row['endpointVersion']);
            $previous = array_search(array_replace($deviation, ['withdrawal' => 'Verified']), $row['deviations'], true);
            if ($previous !== false) {
                $row['deviations'][$previous] = $deviation;
            } elseif (!in_array($deviation, $row['deviations'], true)) {
                $row['deviations'][] = $deviation;
            }
        }
        return $row['deviations'];
    }
}
